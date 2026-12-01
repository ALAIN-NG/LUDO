<?php
/**
 * Point d'entrée unique de l'API JSON.
 *
 *   GET  api.php?action=state&code=XXXXX&since=N     (en-tête X-Ludo-Token)
 *   POST api.php?action=<action>   corps JSON        (en-tête X-Ludo-Token sauf create/join)
 *
 * Aucun cookie n'est utilisé : le jeton est envoyé explicitement dans un
 * en-tête, ce qui rend l'API insensible aux attaques CSRF.
 */
declare(strict_types=1);

use Ludo\AccountService;
use Ludo\Db;
use Ludo\GameError;
use Ludo\GameService;
use Ludo\RateLimiter;
use Ludo\Realtime;
use Ludo\Validate;

$config = require __DIR__ . '/src/bootstrap.php';

ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    throw new ErrorException($msg, 0, $no, $file, $line);
});

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function body(): array
{
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($type, 'application/json') !== 0) {
        throw new GameError('Content-Type application/json attendu.', 415);
    }
    $raw = file_get_contents('php://input', false, null, 0, 16384);
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new GameError('Corps JSON invalide.', 400);
    }
    return $data;
}

/** Jeton de compte (facultatif), envoyé dans l'en-tête X-Ludo-Account. */
function accountToken(): ?string
{
    $t = $_SERVER['HTTP_X_LUDO_ACCOUNT'] ?? '';
    return is_string($t) && preg_match('/^[a-f0-9]{64}$/', $t) ? $t : null;
}

function token(): string
{
    $t = $_SERVER['HTTP_X_LUDO_TOKEN'] ?? '';
    if (!is_string($t) || !preg_match('/^[a-f0-9]{64}$/', $t)) {
        throw new GameError('Session de jeu absente ou invalide.', 401);
    }
    return $t;
}

try {
    $action = $_GET['action'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    $pdo = Db::connect($config['db']);
    $accounts = new AccountService($pdo);
    $realtime = new Realtime($config['realtime']);
    $svc = new GameService($pdo, $config, $accounts, $realtime);

    // Actions internes, réservées au serveur WebSocket du conteneur (secret partagé).
    if (str_starts_with($action, 'internal_')) {
        $secret = (string) ($config['realtime']['secret'] ?? '');
        $given = $_SERVER['HTTP_X_LUDO_INTERNAL'] ?? '';
        if ($secret === '' || !is_string($given) || !hash_equals($secret, $given)) {
            throw new GameError('Action inconnue.', 404);
        }
        if ($action === 'internal_tick') {
            respond(['ok' => true, 'changed' => $svc->tick(Validate::code($_GET['code'] ?? null))]);
        }
        if ($action === 'internal_cleanup') {
            $svc->cleanup();
            respond(['ok' => true]);
        }
        throw new GameError('Action inconnue.', 404);
    }
    $limiter = new RateLimiter($pdo, $config['rate_limits']);

    if ($action === 'state') {
        if ($method !== 'GET') {
            throw new GameError('Méthode non autorisée.', 405);
        }
        $code = Validate::code($_GET['code'] ?? null);
        $since = filter_var($_GET['since'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        respond(['ok' => true] + $svc->state($code, token(), $since === false ? 0 : $since));
    }

    if ($action === 'leaderboard' && $method === 'GET') {
        respond(['ok' => true, 'rows' => $accounts->leaderboard(($_GET['scope'] ?? 'ranked') !== 'all')]);
    }
    if ($action === 'me' && $method === 'GET') {
        $acc = $accounts->fromToken(accountToken());
        if ($acc === null) {
            throw new GameError('Session expirée : reconnecte-toi.', 401);
        }
        respond(['ok' => true] + $accounts->profile($acc));
    }

    if ($method !== 'POST') {
        throw new GameError('Méthode non autorisée.', 405);
    }
    $in = body();
    $account = $accounts->fromToken(accountToken());

    switch ($action) {
        case 'register':
            $limiter->hit('auth', $ip);
            $name = Validate::name($in['name'] ?? null);
            $pass = Validate::password($in['password'] ?? null);
            if (mb_strtolower($pass) === mb_strtolower($name)) {
                throw new GameError('Le mot de passe ne doit pas être ton pseudo.');
            }
            respond(['ok' => true] + $accounts->register($name, $pass, Validate::avatar($in['avatar'] ?? null)));

        case 'login':
            $limiter->hit('auth', $ip);
            $name = Validate::name($in['name'] ?? null);
            $limiter->hit('auth_name', mb_strtolower($name));
            $pass = $in['password'] ?? null;
            if (!is_string($pass) || $pass === '' || strlen($pass) > 72) {
                throw new GameError('Pseudo ou mot de passe incorrect.', 401);
            }
            respond(['ok' => true] + $accounts->login($name, $pass));

        case 'logout':
            if (($t = accountToken()) !== null) {
                $accounts->logout($t);
            }
            respond(['ok' => true]);

        case 'account_avatar':
            if ($account === null) {
                throw new GameError('Session expirée : reconnecte-toi.', 401);
            }
            $accounts->setAvatar($account['id'], Validate::avatar($in['avatar'] ?? null));
            respond(['ok' => true]);

        case 'create_online':
            $limiter->hit('create', $ip);
            respond(['ok' => true] + $svc->createOnline(
                Validate::name($in['name'] ?? null),
                Validate::avatar($in['avatar'] ?? null),
                Validate::settings($in['settings'] ?? []),
                $account
            ));

        case 'create_local':
            $limiter->hit('create', $ip);
            $seats = [];
            if (!is_array($in['seats'] ?? null)) {
                throw new GameError('Sièges invalides.');
            }
            foreach ($in['seats'] as $color => $seat) {
                $color = Validate::color($color);
                if (!is_array($seat) || !in_array($seat['type'] ?? '', ['human', 'bot'], true)) {
                    continue;
                }
                $seats[$color] = $seat['type'] === 'bot'
                    ? ['type' => 'bot', 'level' => Validate::level($seat['level'] ?? null)]
                    : ['type' => 'human', 'name' => Validate::name($seat['name'] ?? null), 'avatar' => Validate::avatar($seat['avatar'] ?? null)];
            }
            respond(['ok' => true] + $svc->createLocal($seats, Validate::settings($in['settings'] ?? []), $account));

        case 'join':
            $limiter->hit('join', $ip);
            respond(['ok' => true] + $svc->join(
                Validate::code($in['code'] ?? null),
                $account ? $account['name'] : Validate::name($in['name'] ?? null),
                Validate::avatar($in['avatar'] ?? null),
                $account
            ));
    }

    // Actions authentifiées.
    $token = token();
    $code = Validate::code($in['code'] ?? null);
    $limiter->hit($action === 'chat' ? 'chat' : 'action', $token);

    switch ($action) {
        case 'color':
            $svc->setColor($code, $token, Validate::color($in['color'] ?? null));
            break;
        case 'add_bot':
            $svc->addBot($code, $token, Validate::color($in['color'] ?? null), Validate::level($in['level'] ?? null));
            break;
        case 'remove':
            $svc->removePlayer($code, $token, Validate::int($in['playerId'] ?? null, 1, PHP_INT_MAX, 'Joueur'));
            break;
        case 'settings':
            $svc->updateSettings($code, $token, Validate::settings($in['settings'] ?? []));
            break;
        case 'start':
            $svc->start($code, $token);
            break;
        case 'spectate':
            $svc->spectate($code, $token);
            break;
        case 'roll':
            $svc->roll($code, $token);
            break;
        case 'move':
            $svc->move($code, $token, Validate::pawn($in['pawn'] ?? null));
            break;
        case 'back':
            $svc->back($code, $token);
            break;
        case 'chat':
            isset($in['emoji'])
                ? $svc->chat($code, $token, null, Validate::emoji($in['emoji']))
                : $svc->chat($code, $token, Validate::chat($in['text'] ?? null), null);
            break;
        case 'rematch':
            $svc->rematch($code, $token);
            break;
        case 'leave':
            $svc->leave($code, $token);
            break;
        default:
            throw new GameError('Action inconnue.', 404);
    }
    respond(['ok' => true]);
} catch (GameError $e) {
    respond(['ok' => false, 'error' => $e->getMessage()], $e->httpStatus());
} catch (Throwable $e) {
    error_log('[ludo] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $msg = ($config['debug'] ?? false) ? $e->getMessage() : 'Erreur interne du serveur.';
    if ($e instanceof PDOException && !($config['debug'] ?? false)) {
        $db = $config['db']['name'];
        $msg = match ((int) ($e->errorInfo[1] ?? 0)) {
            1049    => "La base « $db » n'existe pas : importez sql/ludo.sql dans phpMyAdmin (onglet Importer).",
            1045    => 'MySQL refuse la connexion : vérifiez l\'utilisateur et le mot de passe (config.local.php).',
            2002    => 'MySQL ne répond pas : démarrez MySQL dans le panneau XAMPP.',
            default => 'Base de données indisponible. Vérifiez que MySQL est démarré et que sql/ludo.sql a été importé.',
        };
    }
    respond(['ok' => false, 'error' => $msg], 500);
}
