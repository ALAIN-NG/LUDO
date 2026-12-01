<?php
declare(strict_types=1);

namespace Ludo;

/**
 * Moteur de règles du Ludo — code pur, sans base de données ni réseau,
 * donc entièrement testable (voir tests/EngineTest.php).
 *
 * Modèle d'un pion : sa progression depuis sa case de départ.
 *   -1        : dans la maison (base)
 *    0 .. 50  : sur le circuit commun (0 = case de départ de sa couleur)
 *   51 .. 55  : dans son couloir d'arrivée (inaccessible aux autres)
 *   56        : arrivé au centre
 *
 * Case absolue du circuit (0..51) = (DEPART[couleur] + progression) % 52.
 */
final class Engine
{
    public const COLORS = ['red', 'yellow', 'blue', 'green']; // sens horaire
    public const START = ['red' => 0, 'yellow' => 13, 'blue' => 26, 'green' => 39];
    public const SAFE = [0, 8, 13, 21, 26, 34, 39, 47];
    public const LAST_TRACK = 50;
    public const FINISH = 56;
    public const MAX_EVENTS = 80;

    public const DEFAULT_SETTINGS = [
        'bonusSix'     => true,  // un 6 donne un nouveau lancer
        'bonusCapture' => true,  // capturer un pion donne un nouveau lancer
        'bonusFinish'  => true,  // amener un pion au centre donne un nouveau lancer
        'tripleSix'    => true,  // trois 6 d'affilée : le tour est perdu
        'safeCells'    => true,  // cases étoilées et cases de départ protégées
        'turnTimeout'  => 30,    // secondes par action (0 = illimité)
    ];

    // Durées indicatives des animations côté client (s), pour cadencer bots et minuteur.
    public const T_ROLL = 0.9;
    public const T_STEP = 0.28;

    public static function absCell(string $color, int $progress): int
    {
        return (self::START[$color] + $progress) % 52;
    }

    /** État vide d'un salon (avant le début de la partie). */
    public static function lobbyState(): array
    {
        return ['phase' => 'lobby', 'seq' => 0, 'events' => []];
    }

    /**
     * Nouvelle partie. L'historique et le compteur d'événements du salon
     * sont conservés pour que les clients ne ratent rien.
     */
    public static function newGame(array $colors, array $settings, float $now, ?array $prev = null, ?string $first = null): array
    {
        $seats = array_values(array_filter(self::COLORS, static fn ($c) => in_array($c, $colors, true)));
        if (count($seats) < 2) {
            throw new GameError('Il faut au moins 2 joueurs pour commencer.');
        }
        $first ??= $seats[random_int(0, count($seats) - 1)];

        $s = [
            'phase'     => 'playing',
            'settings'  => array_replace(self::DEFAULT_SETTINGS, $settings),
            'seats'     => $seats,
            'pawns'     => [],
            'turn'      => $first,
            'step'      => 'roll',
            'dice'      => null,
            'sixes'     => 0,
            'legal'     => [],
            'ranking'   => [],
            'stepAt'    => $now,
            'startedAt' => $now,
            'stats'     => [],
            'afk'       => [],
            'away'      => [],
            'seq'       => (int) ($prev['seq'] ?? 0),
            'events'    => $prev['events'] ?? [],
        ];
        foreach ($seats as $c) {
            $s['pawns'][$c] = [-1, -1, -1, -1];
            $s['stats'][$c] = ['rolls' => 0, 'sixes' => 0, 'captures' => 0, 'captured' => 0, 'steps' => 0];
            $s['afk'][$c] = 0;
            $s['away'][$c] = false;
        }
        self::event($s, $now, ['type' => 'start', 'color' => $first]);
        self::event($s, $now, ['type' => 'turn', 'color' => $first]);
        return $s;
    }

    public static function event(array &$s, float $now, array $e): void
    {
        $s['seq'] = ($s['seq'] ?? 0) + 1;
        $e = ['seq' => $s['seq'], 't' => round($now, 3)] + $e;
        $s['events'][] = $e;
        if (count($s['events']) > self::MAX_EVENTS) {
            $s['events'] = array_slice($s['events'], -self::MAX_EVENTS);
        }
    }

    /** Indices des pions jouables pour ce dé. */
    public static function legalMoves(array $s, string $color, int $dice): array
    {
        $out = [];
        foreach ($s['pawns'][$color] as $i => $p) {
            if ($p === self::FINISH) {
                continue;
            }
            if ($p === -1) {
                if ($dice === 6) {
                    $out[] = $i;
                }
            } elseif ($p + $dice <= self::FINISH) {
                $out[] = $i;
            }
        }
        return $out;
    }

    private static function assertTurn(array $s, string $color, string $step): void
    {
        if (($s['phase'] ?? '') !== 'playing') {
            throw new GameError("La partie n'est pas en cours.");
        }
        if ($s['turn'] !== $color) {
            throw new GameError("Ce n'est pas votre tour.");
        }
        if ($s['step'] !== $step) {
            throw new GameError($step === 'roll' ? 'Vous devez déplacer un pion.' : "Lancez d'abord le dé.");
        }
    }

    /** Lancer du dé. La valeur est tirée par l'appelant (random_int côté serveur). */
    public static function roll(array $s, string $color, int $value, float $now): array
    {
        self::assertTurn($s, $color, 'roll');
        if ($value < 1 || $value > 6) {
            throw new \InvalidArgumentException('Valeur de dé hors limites');
        }
        $set = $s['settings'];
        $s['stats'][$color]['rolls']++;
        $s['sixes'] = $value === 6 ? $s['sixes'] + 1 : 0;
        if ($value === 6) {
            $s['stats'][$color]['sixes']++;
        }
        self::event($s, $now, ['type' => 'roll', 'color' => $color, 'value' => $value]);
        $after = $now + self::T_ROLL;

        if ($value === 6 && $set['tripleSix'] && $s['sixes'] >= 3) {
            self::event($s, $now, ['type' => 'pass', 'color' => $color, 'reason' => 'triple6']);
            return self::nextTurn($s, $now, $after + 0.6);
        }

        $legal = self::legalMoves($s, $color, $value);
        if ($legal === []) {
            if ($value === 6 && $set['bonusSix']) {
                self::event($s, $now, ['type' => 'bonus', 'color' => $color, 'reason' => 'six']);
                $s['dice'] = $value;
                $s['legal'] = [];
                $s['step'] = 'roll';
                $s['stepAt'] = $after + 0.4;
                return $s;
            }
            self::event($s, $now, ['type' => 'pass', 'color' => $color, 'reason' => 'nomove']);
            return self::nextTurn($s, $now, $after + 0.6);
        }

        $s['dice'] = $value;
        $s['legal'] = $legal;
        $s['step'] = 'move';
        $s['stepAt'] = $after;
        return $s;
    }

    /** Déplacement du pion $pawn de la couleur $color avec le dé courant. */
    public static function move(array $s, string $color, int $pawn, float $now): array
    {
        self::assertTurn($s, $color, 'move');
        if (!in_array($pawn, $s['legal'], true)) {
            throw new GameError('Ce pion ne peut pas bouger avec ce dé.');
        }
        $set = $s['settings'];
        $dice = (int) $s['dice'];
        $from = $s['pawns'][$color][$pawn];
        $to = $from === -1 ? 0 : $from + $dice;
        $s['pawns'][$color][$pawn] = $to;
        $steps = $from === -1 ? 1 : $dice;
        $s['stats'][$color]['steps'] += $steps;

        // Capture : seulement sur le circuit commun, hors cases protégées.
        $captured = [];
        if ($to <= self::LAST_TRACK) {
            $cell = self::absCell($color, $to);
            $protected = $set['safeCells'] && in_array($cell, self::SAFE, true);
            if (!$protected) {
                foreach ($s['seats'] as $c) {
                    if ($c === $color) {
                        continue;
                    }
                    foreach ($s['pawns'][$c] as $j => $q) {
                        if ($q >= 0 && $q <= self::LAST_TRACK && self::absCell($c, $q) === $cell) {
                            $captured[] = ['color' => $c, 'pawn' => $j, 'from' => $q];
                            $s['pawns'][$c][$j] = -1;
                            $s['stats'][$c]['captured']++;
                            $s['stats'][$color]['captures']++;
                        }
                    }
                }
            }
        }

        self::event($s, $now, [
            'type' => 'move', 'color' => $color, 'pawn' => $pawn,
            'from' => $from, 'to' => $to, 'captured' => $captured,
        ]);
        $after = $now + $steps * self::T_STEP + ($captured ? 0.6 : 0.15);

        $done = false;
        if ($to === self::FINISH && count(array_filter($s['pawns'][$color], static fn ($p) => $p === self::FINISH)) === 4) {
            $s['ranking'][] = $color;
            $done = true;
            self::event($s, $now, ['type' => 'finish', 'color' => $color, 'place' => count($s['ranking'])]);
        }

        // Fin de partie : il ne reste qu'un joueur (ou aucun) en course.
        $remaining = array_values(array_filter($s['seats'], static fn ($c) => !in_array($c, $s['ranking'], true)));
        if (count($remaining) <= 1) {
            foreach ($remaining as $c) {
                $s['ranking'][] = $c;
            }
            $s['phase'] = 'finished';
            $s['step'] = 'none';
            $s['dice'] = $dice;
            $s['legal'] = [];
            $s['stepAt'] = $after;
            $s['finishedAt'] = $now;
            self::event($s, $now, ['type' => 'end', 'ranking' => $s['ranking']]);
            return $s;
        }

        $bonus = !$done && (
            ($dice === 6 && $set['bonusSix'])
            ||($captured && $set['bonusCapture'])
            || ($to === self::FINISH && $set['bonusFinish'])
        );
        if ($bonus) {
            if ($dice !== 6) {
                $s['sixes'] = 0;
            }
            $reason = $captured && $set['bonusCapture'] ? 'capture' : ($to === self::FINISH && $set['bonusFinish'] && $dice !== 6 ? 'finish' : 'six');
            self::event($s, $now, ['type' => 'bonus', 'color' => $color, 'reason' => $reason]);
            $s['step'] = 'roll';
            $s['legal'] = [];
            $s['stepAt'] = $after;
            return $s;
        }
        return self::nextTurn($s, $now, $after);
    }

    public static function nextTurn(array $s, float $now, float $at): array
    {
        $seats = $s['seats'];
        $i = array_search($s['turn'], $seats, true);
        for ($k = 1; $k <= count($seats); $k++) {
            $c = $seats[($i + $k) % count($seats)];
            if (!in_array($c, $s['ranking'], true)) {
                $s['turn'] = $c;
                break;
            }
        }
        $s['step'] = 'roll';
        $s['dice'] = null;
        $s['legal'] = [];
        $s['sixes'] = 0;
        $s['stepAt'] = $at;
        self::event($s, $now, ['type' => 'turn', 'color' => $s['turn']]);
        return $s;
    }
}
