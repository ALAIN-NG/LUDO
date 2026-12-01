<?php
declare(strict_types=1);

namespace Ludo;

/**
 * Prévient le serveur WebSocket (realtime/server.js) qu'une partie a changé,
 * pour qu'il relaie l'information aux navigateurs connectés. Envoi « au mieux » :
 * si le serveur WebSocket ne répond pas, les navigateurs se rattrapent par
 * interrogation périodique.
 */
final class Realtime
{
    public function __construct(private array $cfg)
    {
    }

    public function enabled(): bool
    {
        return !empty($this->cfg['enabled']) && ($this->cfg['secret'] ?? '') !== '';
    }

    public function notify(string $code, int $version): void
    {
        if (!$this->enabled()) {
            return;
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Ludo-Internal: {$this->cfg['secret']}",
            'content' => json_encode(['code' => $code, 'version' => $version]),
            'timeout' => 0.3,
            'ignore_errors' => true,
        ]]);
        try {
            @file_get_contents($this->cfg['notify_url'], false, $ctx);
        } catch (\Throwable) {
            // Sans gravité : les clients interrogent aussi le serveur régulièrement.
        }
    }
}
