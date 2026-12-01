<?php
declare(strict_types=1);

namespace Ludo;

/**
 * Erreur « attendue » dont le message peut être montré au joueur
 * (coup illégal, partie introuvable...). Toute autre exception est
 * masquée derrière un message générique.
 */
final class GameError extends \RuntimeException
{
    public function __construct(string $message, private int $httpStatus = 400)
    {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}
