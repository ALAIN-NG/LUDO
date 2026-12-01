<?php
/**
 * Tests d'intégration : enregistrement des résultats et classement.
 * Utilise directement la base configurée (MySQL démarré, sql/ludo.sql importé).
 * Lancer : php tests/ResultsTest.php
 */
declare(strict_types=1);

use Ludo\AccountService;
use Ludo\Db;
use Ludo\GameService;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Db::connect($config['db']);
$accounts = new AccountService($pdo);
$svc = new GameService($pdo, $config, $accounts);

$passed = 0;
$failed = 0;
function check(string $name, bool $cond, string $info = ''): void
{
    global $passed, $failed;
    $cond ? $passed++ : $failed++;
    echo ($cond ? '  ✔ ' : '  ✘ ') . $name . ($cond ? '' : " $info") . "\n";
}

/** Modifie l'état JSON d'une partie (pour placer les pions près de l'arrivée). */
function patch(PDO $pdo, string $code, array $patch): void
{
    $st = $pdo->prepare('SELECT state FROM games WHERE code = ?');
    $st->execute([$code]);
    $s = json_decode($st->fetchColumn(), true);
    $s = array_replace($s, $patch);
    $pdo->prepare('UPDATE games SET state = ? WHERE code = ?')->execute([json_encode($s), $code]);
}

echo "Résultats et classement\n";

$name = 'R' . substr(bin2hex(random_bytes(4)), 0, 7);
$acc = $accounts->register($name, 'motdepasse-solide', 'lion')['account'];

// Partie locale : le compte (rouge) contre un bot ; on place rouge à un pas de la victoire.
$g = $svc->createLocal(
    ['red' => ['type' => 'human', 'name' => 'Moi', 'avatar' => 'lion'], 'blue' => ['type' => 'bot', 'level' => 'easy']],
    ['turnTimeout' => 0],
    $acc
);
$state = $svc->state($g['code'], $g['token'], 0);
$me = array_values(array_filter($state['players'], fn ($p) => $p['color'] === 'red'))[0];
check('le compte est rattaché au premier joueur humain', $me['name'] === $name && $me['verified'] === true);

patch($pdo, $g['code'], [
    'turn' => 'red', 'step' => 'move', 'dice' => 1, 'legal' => [3],
    'pawns' => ['red' => [56, 56, 56, 55], 'blue' => [10, -1, -1, -1]],
    'stats' => ['red' => ['rolls' => 40, 'sixes' => 7, 'captures' => 3, 'captured' => 1, 'steps' => 220],
                'blue' => ['rolls' => 38, 'sixes' => 5, 'captures' => 1, 'captured' => 3, 'steps' => 120]],
]);
$svc->move($g['code'], $g['token'], 3);
$state = $svc->state($g['code'], $g['token'], 0);
check('la partie est terminée', $state['status'] === 'finished' && $state['state']['ranking'][0] === 'red');

$p = $accounts->profile($acc);
check('le résultat est enregistré', $p['all']['games'] === 1 && $p['all']['wins'] === 1 && $p['all']['captures'] === 3);
check('une partie contre un bot n\'est pas « classée »', $p['ranked']['games'] === 0);
check('dernières parties : place 1 sur 2', ($p['recent'][0]['place'] ?? 0) === 1 && $p['recent'][0]['players'] === 2);

// Une relecture de l'état ne doit pas réenregistrer le résultat.
$svc->state($g['code'], $g['token'], 0);
check('pas de double enregistrement', $accounts->profile($acc)['all']['games'] === 1);

$all = $accounts->leaderboard(false);
check('présent dans le classement « toutes parties »', in_array($name, array_column($all, 'name'), true));
$ranked = $accounts->leaderboard(true);
check('absent du classement « parties entre humains »', !in_array($name, array_column($ranked, 'name'), true));

// Nettoyage.
$svc->leave($g['code'], $g['token']);
$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([$acc['id']]);

echo "\n$passed réussi(s), $failed échec(s)\n";
exit($failed === 0 ? 0 : 1);
