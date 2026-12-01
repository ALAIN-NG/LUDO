<?php
/**
 * Tests du moteur de règles et des bots (sans base de données).
 * Lancer : php tests/EngineTest.php
 */
declare(strict_types=1);

use Ludo\Bot;
use Ludo\Engine;
use Ludo\GameError;

require dirname(__DIR__) . '/src/bootstrap.php';

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  ✔ $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✘ $name\n      → " . $e->getMessage() . ' (ligne ' . $e->getLine() . ")\n";
    }
}

function eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(trim("$msg attendu " . json_encode($expected) . ', obtenu ' . json_encode($actual)));
    }
}

function throws(callable $fn, string $contains = ''): void
{
    try {
        $fn();
    } catch (GameError $e) {
        if ($contains !== '' && !str_contains($e->getMessage(), $contains)) {
            throw new RuntimeException("message inattendu : {$e->getMessage()}");
        }
        return;
    }
    throw new RuntimeException('une GameError était attendue');
}

/** Partie à 4 où c'est le tour de $turn, avec des positions imposées. */
function game(string $turn = 'red', array $pawns = [], array $settings = [], array $colors = Engine::COLORS): array
{
    $s = Engine::newGame($colors, $settings, 0.0, null, $turn);
    foreach ($pawns as $c => $p) {
        $s['pawns'][$c] = $p;
    }
    return $s;
}

echo "Moteur de règles\n";

test('nouvelle partie : sièges dans l\'ordre horaire, pions à la maison', function () {
    $s = Engine::newGame(['green', 'red'], [], 0.0, null, 'red');
    eq(['red', 'green'], $s['seats']);
    eq([-1, -1, -1, -1], $s['pawns']['red']);
    eq('roll', $s['step']);
});

test('il faut au moins 2 joueurs', function () {
    throws(fn () => Engine::newGame(['red'], [], 0.0), 'au moins 2');
});

test('sans 6, impossible de sortir : le tour passe', function () {
    $s = Engine::roll(game(), 'red', 4, 0.0);
    eq('yellow', $s['turn']);
    eq('roll', $s['step']);
});

test('un 6 permet de sortir un pion, puis de rejouer', function () {
    $s = Engine::roll(game(), 'red', 6, 0.0);
    eq([0, 1, 2, 3], $s['legal']);
    $s = Engine::move($s, 'red', 2, 0.0);
    eq([-1, -1, 0, -1], $s['pawns']['red']);
    eq('red', $s['turn']);
    eq('roll', $s['step']);
});

test('pas son tour → refusé', function () {
    throws(fn () => Engine::roll(game(), 'blue', 3, 0.0), 'pas votre tour');
});

test('déplacer avant de lancer → refusé', function () {
    throws(fn () => Engine::move(game(), 'red', 0, 0.0), 'Lancez');
});

test('pion non légal → refusé', function () {
    $s = Engine::roll(game('red', ['red' => [10, -1, -1, -1]]), 'red', 3, 0.0);
    throws(fn () => Engine::move($s, 'red', 1, 0.0), 'ne peut pas');
});

test('capture : le pion adverse retourne à la maison et on rejoue', function () {
    // Rouge en case absolue 3 ; jaune (départ 13) à 40 → +2 = 42 = case absolue 3.
    $s = game('yellow', ['red' => [3, -1, -1, -1], 'yellow' => [40, -1, -1, -1]]);
    $s = Engine::roll($s, 'yellow', 2, 0.0);
    $s = Engine::move($s, 'yellow', 0, 0.0);
    eq(-1, $s['pawns']['red'][0]);
    eq(42, $s['pawns']['yellow'][0]);
    eq('yellow', $s['turn'], 'bonus de capture :');
    eq(1, $s['stats']['yellow']['captures']);
});

test('case protégée (étoile) : pas de capture', function () {
    // Case absolue 8 = étoile. Jaune 45 → 47 = case absolue 8.
    $s = game('yellow', ['red' => [8, -1, -1, -1], 'yellow' => [45, -1, -1, -1]]);
    $s = Engine::move(Engine::roll($s, 'yellow', 2, 0.0), 'yellow', 0, 0.0);
    eq(8, $s['pawns']['red'][0]);
    eq('blue', $s['turn']);
});

test('cases protégées désactivées : la capture a lieu', function () {
    $s = game('yellow', ['red' => [8, -1, -1, -1], 'yellow' => [45, -1, -1, -1]], ['safeCells' => false]);
    $s = Engine::move(Engine::roll($s, 'yellow', 2, 0.0), 'yellow', 0, 0.0);
    eq(-1, $s['pawns']['red'][0]);
});

test('couloir d\'arrivée : intouchable', function () {
    $s = game('yellow', ['red' => [52, -1, -1, -1], 'yellow' => [36, -1, -1, -1]]);
    $s = Engine::move(Engine::roll($s, 'yellow', 3, 0.0), 'yellow', 0, 0.0);
    eq(52, $s['pawns']['red'][0]);
});

test('arrivée au nombre exact', function () {
    $s = game('red', ['red' => [53, -1, -1, -1]]);
    $r = Engine::roll($s, 'red', 4, 0.0);
    eq('yellow', $r['turn'], 'un 4 depuis 53 dépasse :');
    $r = Engine::roll($s, 'red', 3, 0.0);
    $r = Engine::move($r, 'red', 0, 0.0);
    eq(56, $r['pawns']['red'][0]);
    eq('red', $r['turn'], 'bonus d\'arrivée :');
});

test('trois 6 d\'affilée : tour perdu', function () {
    $s = game('red', ['red' => [10, 20, -1, -1]]);
    $s = Engine::move(Engine::roll($s, 'red', 6, 0.0), 'red', 0, 0.0);
    $s = Engine::move(Engine::roll($s, 'red', 6, 0.0), 'red', 0, 0.0);
    $s = Engine::roll($s, 'red', 6, 0.0);
    eq('yellow', $s['turn']);
    eq(22, $s['pawns']['red'][0]);
});

test('sans bonus de 6 : le tour passe après un 6', function () {
    $s = game('red', ['red' => [10, -1, -1, -1]], ['bonusSix' => false]);
    $s = Engine::move(Engine::roll($s, 'red', 6, 0.0), 'red', 0, 0.0);
    eq('yellow', $s['turn']);
});

test('les pions arrivés ne sont jamais jouables', function () {
    $s = game('red', ['red' => [56, 56, 56, -1]]);
    eq([3], Engine::legalMoves($s, 'red', 6));
    eq([], Engine::legalMoves($s, 'red', 3));
});

test('fin de partie à 2 : classement complet', function () {
    $s = game('red', ['red' => [56, 56, 56, 55]], [], ['red', 'yellow']);
    $s = Engine::move(Engine::roll($s, 'red', 1, 0.0), 'red', 3, 0.0);
    eq('finished', $s['phase']);
    eq(['red', 'yellow'], $s['ranking']);
});

test('à 3 joueurs, un joueur fini est sauté', function () {
    $s = game('red', ['red' => [56, 56, 56, 55]], [], ['red', 'yellow', 'blue']);
    $s = Engine::move(Engine::roll($s, 'red', 1, 0.0), 'red', 3, 0.0);
    eq('playing', $s['phase']);
    eq(['red'], $s['ranking']);
    eq('yellow', $s['turn']);
    $s = Engine::roll($s, 'yellow', 2, 0.0); // pas de coup
    $s = Engine::roll($s, 'blue', 2, 0.0);
    eq('yellow', $s['turn'], 'rouge (fini) est sauté :');
});

echo "\nBots\n";

test('bot moyen/difficile : préfère capturer', function () {
    foreach (['medium', 'hard'] as $lvl) {
        $s = game('yellow', ['red' => [3, -1, -1, -1], 'yellow' => [40, 20, -1, -1]]);
        $s = Engine::roll($s, 'yellow', 2, 0.0);
        eq(0, Bot::choose($s, 'yellow', $lvl), "$lvl :");
    }
});

test('bot difficile : évite de s\'arrêter devant un adversaire', function () {
    // Jaune peut aller en case abs 20 (bleu juste derrière, abs 17 → menace)
    // ou en case abs 41 (personne derrière). Il doit choisir la seconde.
    $s = game('yellow', [
        'yellow' => [3, 24, -1, -1],         // abs 16 et 37
        'blue'   => [43, -1, -1, -1],        // abs (26+43)%52 = 17
        'red'    => [-1, -1, -1, -1],
        'green'  => [-1, -1, -1, -1],
    ]);
    $s = Engine::roll($s, 'yellow', 4, 0.0);  // pion 0 → abs 20 (menacé), pion 1 → abs 41
    eq(1, Bot::choose($s, 'yellow', 'hard'));
});

test('menaces : comptées correctement', function () {
    $s = game('red', ['red' => [10, -1, -1, -1], 'blue' => [-1, -1, -1, -1], 'yellow' => [-1, -1, -1, -1], 'green' => [20, -1, -1, -1]]);
    // vert progression 20 = abs 7 ; case abs 10 est à 3 cases → 1 menace.
    eq(1, Bot::threats($s, 'red', 10));
    eq(0, Bot::threats($s, 'red', 8), 'étoile :');
});

echo "\nSimulation\n";

test('600 parties complètes entre bots : toujours terminées, invariants respectés', function () {
    $levels = ['easy', 'medium', 'hard'];
    for ($n = 0; $n < 600; $n++) {
        $colors = array_slice(Engine::COLORS, 0, 2 + $n % 3);
        $s = Engine::newGame($colors, ['safeCells' => $n % 5 !== 0, 'tripleSix' => $n % 2 === 0], 0.0);
        $guard = 0;
        while ($s['phase'] === 'playing') {
            if (++$guard > 20000) {
                throw new RuntimeException('partie infinie');
            }
            $c = $s['turn'];
            $s = $s['step'] === 'roll'
                ? Engine::roll($s, $c, random_int(1, 6), 0.0)
                : Engine::move($s, $c, Bot::choose($s, $c, $levels[$guard % 3]), 0.0);
            foreach ($s['pawns'] as $pp) {
                foreach ($pp as $p) {
                    if ($p < -1 || $p > 56) {
                        throw new RuntimeException("progression hors limites : $p");
                    }
                }
            }
            // Jamais deux couleurs sur une même case non protégée.
            $cells = [];
            foreach ($s['pawns'] as $col => $pp) {
                foreach ($pp as $p) {
                    if ($p >= 0 && $p <= 50) {
                        $a = Engine::absCell($col, $p);
                        if ($s['settings']['safeCells'] && in_array($a, Engine::SAFE, true)) {
                            continue;
                        }
                        if (isset($cells[$a]) && $cells[$a] !== $col) {
                            throw new RuntimeException("deux couleurs en case $a");
                        }
                        $cells[$a] = $col;
                    }
                }
            }
        }
        eq(count($colors), count($s['ranking']));
        eq(count($colors), count(array_unique($s['ranking'])));
    }
});

echo "\n$passed réussi(s), $failed échec(s)\n";
exit($failed === 0 ? 0 : 1);
