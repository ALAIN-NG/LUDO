<?php
declare(strict_types=1);

namespace Ludo;

use PDO;

/**
 * Comptes joueurs : inscription, connexion, sessions, statistiques et
 * classement. Les comptes sont facultatifs : sans compte on joue en
 * invité, simplement sans statistiques durables.
 */
final class AccountService
{
    private const SESSION_DAYS = 30;
    // Empreinte factice : on vérifie toujours un mot de passe, même pour un
    // pseudo inconnu, pour ne pas révéler par le temps de réponse quels comptes existent.
    private const DUMMY_HASH = '$2y$10$17wPLbWfv2uLwsthhjLixOKHN9Eq2XkJ/D7LAGIQY.PwaCzPWev4u';

    public function __construct(private PDO $pdo)
    {
    }

    private function publicAccount(array $a): array
    {
        return ['id' => (int) $a['id'], 'name' => $a['name'], 'avatar' => $a['avatar']];
    }

    private function openSession(int $accountId): string
    {
        $token = bin2hex(random_bytes(32));
        $now = time();
        $this->pdo->prepare(
            'INSERT INTO account_sessions (token_hash, account_id, created_at, expires_at) VALUES (?, ?, ?, ?)'
        )->execute([hash('sha256', $token), $accountId, $now, $now + self::SESSION_DAYS * 86400]);
        if (random_int(1, 50) === 1) {
            $this->pdo->prepare('DELETE FROM account_sessions WHERE expires_at < ?')->execute([$now]);
        }
        return $token;
    }

    public function register(string $name, string $password, string $avatar): array
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM accounts WHERE name = ?');
        $stmt->execute([$name]);
        if ($stmt->fetchColumn()) {
            throw new GameError('Ce pseudo est déjà pris par un autre compte.', 409);
        }
        $now = time();
        try {
            $this->pdo->prepare(
                'INSERT INTO accounts (name, pass_hash, avatar, created_at, last_login) VALUES (?, ?, ?, ?, ?)'
            )->execute([$name, password_hash($password, PASSWORD_DEFAULT), $avatar, $now, $now]);
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new GameError('Ce pseudo est déjà pris par un autre compte.', 409);
            }
            throw $e;
        }
        $id = (int) $this->pdo->lastInsertId();
        return ['token' => $this->openSession($id), 'account' => ['id' => $id, 'name' => $name, 'avatar' => $avatar]];
    }

    public function login(string $name, string $password): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM accounts WHERE name = ?');
        $stmt->execute([$name]);
        $a = $stmt->fetch();
        $ok = password_verify($password, $a['pass_hash'] ?? self::DUMMY_HASH);
        if (!$a || !$ok) {
            throw new GameError('Pseudo ou mot de passe incorrect.', 401);
        }
        if (password_needs_rehash($a['pass_hash'], PASSWORD_DEFAULT)) {
            $this->pdo->prepare('UPDATE accounts SET pass_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $a['id']]);
        }
        $this->pdo->prepare('UPDATE accounts SET last_login = ? WHERE id = ?')->execute([time(), $a['id']]);
        return ['token' => $this->openSession((int) $a['id']), 'account' => $this->publicAccount($a)];
    }

    /** Compte associé à un jeton de session, ou null (jeton absent, invalide ou expiré). */
    public function fromToken(?string $token): ?array
    {
        if ($token === null || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT a.* FROM account_sessions s JOIN accounts a ON a.id = s.account_id
             WHERE s.token_hash = ? AND s.expires_at > ?'
        );
        $stmt->execute([hash('sha256', $token), time()]);
        $a = $stmt->fetch();
        return $a ? $this->publicAccount($a) : null;
    }

    public function logout(string $token): void
    {
        $this->pdo->prepare('DELETE FROM account_sessions WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }

    public function setAvatar(int $accountId, string $avatar): void
    {
        $this->pdo->prepare('UPDATE accounts SET avatar = ? WHERE id = ?')->execute([$avatar, $accountId]);
    }

    /** Statistiques personnelles + 10 dernières parties. */
    public function profile(array $account): array
    {
        $totals = function (string $where) use ($account): array {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) AS games, COALESCE(SUM(place = 1), 0) AS wins, AVG(place) AS avg_place,
                        COALESCE(SUM(captures), 0) AS captures, COALESCE(SUM(sixes), 0) AS sixes,
                        COALESCE(SUM(abandoned), 0) AS abandoned
                 FROM game_results WHERE account_id = ? $where"
            );
            $stmt->execute([$account['id']]);
            $r = $stmt->fetch();
            return [
                'games' => (int) $r['games'],
                'wins' => (int) $r['wins'],
                'avgPlace' => $r['avg_place'] === null ? null : round((float) $r['avg_place'], 2),
                'captures' => (int) $r['captures'],
                'sixes' => (int) $r['sixes'],
                'abandoned' => (int) $r['abandoned'],
            ];
        };
        $stmt = $this->pdo->prepare(
            'SELECT game_code, mode, place, players, humans, abandoned, captures, duration, finished_at
             FROM game_results WHERE account_id = ? ORDER BY finished_at DESC, id DESC LIMIT 10'
        );
        $stmt->execute([$account['id']]);
        $recent = array_map(static fn ($r) => [
            'code' => $r['game_code'], 'mode' => $r['mode'], 'place' => (int) $r['place'],
            'players' => (int) $r['players'], 'humans' => (int) $r['humans'],
            'abandoned' => (bool) $r['abandoned'], 'captures' => (int) $r['captures'],
            'duration' => (int) $r['duration'], 'at' => (int) $r['finished_at'],
        ], $stmt->fetchAll());
        return [
            'account' => $account,
            'all' => $totals(''),
            'ranked' => $totals('AND humans >= 2'),
            'recent' => $recent,
        ];
    }

    /** Classement : par défaut seulement les parties entre au moins 2 humains. */
    public function leaderboard(bool $ranked): array
    {
        $where = $ranked ? 'WHERE r.humans >= 2' : '';
        $rows = $this->pdo->query(
            "SELECT a.name, a.avatar, COUNT(*) AS games, SUM(r.place = 1) AS wins,
                    AVG(r.place) AS avg_place, SUM(r.captures) AS captures
             FROM game_results r JOIN accounts a ON a.id = r.account_id
             $where
             GROUP BY a.id, a.name, a.avatar
             ORDER BY SUM(r.place = 1) DESC, SUM(r.place = 1) / COUNT(*) DESC, COUNT(*) DESC, a.name
             LIMIT 25"
        )->fetchAll();
        return array_map(static fn ($r) => [
            'name' => $r['name'], 'avatar' => $r['avatar'], 'games' => (int) $r['games'],
            'wins' => (int) $r['wins'], 'avgPlace' => round((float) $r['avg_place'], 2),
            'captures' => (int) $r['captures'],
        ], $rows);
    }

    /**
     * Enregistre le résultat des joueurs connectés à la fin d'une partie.
     * Un joueur parti en cours de route (remplacé par un bot) compte comme
     * abandon, classé dernier.
     */
    public function recordResults(array $g, array $players): void
    {
        $s = $g['state'];
        $n = count($s['seats']);
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_results (account_id, game_code, mode, place, players, humans, abandoned,
                                       rolls, sixes, captures, captured, duration, finished_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($players as $p) {
            if ($p['account_id'] === null || $p['color'] === null || !in_array($p['color'], $s['seats'], true)) {
                continue;
            }
            $c = $p['color'];
            $abandoned = $p['is_bot'];
            $place = $abandoned ? $n : array_search($c, $s['ranking'], true) + 1;
            $st = $s['stats'][$c];
            $stmt->execute([
                $p['account_id'], $g['code'], $g['mode'], $place, $n, (int) ($s['humans'] ?? 1),
                $abandoned ? 1 : 0, $st['rolls'], $st['sixes'], $st['captures'], $st['captured'],
                (int) round(($s['finishedAt'] ?? 0) - ($s['startedAt'] ?? 0)), time(),
            ]);
        }
    }
}
