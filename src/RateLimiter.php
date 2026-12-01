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
        // Une ligne par fenêtre : pas de dépendance à l'ordre d'évaluation de
        // ON DUPLICATE KEY UPDATE (comportement identique sous MySQL, MariaDB et TiDB).
        $key = $bucket . ':' . substr(hash('sha256', $who), 0, 40) . ':' . $start;
        $this->pdo->prepare(
            'INSERT INTO rate_limits (k, window_start, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1'
        )->execute([$key, $start]);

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
