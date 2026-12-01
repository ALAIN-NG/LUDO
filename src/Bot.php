<?php
declare(strict_types=1);

namespace Ludo;

/**
 * Intelligence des bots. Trois niveaux :
 *  - easy   : coup au hasard parmi les coups légaux ;
 *  - medium : priorités simples (capturer > arriver > sortir > avancer) ;
 *  - hard   : recherche « expectimax » à un coup : pour chaque coup possible,
 *             il envisage les 6 lancers de l'adversaire suivant et sa meilleure
 *             réponse, puis évalue la position (valeur des pions pondérée par
 *             leur probabilité d'être capturés).
 */
final class Bot
{
    public static function choose(array $s, string $color, string $level): int
    {
        $legal = $s['legal'];
        if (count($legal) === 1 || $level === 'easy') {
            return $legal[array_rand($legal)];
        }
        $best = $legal[0];
        $bestScore = -INF;
        foreach ($legal as $pawn) {
            $score = $level === 'hard' ? self::scoreHard($s, $color, $pawn) : self::scoreMedium($s, $color, $pawn);
            $score += mt_rand(0, 100) / 1000; // départage aléatoire
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $pawn;
            }
        }
        return $best;
    }

    /** Résultat hypothétique d'un coup : [départ, arrivée, pions capturés (progressions)]. */
    private static function simulate(array $s, string $color, int $pawn): array
    {
        $from = $s['pawns'][$color][$pawn];
        $to = $from === -1 ? 0 : $from + (int) $s['dice'];
        $victims = [];
        if ($to <= Engine::LAST_TRACK) {
            $cell = Engine::absCell($color, $to);
            if (!($s['settings']['safeCells'] && in_array($cell, Engine::SAFE, true))) {
                foreach ($s['seats'] as $c) {
                    if ($c === $color) {
                        continue;
                    }
                    foreach ($s['pawns'][$c] as $q) {
                        if ($q >= 0 && $q <= Engine::LAST_TRACK && Engine::absCell($c, $q) === $cell) {
                            $victims[] = $q;
                        }
                    }
                }
            }
        }
        return [$from, $to, $victims];
    }

    private static function isSafe(array $s, int $cell): bool
    {
        return $s['settings']['safeCells'] && in_array($cell, Engine::SAFE, true);
    }

    /** Nombre de pions adverses pouvant atteindre cette case au prochain lancer. */
    public static function threats(array $s, string $color, int $cell): int
    {
        if (self::isSafe($s, $cell)) {
            return 0;
        }
        $n = 0;
        foreach ($s['seats'] as $c) {
            if ($c === $color || in_array($c, $s['ranking'], true)) {
                continue;
            }
            foreach ($s['pawns'][$c] as $q) {
                if ($q >= 0 && $q <= Engine::LAST_TRACK) {
                    $dist = ($cell - Engine::absCell($c, $q) + 52) % 52;
                    if ($dist >= 1 && $dist <= 6 && $q + $dist <= Engine::LAST_TRACK) {
                        $n++;
                    }
                } elseif ($q === -1 && $cell === Engine::START[$c]) {
                    $n++; // sortie sur un 6 (cases de départ non protégées)
                }
            }
        }
        return $n;
    }

    private static function scoreMedium(array $s, string $color, int $pawn): float
    {
        [$from, $to, $victims] = self::simulate($s, $color, $pawn);
        $score = $to / 10;
        if ($victims) {
            $score += 100;
        }
        if ($to === Engine::FINISH) {
            $score += 60;
        }
        if ($from === -1) {
            $score += 50;
        }
        if ($from <= Engine::LAST_TRACK && $to > Engine::LAST_TRACK) {
            $score += 30;
        }
        if ($to <= Engine::LAST_TRACK && self::isSafe($s, Engine::absCell($color, $to))) {
            $score += 20;
        }
        return $score;
    }

    // ---- Niveau difficile : expectimax à un coup -------------------------

    private const EXTRA_TURN = 8.0;

    /** Valeur d'un pion selon sa progression. */
    private static function pawnValue(int $p): float
    {
        if ($p < 0) {
            return 0.0;
        }
        if ($p <= Engine::LAST_TRACK) {
            return 20 + 1.2 * $p;
        }
        if ($p < Engine::FINISH) {
            return 90 + ($p - 51) * 2;
        }
        return 105.0;
    }

    /** Probabilité qu'un pion soit capturé au prochain tour de table. */
    private static function risk(array $s, string $color, int $p): float
    {
        if ($p < 0 || $p > Engine::LAST_TRACK) {
            return 0.0;
        }
        $cell = Engine::absCell($color, $p);
        if (self::isSafe($s, $cell)) {
            return 0.0;
        }
        $safe = 1.0;
        foreach ($s['seats'] as $o) {
            if ($o === $color || in_array($o, $s['ranking'], true)) {
                continue;
            }
            foreach ($s['pawns'][$o] as $q) {
                if ($q >= 0 && $q <= Engine::LAST_TRACK) {
                    $d = ($cell - Engine::absCell($o, $q) + 52) % 52;
                    if ($q + $d > Engine::LAST_TRACK) {
                        continue; // l'adversaire entre dans son couloir avant
                    }
                    if ($d >= 1 && $d <= 6) {
                        $safe *= 5 / 6;
                    } elseif ($d >= 7 && $d <= 12) {
                        $safe *= 35 / 36; // 6 puis complément
                    }
                } elseif ($q === -1 && $cell === Engine::START[$o]) {
                    $safe *= 5 / 6;
                }
            }
        }
        return 1 - $safe;
    }

    /** Évaluation d'une position du point de vue de $me. */
    public static function evaluate(array $s, string $me): float
    {
        $mine = 0.0;
        $opp = 0.0;
        $n = 0;
        foreach ($s['seats'] as $c) {
            $v = 0.0;
            foreach ($s['pawns'][$c] as $p) {
                $v += self::pawnValue($p) * (1 - self::risk($s, $c, $p));
            }
            if ($c === $me) {
                $mine = $v;
            } else {
                $opp += $v;
                $n++;
            }
        }
        return $mine - ($n ? $opp / $n : 0.0) * (1 + 0.25 * ($n - 1));
    }

    private static function scoreHard(array $s, string $color, int $pawn): float
    {
        $t = Engine::move($s, $color, $pawn, 0.0);
        if ($t['phase'] !== 'playing') {
            return 1e6;
        }
        if (in_array($color, $t['ranking'], true)) {
            return 1e5;
        }
        if ($t['turn'] === $color) {
            return self::evaluate($t, $color) + self::EXTRA_TURN;
        }
        // Moyenne sur les 6 lancers de l'adversaire suivant, qui joue au mieux pour lui.
        $o = $t['turn'];
        $sum = 0.0;
        for ($d = 1; $d <= 6; $d++) {
            $u = $t;
            $u['sixes'] = 0;
            $u = Engine::roll($u, $o, $d, 0.0);
            if ($u['turn'] === $o && $u['step'] === 'move') {
                $worst = INF;
                foreach ($u['legal'] as $q) {
                    $w = Engine::move($u, $o, $q, 0.0);
                    $v = $w['phase'] === 'playing' ? self::evaluate($w, $color) : -1e5;
                    if ($w['phase'] === 'playing' && $w['turn'] === $o) {
                        $v -= self::EXTRA_TURN;
                    }
                    $worst = min($worst, $v);
                }
                $sum += $worst;
            } else {
                $sum += self::evaluate($u, $color);
            }
        }
        return $sum / 6;
    }
}
