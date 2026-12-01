<?php
/**
 * Configuration du jeu.
 *
 * Ne modifiez pas ce fichier pour votre machine : créez plutôt
 * `config.local.php` qui retourne uniquement les clés à remplacer, par ex.
 *
 *   <?php return ['db' => ['user' => 'ludo', 'pass' => 'motdepasse']];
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

    // Limites de débit : [nombre de requêtes, fenêtre en secondes].
    'rate_limits' => [
        'create' => [10, 60],
        'join'   => [20, 60],
        'action' => [120, 60],
        'chat'   => [6, 10],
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

return $config;
