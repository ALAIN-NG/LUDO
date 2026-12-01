<?php
declare(strict_types=1);

namespace Ludo;

use PDO;

/** Connexion PDO unique, requêtes préparées uniquement. */
final class Db
{
    private static ?PDO $pdo = null;

    public static function connect(array $cfg): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $cfg['host'],
                (int) $cfg['port'],
                $cfg['name'],
                $cfg['charset']
            );
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ];
            // Base distante : connexion chiffrée (TLS) avec vérification du certificat.
            if (!empty($cfg['ssl'])) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $cfg['ssl_ca'];
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
            self::$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], $options);
        }
        return self::$pdo;
    }
}
