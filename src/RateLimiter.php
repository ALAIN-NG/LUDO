<?php
declare(strict_types=1);

namespace Ludo;

use PDO;

/** Limitation de débit à fenêtre fixe, stockée en base (pas de dépendance externe). */
final class RateLimiter
{
    public function __construct(private PDO $pdo, private array $limits)
    {
    }

    public function hit(string $bucket, string $who): void
    {
        if (!isset($this->limits[$bucket])) {
            return;
        }
        [$max, $window] = $this->limits[$bucket];
        $now = time();
        $start = intdiv($now, $window) * $window;
        $key = $bucket . ':' . hash('sha256', $who);

        // MySQL évalue les affectations de gauche à droite : `hits` est
        // calculé avec l'ancienne valeur de `window_start`.
        $stmt = $this->pdo->prepare(
            'INSERT INTO rate_limits (k, window_start, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE
               hits = IF(window_start = VALUES(window_start), hits + 1, 1),
               window_start = VALUES(window_start)'
        );
        $stmt->execute([$key, $start]);

        $stmt = $this->pdo->prepare('SELECT hits FROM rate_limits WHERE k = ?');
        $stmt->execute([$key]);
        $hits = (int) $stmt->fetchColumn();
        if ($hits > $max) {
            throw new GameError('Trop de requêtes, patientez quelques secondes.', 429);
        }

        // Nettoyage occasionnel des anciennes fenêtres.
        if (random_int(1, 200) === 1) {
            $this->pdo->prepare('DELETE FROM rate_limits WHERE window_start < ?')->execute([$now - 3600]);
        }
    }
}
