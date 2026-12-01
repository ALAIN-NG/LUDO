<?php
/**
 * Configuration du jeu.
 *
 * Trois niveaux, du plus faible au plus fort :
 *   1. les valeurs ci-dessous (adaptées à XAMPP) ;
 *   2. `config.local.php`, qui retourne seulement les clés à remplacer, par ex.
 *        <?php return ['db' => ['user' => 'ludo', 'pass' => 'motdepasse']];
 *   3. les variables d'environnement (hébergement Docker / Render), par ex.
 *        DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_SSL=1,
 *        LUDO_REALTIME=1, LUDO_INTERNAL_SECRET=...
 */
declare(strict_types=1);

$config = [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'ludo_v2',
        'user'    => 'root',   // XAMPP par défaut
        'pass'    => '',
        'charset' => 'utf8mb4',
        'ssl'     => false,    // true pour une base distante (TiDB Cloud, etc.)
        'ssl_ca'  => '/etc/ssl/certs/ca-certificates.crt',
    ],

    // true uniquement en développement : affiche le détail des erreurs serveur.
    'debug' => false,

    // Une partie sans activité pendant ce délai est supprimée.
    'game_ttl_hours' => 12,

    // Un joueur dont le navigateur ne donne plus signe de vie depuis
    // ce nombre de secondes est considéré hors ligne (un bot joue pour lui).
    'offline_after' => 20,

    // Délai (s) avant qu'un bot joue, pour laisser le temps de suivre.
    'bot_delay' => 0.5,

    // Temps réel (version déployée) : un petit serveur WebSocket prévient les
    // navigateurs dès qu'une partie change. Désactivé sous XAMPP : le jeu
    // interroge alors le serveur toutes les 0,45 s, comme avant.
    'realtime' => [
        'enabled'    => false,
        'notify_url' => 'http://127.0.0.1:8090/notify',
        'secret'     => '',   // secret partagé PHP <-> serveur WebSocket
    ],

    // Limites de débit : [nombre de requêtes, fenêtre en secondes].
    'rate_limits' => [
        'create'    => [10, 60],
        'join'      => [20, 60],
        'action'    => [120, 60],
        'chat'      => [6, 10],
        'auth'      => [10, 300],  // connexions / inscriptions par IP
        'auth_name' => [8, 300],   // tentatives de connexion par pseudo (anti force brute)
    ],
];

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $override = require $local;
    if (is_array($override)) {
        $config = array_replace_recursive($config, $override);
    }
}

// Variables d'environnement (Docker, Render…).
$env = static function (string $name): ?string {
    $v = getenv($name);
    return $v === false || $v === '' ? null : $v;
};
foreach (['host' => 'DB_HOST', 'name' => 'DB_NAME', 'user' => 'DB_USER', 'pass' => 'DB_PASS'] as $k => $var) {
    if (($v = $env($var)) !== null) {
        $config['db'][$k] = $v;
    }
}
if (($v = $env('DB_PORT')) !== null) {
    $config['db']['port'] = (int) $v;
}
if (($v = $env('DB_SSL')) !== null) {
    $config['db']['ssl'] = in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}
if (($v = $env('DB_SSL_CA')) !== null) {
    $config['db']['ssl_ca'] = $v;
}
if (($v = $env('LUDO_REALTIME')) !== null) {
    $config['realtime']['enabled'] = in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}
if (($v = $env('LUDO_INTERNAL_SECRET')) !== null) {
    $config['realtime']['secret'] = $v;
}
if (($v = $env('LUDO_DEBUG')) !== null) {
    $config['debug'] = $v === '1';
}

return $config;
