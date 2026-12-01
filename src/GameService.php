<?php
declare(strict_types=1);

namespace Ludo;

use PDO;

/**
 * Couche « application » : charge et enregistre les parties, vérifie
 * l'identité des joueurs (jeton) et les droits (hôte, tour), applique
 * le moteur de règles sous verrou de ligne, fait jouer les bots et
 * gère le minuteur de tour.
 */
final class GameService
{
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const BOT_NAMES = ['Kamga', 'Ngono', 'Fotso', 'Essomba', 'Mbarga', 'Atangana', 'Tchana', 'Ekane'];

    private const MAX_SPECTATORS = 16;

    /** Parties modifiées pendant la transaction en cours : [code => nouvelle version]. */
    private array $changed = [];

    public function __construct(
        private PDO $pdo,
        private array $cfg,
        private ?AccountService $accounts = null,
        private ?Realtime $realtime = null,
    ) {
    }

    // ------------------------------------------------------------------
    //  Outils internes
    // ------------------------------------------------------------------

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function tx(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $r = $fn();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            $this->changed = [];
            throw $e;
        }
        // Après validation seulement : les navigateurs relisent alors un état à jour.
        foreach ($this->changed as $code => $version) {
            $this->realtime?->notify($code, $version);
        }
        $this->changed = [];
        return $r;
    }

    private function loadGame(string $code, bool $lock = false): array
    {
        $sql = 'SELECT * FROM games WHERE code = ?' . ($lock ? ' FOR UPDATE' : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$code]);
        $g = $stmt->fetch();
        if (!$g) {
            throw new GameError('Partie introuvable (elle a peut-être expiré).', 404);
        }
        $g['state'] = json_decode($g['state'], true, 512, JSON_THROW_ON_ERROR);
        $g['settings'] = json_decode($g['settings'], true, 512, JSON_THROW_ON_ERROR);
        $g['id'] = (int) $g['id'];
        $g['version'] = (int) $g['version'];
        $g['host_player_id'] = $g['host_player_id'] === null ? null : (int) $g['host_player_id'];
        return $g;
    }

    private function loadPlayers(int $gameId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM players WHERE game_id = ? ORDER BY id');
        $stmt->execute([$gameId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['is_bot'] = (bool) $r['is_bot'];
            $r['last_seen'] = (int) $r['last_seen'];
            $r['account_id'] = $r['account_id'] === null ? null : (int) $r['account_id'];
        }
        return $rows;
    }

    private function save(array $g): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE games SET state = ?, settings = ?, status = ?, host_player_id = ?,
                    version = version + 1, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([
            json_encode($g['state'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            json_encode($g['settings'], JSON_THROW_ON_ERROR),
            $g['status'],
            $g['host_player_id'],
            time(),
            $g['id'],
        ]);
        $this->changed[$g['code']] = $g['version'] + 1;
    }

    /** Joueurs contrôlés par ce jeton (plusieurs en mode local). */
    private function mine(array $players, string $token): array
    {
        $h = self::hashToken($token);
        return array_values(array_filter(
            $players,
            static fn ($p) => $p['token_hash'] !== null && hash_equals($p['token_hash'], $h)
        ));
    }

    private function requireMine(array $players, string $token): array
    {
        $mine = $this->mine($players, $token);
        if ($mine === []) {
            throw new GameError('Vous ne faites plus partie de cette partie.', 403);
        }
        return $mine;
    }

    private function requireHost(array $g, array $mine): void
    {
        foreach ($mine as $p) {
            if ($p['id'] === $g['host_player_id']) {
                return;
            }
        }
        throw new GameError("Seul l'hôte de la partie peut faire cela.", 403);
    }

    private function freeColors(array $players): array
    {
        $taken = array_column($players, 'color');
        return array_values(array_diff(Engine::COLORS, $taken));
    }

    private function uniqueName(array $players, string $name): string
    {
        $names = array_map('mb_strtolower', array_column($players, 'name'));
        $base = $name;
        $n = 2;
        while (in_array(mb_strtolower($name), $names, true)) {
            $name = mb_substr($base, 0, 13) . ' ' . $n++;
        }
        return $name;
    }

    private function botName(array $players): string
    {
        $used = array_column($players, 'name');
        foreach (self::BOT_NAMES as $n) {
            if (!in_array("Bot $n", $used, true)) {
                return "Bot $n";
            }
        }
        return 'Bot ' . random_int(10, 99);
    }

    private function insertPlayer(int $gameId, ?string $tokenHash, string $name, string $avatar, ?string $color, bool $bot = false, ?string $level = null, ?int $accountId = null): int
    {
        $now = time();
        $stmt = $this->pdo->prepare(
            'INSERT INTO players (game_id, account_id, token_hash, name, avatar, color, is_bot, bot_level, joined_at, last_seen)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$gameId, $accountId, $tokenHash, $name, $avatar, $color, $bot ? 1 : 0, $level, $now, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    private function newCode(): string
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM games WHERE code = ?');
        do {
            $code = '';
            for ($i = 0; $i < 5; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            $stmt->execute([$code]);
        } while ($stmt->fetchColumn());
        return $code;
    }

    public function cleanup(): void
    {
        $limit = time() - (int) $this->cfg['game_ttl_hours'] * 3600;
        $this->pdo->prepare('DELETE FROM games WHERE updated_at < ?')->execute([$limit]);
    }

    private function isOnline(array $p, int $now): bool
    {
        return $p['is_bot'] || ($now - $p['last_seen']) <= (int) $this->cfg['offline_after'];
    }

    /** Nombre d'humains assis au début de la partie (pour distinguer les parties classées). */
    private function seatedHumans(array $players): int
    {
        return count(array_filter($players, static fn ($p) => $p['color'] !== null && !$p['is_bot']));
    }

    /** À la fin d'une partie, enregistre une seule fois les résultats des comptes. */
    private function maybeRecord(array &$g, array $players): void
    {
        if ($g['status'] !== 'finished' || !empty($g['state']['recorded'])) {
            return;
        }
        $g['state']['recorded'] = true;
        $this->accounts?->recordResults($g, $players);
    }

    private function playerByColor(array $players, string $color): ?array
    {
        foreach ($players as $p) {
            if ($p['color'] === $color) {
                return $p;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    //  Création / salon
    // ------------------------------------------------------------------

    public function createOnline(string $name, string $avatar, array $settings, ?array $account = null): array
    {
        if ($account !== null) {
            $name = $account['name'];
        }
        if (random_int(1, 20) === 1) {
            $this->cleanup();
        }
        $token = $this->newToken();
        return $this->tx(function () use ($name, $avatar, $settings, $token, $account) {
            $code = $this->newCode();
            $now = time();
            $state = Engine::lobbyState();
            Engine::event($state, microtime(true), ['type' => 'join', 'name' => $name, 'color' => 'red']);
            $stmt = $this->pdo->prepare(
                'INSERT INTO games (code, mode, status, settings, state, created_at, updated_at)
                 VALUES (?, \'online\', \'lobby\', ?, ?, ?, ?)'
            );
            $stmt->execute([$code, json_encode($settings), json_encode($state, JSON_UNESCAPED_UNICODE), $now, $now]);
            $gameId = (int) $this->pdo->lastInsertId();
            $pid = $this->insertPlayer($gameId, self::hashToken($token), $name, $avatar, 'red', false, null, $account['id'] ?? null);
            $this->pdo->prepare('UPDATE games SET host_player_id = ? WHERE id = ?')->execute([$pid, $gameId]);
            return ['code' => $code, 'token' => $token];
        });
    }

    /**
     * Partie locale (un seul écran) : tous les humains partagent le même jeton.
     * $seats : [couleur => ['type' => 'human'|'bot', 'name' => ..., 'avatar' => ..., 'level' => ...]]
     */
    public function createLocal(array $seats, array $settings, ?array $account = null): array
    {
        if (count($seats) < 2) {
            throw new GameError('Choisissez au moins 2 joueurs.');
        }
        $humans = array_filter($seats, static fn ($s) => $s['type'] === 'human');
        if ($humans === []) {
            $settings['turnTimeout'] = 0; // démo bots contre bots
        }
        $token = $this->newToken();
        return $this->tx(function () use ($seats, $settings, $token, $account, $humans) {
            $code = $this->newCode();
            $now = time();
            $state = Engine::newGame(array_keys($seats), $settings, microtime(true));
            $state['humans'] = count($humans);
            $stmt = $this->pdo->prepare(
                'INSERT INTO games (code, mode, status, settings, state, created_at, updated_at)
                 VALUES (?, \'local\', \'playing\', ?, ?, ?, ?)'
            );
            $stmt->execute([$code, json_encode($settings), json_encode($state, JSON_UNESCAPED_UNICODE), $now, $now]);
            $gameId = (int) $this->pdo->lastInsertId();
            $hash = self::hashToken($token);
            $host = null;
            $placed = [];
            foreach ($seats as $color => $s) {
                if ($s['type'] === 'bot') {
                    $name = $this->botName($placed);
                    $pid = $this->insertPlayer($gameId, null, $name, 'robot', $color, true, $s['level']);
                } else {
                    // Le compte connecté est rattaché au premier joueur humain.
                    $accId = null;
                    if ($account !== null && $host === null) {
                        $accId = $account['id'];
                        $s['name'] = $account['name'];
                    }
                    $name = $this->uniqueName($placed, $s['name']);
                    $pid = $this->insertPlayer($gameId, $hash, $name, $s['avatar'], $color, false, null, $accId);
                }
                $placed[] = ['name' => $name];
                $host ??= $s['type'] === 'human' ? $pid : null;
            }
            // Sans humain, on rattache le jeton à un premier joueur « spectateur » technique :
            // le premier bot garde le jeton pour que le navigateur puisse suivre la partie.
            if ($host === null) {
                $q = $this->pdo->prepare('SELECT MIN(id) FROM players WHERE game_id = ?');
                $q->execute([$gameId]);
                $first = (int) $q->fetchColumn();
                $this->pdo->prepare('UPDATE players SET token_hash = ? WHERE id = ?')->execute([$hash, $first]);
                $host = $first;
            }
            $this->pdo->prepare('UPDATE games SET host_player_id = ? WHERE id = ?')->execute([$host, $gameId]);
            return ['code' => $code, 'token' => $token];
        });
    }

    /**
     * Rejoindre une partie. Dans le salon, on prend la première couleur libre ;
     * si la partie est complète ou déjà commencée, on entre comme spectateur.
     */
    public function join(string $code, string $name, string $avatar, ?array $account = null): array
    {
        $token = $this->newToken();
        if ($account !== null) {
            $name = $account['name'];
        }
        return $this->tx(function () use ($code, $name, $avatar, $token, $account) {
            $g = $this->loadGame($code, true);
            if ($g['mode'] !== 'online') {
                throw new GameError('Cette partie est une partie locale.', 403);
            }
            $players = $this->loadPlayers($g['id']);
            if ($account !== null) {
                foreach ($players as $p) {
                    if ($p['account_id'] === $account['id'] && !$p['is_bot']) {
                        throw new GameError('Ton compte est déjà dans cette partie (autre onglet ou appareil ?).', 409);
                    }
                }
            }
            $free = $g['status'] === 'lobby' ? $this->freeColors($players) : [];
            $color = $free[0] ?? null;
            if ($color === null) {
                $spectators = count(array_filter($players, static fn ($p) => $p['color'] === null));
                if ($spectators >= self::MAX_SPECTATORS) {
                    throw new GameError('Trop de spectateurs dans cette partie.', 409);
                }
            }
            $name = $this->uniqueName($players, $name);
            $this->insertPlayer($g['id'], self::hashToken($token), $name, $avatar, $color, false, null, $account['id'] ?? null);
            Engine::event($g['state'], microtime(true), ['type' => 'join', 'name' => $name, 'color' => $color, 'spectator' => $color === null]);
            $this->save($g);
            return ['code' => $code, 'token' => $token, 'spectator' => $color === null];
        });
    }

    /** Dans le salon : libérer sa place pour regarder seulement. */
    public function spectate(string $code, string $token): void
    {
        $this->lobbyOp($code, $token, false, function (array &$g, array $players, array $mine) {
            if ($mine[0]['color'] === null) {
                return;
            }
            $this->pdo->prepare('UPDATE players SET color = NULL WHERE id = ?')->execute([$mine[0]['id']]);
        });
    }

    /** Opération de salon réservée aux membres (et éventuellement à l'hôte). */
    private function lobbyOp(string $code, string $token, bool $hostOnly, callable $fn): void
    {
        $this->tx(function () use ($code, $token, $hostOnly, $fn) {
            $g = $this->loadGame($code, true);
            if ($g['status'] !== 'lobby') {
                throw new GameError("Action impossible : la partie n'est plus dans le salon.", 409);
            }
            $players = $this->loadPlayers($g['id']);
            $mine = $this->requireMine($players, $token);
            if ($hostOnly) {
                $this->requireHost($g, $mine);
            }
            $fn($g, $players, $mine);
            $this->save($g);
        });
    }

    public function setColor(string $code, string $token, string $color): void
    {
        $this->lobbyOp($code, $token, false, function (array &$g, array $players, array $mine) use ($color) {
            if ($mine[0]['color'] === $color) {
                return;
            }
            if (!in_array($color, $this->freeColors($players), true)) {
                throw new GameError('Cette couleur est déjà prise.', 409);
            }
            $this->pdo->prepare('UPDATE players SET color = ? WHERE id = ?')->execute([$color, $mine[0]['id']]);
        });
    }

    public function addBot(string $code, string $token, string $color, string $level): void
    {
        $this->lobbyOp($code, $token, true, function (array &$g, array $players) use ($color, $level) {
            if (!in_array($color, $this->freeColors($players), true)) {
                throw new GameError('Cette couleur est déjà prise.', 409);
            }
            $name = $this->botName($players);
            $this->insertPlayer($g['id'], null, $name, 'robot', $color, true, $level);
            Engine::event($g['state'], microtime(true), ['type' => 'join', 'name' => $name, 'color' => $color, 'bot' => true]);
        });
    }

    public function removePlayer(string $code, string $token, int $playerId): void
    {
        $this->lobbyOp($code, $token, true, function (array &$g, array $players, array $mine) use ($playerId) {
            if ($playerId === $g['host_player_id']) {
                throw new GameError("L'hôte ne peut pas se retirer ainsi : utilisez « Quitter ».");
            }
            $target = null;
            foreach ($players as $p) {
                if ($p['id'] === $playerId) {
                    $target = $p;
                }
            }
            if ($target === null) {
                throw new GameError('Joueur introuvable.', 404);
            }
            $this->pdo->prepare('DELETE FROM players WHERE id = ? AND game_id = ?')->execute([$playerId, $g['id']]);
            Engine::event($g['state'], microtime(true), ['type' => 'kick', 'name' => $target['name'], 'color' => $target['color']]);
        });
    }

    public function updateSettings(string $code, string $token, array $settings): void
    {
        $this->lobbyOp($code, $token, true, function (array &$g) use ($settings) {
            $g['settings'] = $settings;
        });
    }

    public function start(string $code, string $token): void
    {
        $this->lobbyOp($code, $token, true, function (array &$g, array $players) {
            $colors = array_values(array_filter(array_column($players, 'color')));
            $g['state'] = Engine::newGame($colors, $g['settings'], microtime(true), $g['state']);
            $g['state']['humans'] = $this->seatedHumans($players);
            $g['status'] = 'playing';
        });
    }

    public function rematch(string $code, string $token): void
    {
        $this->tx(function () use ($code, $token) {
            $g = $this->loadGame($code, true);
            if ($g['status'] !== 'finished') {
                throw new GameError("La partie n'est pas terminée.", 409);
            }
            $players = $this->loadPlayers($g['id']);
            $this->requireHost($g, $this->requireMine($players, $token));
            $colors = array_values(array_filter(array_column($players, 'color')));
            $g['state'] = Engine::newGame($colors, $g['settings'], microtime(true), $g['state']);
            $g['state']['humans'] = $this->seatedHumans($players);
            $g['status'] = 'playing';
            $this->save($g);
        });
    }

    // ------------------------------------------------------------------
    //  Jeu
    // ------------------------------------------------------------------

    /** Joueur dont c'est le tour, s'il est contrôlé par ce jeton. */
    private function turnPlayerFor(array $g, array $players, string $token): array
    {
        $mine = $this->requireMine($players, $token);
        if ($g['status'] !== 'playing') {
            throw new GameError("La partie n'est pas en cours.", 409);
        }
        $turn = $g['state']['turn'];
        foreach ($mine as $p) {
            if ($p['color'] === $turn && !$p['is_bot']) {
                return $p;
            }
        }
        throw new GameError("Ce n'est pas votre tour.", 409);
    }

    private function humanActed(array &$s, string $color): void
    {
        $s['afk'][$color] = 0;
        $s['away'][$color] = false;
        unset($s['autoTurn']);
    }

    public function roll(string $code, string $token): void
    {
        $this->tx(function () use ($code, $token) {
            $g = $this->loadGame($code, true);
            $players = $this->loadPlayers($g['id']);
            $p = $this->turnPlayerFor($g, $players, $token);
            $this->humanActed($g['state'], $p['color']);
            $g['state'] = Engine::roll($g['state'], $p['color'], random_int(1, 6), microtime(true));
            $this->afterAction($g);
            $this->maybeRecord($g, $players);
            $this->save($g);
        });
    }

    public function move(string $code, string $token, int $pawn): void
    {
        $this->tx(function () use ($code, $token, $pawn) {
            $g = $this->loadGame($code, true);
            $players = $this->loadPlayers($g['id']);
            $p = $this->turnPlayerFor($g, $players, $token);
            $this->humanActed($g['state'], $p['color']);
            $g['state'] = Engine::move($g['state'], $p['color'], $pawn, microtime(true));
            $this->afterAction($g);
            $this->maybeRecord($g, $players);
            $this->save($g);
        });
    }

    /** Reprendre la main après avoir été marqué absent. */
    public function back(string $code, string $token): void
    {
        $this->tx(function () use ($code, $token) {
            $g = $this->loadGame($code, true);
            $mine = $this->requireMine($this->loadPlayers($g['id']), $token);
            if ($g['status'] !== 'playing') {
                return;
            }
            foreach ($mine as $p) {
                if (!$p['is_bot'] && !empty($g['state']['away'][$p['color']])) {
                    $this->humanActed($g['state'], $p['color']);
                    Engine::event($g['state'], microtime(true), ['type' => 'back', 'color' => $p['color']]);
                }
            }
            $this->save($g);
        });
    }

    private function afterAction(array &$g): void
    {
        $s = &$g['state'];
        if (isset($s['autoTurn']) && $s['autoTurn'] !== $s['turn']) {
            unset($s['autoTurn']);
        }
        if ($s['phase'] === 'finished') {
            $g['status'] = 'finished';
        }
    }

    public function chat(string $code, string $token, ?string $text, ?string $emoji): void
    {
        $this->tx(function () use ($code, $token, $text, $emoji) {
            $g = $this->loadGame($code, true);
            $mine = $this->requireMine($this->loadPlayers($g['id']), $token);
            $p = $mine[0];
            $e = ['type' => $emoji !== null ? 'emoji' : 'chat', 'color' => $p['color'], 'name' => $p['name']];
            $e[$emoji !== null ? 'emoji' : 'text'] = $emoji ?? $text;
            Engine::event($g['state'], microtime(true), $e);
            $this->save($g);
        });
    }

    public function leave(string $code, string $token): void
    {
        $this->tx(function () use ($code, $token) {
            $g = $this->loadGame($code, true);
            $players = $this->loadPlayers($g['id']);
            $mine = $this->mine($players, $token);
            if ($mine === []) {
                return;
            }
            $ids = array_column($mine, 'id');
            $now = microtime(true);
            foreach ($mine as $p) {
                Engine::event($g['state'], $now, ['type' => 'leave', 'name' => $p['name'], 'color' => $p['color'], 'spectator' => $p['color'] === null]);
            }
            // Spectateurs (et tout le monde dans le salon) : on retire simplement la ligne.
            $drop = array_column(array_filter($mine, static fn ($p) => $g['status'] === 'lobby' || $p['color'] === null), 'id');
            $botify = array_values(array_diff($ids, $drop));
            if ($drop) {
                $in = implode(',', array_fill(0, count($drop), '?'));
                $this->pdo->prepare("DELETE FROM players WHERE id IN ($in)")->execute(array_values($drop));
            }
            if ($botify) {
                // En cours de partie, un bot reprend la place pour que les autres puissent finir.
                $in = implode(',', array_fill(0, count($botify), '?'));
                $this->pdo->prepare(
                    "UPDATE players SET is_bot = 1, bot_level = 'medium', token_hash = NULL WHERE id IN ($in)"
                )->execute($botify);
            }
            $remaining = $this->loadPlayers($g['id']);
            $humans = array_values(array_filter($remaining, static fn ($p) => !$p['is_bot'] && $p['token_hash'] !== null));
            if ($humans === []) {
                $this->pdo->prepare('DELETE FROM games WHERE id = ?')->execute([$g['id']]);
                $this->changed[$g['code']] = 0;
                return;
            }
            if (in_array($g['host_player_id'], $ids, true)) {
                $g['host_player_id'] = $humans[0]['id'];
                Engine::event($g['state'], $now, ['type' => 'host', 'name' => $humans[0]['name'], 'color' => $humans[0]['color']]);
            }
            $this->save($g);
        });
    }

    // ------------------------------------------------------------------
    //  Lecture de l'état + « horloge » (bots, minuteur, hôte absent)
    // ------------------------------------------------------------------

    private function pendingTick(array $g, array $players, float $now): ?string
    {
        $t = (int) $now;
        if ($g['status'] === 'lobby') {
            $host = null;
            foreach ($players as $p) {
                if ($p['id'] === $g['host_player_id']) {
                    $host = $p;
                }
            }
            if ($host && $t - $host['last_seen'] > 60) {
                foreach ($players as $p) {
                    if (!$p['is_bot'] && $p['id'] !== $host['id'] && $this->isOnline($p, $t)) {
                        return 'host';
                    }
                }
            }
            return null;
        }
        if ($g['status'] !== 'playing') {
            return null;
        }
        $s = $g['state'];
        $p = $this->playerByColor($players, $s['turn']);
        $botControlled = $p === null || $p['is_bot'] || !empty($s['away'][$s['turn']])
            || ($s['autoTurn'] ?? null) === $s['turn'] || !$this->isOnline($p, $t);
        if ($botControlled) {
            return $now >= $s['stepAt'] + (float) $this->cfg['bot_delay'] ? 'bot' : null;
        }
        $timeout = (int) ($s['settings']['turnTimeout'] ?? 0);
        if ($timeout > 0 && $now >= $s['stepAt'] + $timeout) {
            return 'timeout';
        }
        return null;
    }

    private function applyTick(array &$g, array $players, string $kind, float $now): void
    {
        if ($kind === 'host') {
            foreach ($players as $p) {
                if (!$p['is_bot'] && $p['id'] !== $g['host_player_id'] && $this->isOnline($p, (int) $now)) {
                    $g['host_player_id'] = $p['id'];
                    Engine::event($g['state'], $now, ['type' => 'host', 'name' => $p['name'], 'color' => $p['color']]);
                    return;
                }
            }
            return;
        }
        $s = &$g['state'];
        $color = $s['turn'];
        $p = $this->playerByColor($players, $color);
        if ($kind === 'timeout') {
            $s['afk'][$color] = ($s['afk'][$color] ?? 0) + 1;
            Engine::event($s, $now, ['type' => 'timeout', 'color' => $color]);
            if ($s['afk'][$color] >= 2) {
                $s['away'][$color] = true;
                Engine::event($s, $now, ['type' => 'away', 'color' => $color]);
            }
            $s['autoTurn'] = $color; // le reste de ce tour est joué automatiquement
        }
        $level = ($p && $p['is_bot'] && $p['bot_level']) ? $p['bot_level'] : 'medium';
        if ($s['step'] === 'roll') {
            $s = Engine::roll($s, $color, random_int(1, 6), $now);
        } else {
            $s = Engine::move($s, $color, Bot::choose($s, $color, $level), $now);
        }
        $this->afterAction($g);
        $this->maybeRecord($g, $players);
    }

    /** Applique, sous verrou, l'action en attente (bot, minuteur, hôte absent). */
    private function runTick(string $code, float $now): bool
    {
        return (bool) $this->tx(function () use ($code, $now) {
            $g = $this->loadGame($code, true);
            $players = $this->loadPlayers($g['id']);
            $kind = $this->pendingTick($g, $players, $now);
            if ($kind === null) {
                return false;
            }
            $this->applyTick($g, $players, $kind, $now);
            $this->save($g);
            return true;
        });
    }

    /**
     * « Horloge » appelée par le serveur WebSocket pour les parties suivies :
     * fait jouer bots et minuteur même quand personne n'interroge le serveur.
     */
    public function tick(string $code): bool
    {
        $now = microtime(true);
        try {
            $g = $this->loadGame($code);
        } catch (GameError) {
            return false;
        }
        $players = $this->loadPlayers($g['id']);
        return $this->pendingTick($g, $players, $now) !== null && $this->runTick($code, $now);
    }

    public function state(string $code, string $token, int $since): array
    {
        $now = microtime(true);
        $g = $this->loadGame($code);
        $players = $this->loadPlayers($g['id']);
        $mine = $this->requireMine($players, $token);

        // Présence : mise à jour au plus toutes les 4 s pour limiter les écritures.
        if ((int) $now - $mine[0]['last_seen'] >= 4) {
            $this->pdo->prepare('UPDATE players SET last_seen = ? WHERE game_id = ? AND token_hash = ?')
                ->execute([(int) $now, $g['id'], self::hashToken($token)]);
            foreach ($players as &$p) {
                if ($p['token_hash'] !== null && hash_equals($p['token_hash'], self::hashToken($token))) {
                    $p['last_seen'] = (int) $now;
                }
            }
            unset($p);
        }

        if ($this->pendingTick($g, $players, $now) !== null && $this->runTick($code, $now)) {
            $g = $this->loadGame($code);
            $players = $this->loadPlayers($g['id']);
        }

        $t = (int) $now;
        $presence = array_map(fn ($p) => ['id' => $p['id'], 'online' => $this->isOnline($p, $t)], $players);
        if ($g['version'] === $since) {
            return ['changed' => false, 'version' => $g['version'], 'serverNow' => $now, 'presence' => $presence];
        }

        $myIds = array_column($mine, 'id');
        return [
            'changed'   => true,
            'version'   => $g['version'],
            'serverNow' => $now,
            'code'      => $g['code'],
            'mode'      => $g['mode'],
            'status'    => $g['status'],
            'hostId'    => $g['host_player_id'],
            'meIds'     => $myIds,
            'settings'  => $g['settings'],
            'presence'  => $presence,
            'players'   => array_map(fn ($p) => [
                'id'     => $p['id'],
                'name'   => $p['name'],
                'avatar' => $p['avatar'],
                'color'  => $p['color'],
                'isBot'  => $p['is_bot'],
                'level'  => $p['bot_level'],
                'online' => $this->isOnline($p, $t),
                'isMe'   => in_array($p['id'], $myIds, true) && !$p['is_bot'],
                'verified'  => $p['account_id'] !== null && !$p['is_bot'],
                'spectator' => $p['color'] === null,
            ], $players),
            'state' => $g['state'],
        ];
    }
}
