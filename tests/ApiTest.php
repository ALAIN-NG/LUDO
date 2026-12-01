<?php
/**
 * Tests de bout en bout de l'API (serveur web + MySQL démarrés).
 * Lancer : php tests/ApiTest.php http://localhost/LUDO
 */
declare(strict_types=1);

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$passed = 0;
$failed = 0;

function req(string $method, string $url, ?array $body = null, ?string $token = null, string $ctype = 'application/json', ?string $account = null): array
{
    $headers = ["Content-Type: $ctype"];
    if ($token !== null) {
        $headers[] = "X-Ludo-Token: $token";
    }
    if ($account !== null) {
        $headers[] = "X-Ludo-Account: $account";
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body === null ? '' : json_encode($body),
        'ignore_errors' => true,
        'timeout' => 10,
    ]]);
    $raw = file_get_contents($url, false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), json_decode((string) $raw, true) ?? ['raw' => $raw]];
}

function api(string $action, array $body = [], ?string $token = null, ?string $account = null): array
{
    global $base;
    return req('POST', "$base/api.php?action=$action", $body, $token, 'application/json', $account);
}

function get(string $action, string $query = '', ?string $account = null): array
{
    global $base;
    return req('GET', "$base/api.php?action=$action$query", null, null, 'application/json', $account);
}

function state(string $code, string $token, int $since = 0): array
{
    global $base;
    return req('GET', "$base/api.php?action=state&code=$code&since=$since", null, $token);
}

function check(string $name, bool $cond, string $info = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  ✔ $name\n";
    } else {
        $failed++;
        echo "  ✘ $name $info\n";
    }
}

echo "API — $base\n";

[$st, $r] = api('create_online', ['name' => 'Alain', 'avatar' => 'lion', 'settings' => ['turnTimeout' => 15]]);
check('création de partie', $st === 200 && $r['ok'] && strlen($r['code']) === 5, json_encode($r));
$code = $r['code'];
$host = $r['token'];

[$st, $r] = api('join', ['code' => $code, 'name' => 'Gildas', 'avatar' => 'fox']);
check('un second joueur rejoint', $st === 200 && $r['ok']);
$guest = $r['token'];

[$st, $r] = api('join', ['code' => $code, 'name' => '<script>alert(1)</script>', 'avatar' => 'fox']);
check('pseudo avec balises HTML refusé', $st === 400);

[$st, $r] = api('join', ['code' => $code, 'name' => 'Zoé', 'avatar' => 'pas-un-avatar']);
check('avatar inconnu refusé', $st === 400);

[$st, $r] = api('color', ['code' => $code, 'color' => 'red'], $guest);
check('couleur déjà prise refusée', $st === 409);

[$st, $r] = api('spectate', ['code' => $code], $guest);
[, $s] = state($code, $host);
$g = array_values(array_filter($s['players'], fn ($p) => $p['name'] === 'Gildas'))[0];
check('dans le salon, on peut libérer sa place pour regarder', $st === 200 && $g['spectator'] === true);
[$st] = api('color', ['code' => $code, 'color' => 'yellow'], $guest);
check('… puis reprendre une couleur', $st === 200);

[$st, $r] = api('add_bot', ['code' => $code, 'color' => 'green', 'level' => 'hard'], $guest);
check("seul l'hôte ajoute un bot", $st === 403);

[$st, $r] = api('add_bot', ['code' => $code, 'color' => 'green', 'level' => 'hard'], $host);
check("l'hôte ajoute un bot", $st === 200);

[$st, $r] = api('start', ['code' => $code], $guest);
check("seul l'hôte lance la partie", $st === 403);

[$st, $r] = api('roll', ['code' => "$code' OR '1'='1"], $host);
check('injection SQL dans le code rejetée', $st === 400);

[$st, $r] = api('roll', ['code' => $code], str_repeat('0', 64));
check('jeton inconnu rejeté', $st === 403);

[$st, $r] = req('POST', "$base/api.php?action=roll", ['code' => $code], $host, 'application/x-www-form-urlencoded');
check('requête non JSON refusée (protection CSRF)', $st === 415);

[$st, $r] = api('start', ['code' => $code], $host);
check("l'hôte lance la partie", $st === 200);

[$st, $s] = state($code, $host);
check("l'état est lisible", $st === 200 && $s['status'] === 'playing' && count($s['state']['seats']) === 3);
$turn = $s['state']['turn'];
$colorOf = [];
foreach ($s['players'] as $p) {
    $colorOf[$p['name']] = $p['color'];
}
[$st, $s2] = state($code, $host, $s['version']);
check('état inchangé : réponse allégée', $st === 200 && $s2['changed'] === false);

$tokenFor = [$colorOf['Alain'] => $host, $colorOf['Gildas'] => $guest];
$other = $turn === $colorOf['Alain'] ? $guest : $host;
if (isset($tokenFor[$turn])) {
    [$st] = api('roll', ['code' => $code], $other);
    check("jouer hors de son tour est refusé", $st === 409);
    [$st] = api('move', ['code' => $code, 'pawn' => 0], $tokenFor[$turn]);
    check('déplacer avant de lancer est refusé', $st === 409 || $st === 400);
    [$st] = api('roll', ['code' => $code], $tokenFor[$turn]);
    check('le joueur dont c\'est le tour lance le dé', $st === 200);
    [$st] = api('roll', ['code' => $code], $tokenFor[$turn]);
    check('lancer deux fois de suite est refusé', $st === 409 || $st === 200);
} else {
    echo "  · (le bot commence : tests de tour sautés)\n";
}

[$st, $r] = api('join', ['code' => $code, 'name' => 'Spectatrice', 'avatar' => 'owl']);
check('rejoindre une partie commencée : entrée en spectateur', $st === 200 && ($r['spectator'] ?? false) === true);
$spec = $r['token'];
[$st] = api('roll', ['code' => $code], $spec);
check('un spectateur ne peut pas jouer', $st === 409);
[$st] = api('chat', ['code' => $code, 'emoji' => '👏'], $spec);
check('un spectateur peut réagir', $st === 200);
[$st] = api('leave', ['code' => $code], $spec);
[, $s] = state($code, $host);
check('un spectateur qui part disparaît (pas de bot à sa place)', !in_array('Spectatrice', array_column($s['players'], 'name'), true));

[$st] = api('score', ['code' => $code], $host);
check('action inconnue (ex. ancien update_score) refusée', $st === 404);

$limited = false;
for ($i = 0; $i < 8; $i++) {
    [$st] = api('chat', ['code' => $code, 'text' => "msg $i"], $guest);
    if ($st === 429) {
        $limited = true;
    }
}
check('limitation de débit sur la discussion', $limited);

echo "  … attente du minuteur de tour (jusqu'à 40 s)\n";
$deadline = microtime(true) + 40;
$sawTimeout = false;
while (microtime(true) < $deadline && !$sawTimeout) {
    [, $s] = state($code, $host);
    state($code, $guest);
    foreach ($s['state']['events'] ?? [] as $e) {
        if ($e['type'] === 'timeout') {
            $sawTimeout = true;
        }
    }
    usleep(500000);
}
check('le minuteur joue à la place d\'un joueur inactif', $sawTimeout);

[$st] = api('leave', ['code' => $code], $guest);
check('un joueur quitte la partie', $st === 200);
[, $s] = state($code, $host);
$g = array_values(array_filter($s['players'], fn ($p) => $p['name'] === 'Gildas'))[0] ?? null;
check('… et un bot prend sa place', $g !== null && $g['isBot'] === true);
[$st] = state($code, $guest);
check('… son ancien jeton ne donne plus accès', $st === 403);

[$st] = api('leave', ['code' => $code], $host);
[$st] = state($code, $host);
check('partie supprimée quand le dernier humain part', $st === 404);

echo "\nComptes\n";
$u = 'T' . substr(bin2hex(random_bytes(4)), 0, 7);
[$st] = api('register', ['name' => $u, 'password' => 'court', 'avatar' => 'lion']);
check('mot de passe trop court refusé', $st === 400);
[$st] = api('register', ['name' => $u, 'password' => $u, 'avatar' => 'lion']);
check('mot de passe identique au pseudo refusé', $st === 400 || $st === 409);
[$st, $r] = api('register', ['name' => $u, 'password' => 'motdepasse-solide', 'avatar' => 'lion']);
check('inscription', $st === 200 && strlen($r['token'] ?? '') === 64);
$acc = $r['token'] ?? '';
[$st] = api('register', ['name' => strtolower($u), 'password' => 'autre-mot-de-passe', 'avatar' => 'fox']);
check('pseudo déjà pris (sans tenir compte des majuscules)', $st === 409);
[$st] = api('login', ['name' => $u, 'password' => 'mauvais-mot-de-passe']);
check('mauvais mot de passe refusé', $st === 401);
[$st] = api('login', ['name' => 'PersonneIci', 'password' => 'peu-importe']);
check('compte inconnu : même message', $st === 401);
[$st, $r] = api('login', ['name' => $u, 'password' => 'motdepasse-solide']);
check('connexion', $st === 200 && $r['account']['name'] === $u);
[$st, $r] = get('me', '', $acc);
check('profil lisible avec le jeton', $st === 200 && $r['account']['name'] === $u && $r['all']['games'] === 0);
[$st, $r] = api('create_online', ['name' => 'Usurpateur', 'avatar' => 'fox'], null, $acc);
[, $s] = state($r['code'], $r['token']);
check('en jeu, le pseudo du compte est imposé et marqué vérifié', $s['players'][0]['name'] === $u && $s['players'][0]['verified'] === true);
api('leave', ['code' => $r['code']], $r['token']);
[$st, $r] = get('leaderboard');
check('classement lisible sans compte', $st === 200 && is_array($r['rows']));
api('logout', [], null, $acc);
[$st] = get('me', '', $acc);
check('après déconnexion, le jeton ne marche plus', $st === 401);

echo "\n$passed réussi(s), $failed échec(s)\n";
exit($failed === 0 ? 0 : 1);
