<?php
/**
 * Crée les tables manquantes dans la base configurée (sans rien supprimer).
 * Utilisé au démarrage du conteneur Docker ; peut aussi être lancé à la main :
 *   php bin/migrate.php
 *
 * Source unique du schéma : sql/ludo.sql. On en retire la création de la base,
 * le USE et les DROP, et chaque CREATE TABLE devient CREATE TABLE IF NOT EXISTS.
 */
declare(strict_types=1);

use Ludo\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require dirname(__DIR__) . '/src/bootstrap.php';

$sql = file_get_contents(dirname(__DIR__) . '/sql/ludo.sql');
$sql = preg_replace('/^\s*--.*$/m', '', $sql);
$statements = array_filter(array_map('trim', explode(';', $sql)));

$pdo = null;
for ($attempt = 1; $attempt <= 10; $attempt++) {
    try {
        // Crée la base si elle n'existe pas encore (ex. première mise en ligne sur TiDB Cloud).
        $db = $config['db'];
        $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if (!empty($db['ssl'])) {
            $opts[PDO::MYSQL_ATTR_SSL_CA] = $db['ssl_ca'];
            $opts[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
        $server = new PDO(sprintf('mysql:host=%s;port=%d;charset=%s', $db['host'], $db['port'], $db['charset']), $db['user'], $db['pass'], $opts);
        $name = str_replace('`', '', $db['name']);
        $server->exec("CREATE DATABASE IF NOT EXISTS `$name` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $server = null;
        $pdo = Db::connect($db);
        break;
    } catch (PDOException $e) {
        fwrite(STDERR, "[migrate] base injoignable (essai $attempt/10) : {$e->getMessage()}\n");
        sleep(3);
    }
}
if ($pdo === null) {
    fwrite(STDERR, "[migrate] abandon : base de données injoignable.\n");
    exit(1);
}

foreach ($statements as $st) {
    if (preg_match('/^(CREATE DATABASE|USE |DROP TABLE)/i', $st)) {
        continue;
    }
    $st = preg_replace('/^CREATE TABLE (?!IF NOT EXISTS)/i', 'CREATE TABLE IF NOT EXISTS ', $st);
    $pdo->exec($st);
}
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
echo '[migrate] schéma à jour (' . implode(', ', $tables) . ")\n";
