<?php
declare(strict_types=1);

namespace Ludo;

/** Validation stricte de toutes les entrées venant du navigateur. */
final class Validate
{
    /** Avatars autorisés (identifiant => emoji). Doit rester aligné avec assets/js/data.js. */
    public const AVATARS = [
        'lion' => '🦁', 'tiger' => '🐯', 'fox' => '🦊', 'panda' => '🐼',
        'frog' => '🐸', 'owl' => '🦉', 'octopus' => '🐙', 'unicorn' => '🦄',
        'elephant' => '🐘', 'eagle' => '🦅', 'dragon' => '🐉', 'penguin' => '🐧',
        'koala' => '🐨', 'monkey' => '🐵', 'turtle' => '🐢', 'alien' => '👽',
        'robot' => '🤖', 'crown' => '👑', 'fire' => '🔥', 'star' => '⭐',
        'rocket' => '🚀', 'ball' => '⚽', 'guitar' => '🎸', 'cactus' => '🌵',
    ];

    public const EMOJIS = ['👍', '😂', '😮', '😡', '😭', '🔥', '👏', '🎲'];

    public const LEVELS = ['easy', 'medium', 'hard'];

    public static function name(mixed $v): string
    {
        if (!is_string($v)) {
            throw new GameError('Pseudo invalide.');
        }
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
        if ($v === '' || mb_strlen($v) > 16) {
            throw new GameError('Le pseudo doit faire entre 1 et 16 caractères.');
        }
        if (!preg_match("/^[\\p{L}\\p{N} _.'\\-]+$/u", $v)) {
            throw new GameError('Le pseudo ne peut contenir que des lettres, chiffres, espaces et _ . \' -');
        }
        return $v;
    }

    public static function password(mixed $v): string
    {
        if (!is_string($v)) {
            throw new GameError('Mot de passe invalide.');
        }
        // bcrypt ne prend en compte que les 72 premiers octets.
        if (strlen($v) < 8 || strlen($v) > 72) {
            throw new GameError('Le mot de passe doit faire entre 8 et 72 caractères.');
        }
        return $v;
    }

    public static function avatar(mixed $v): string
    {
        if (!is_string($v) || !isset(self::AVATARS[$v])) {
            throw new GameError('Avatar invalide.');
        }
        return $v;
    }

    public static function color(mixed $v): string
    {
        if (!is_string($v) || !in_array($v, Engine::COLORS, true)) {
            throw new GameError('Couleur invalide.');
        }
        return $v;
    }

    public static function level(mixed $v): string
    {
        if (!is_string($v) || !in_array($v, self::LEVELS, true)) {
            throw new GameError('Niveau de bot invalide.');
        }
        return $v;
    }

    public static function code(mixed $v): string
    {
        if (!is_string($v)) {
            throw new GameError('Code de partie invalide.');
        }
        $v = strtoupper(trim($v));
        if (!preg_match('/^[A-HJ-NP-Z2-9]{5}$/', $v)) {
            throw new GameError('Code de partie invalide (5 caractères).');
        }
        return $v;
    }

    public static function pawn(mixed $v): int
    {
        if (!is_int($v) || $v < 0 || $v > 3) {
            throw new GameError('Pion invalide.');
        }
        return $v;
    }

    public static function int(mixed $v, int $min, int $max, string $label): int
    {
        if (!is_int($v) || $v < $min || $v > $max) {
            throw new GameError("$label invalide.");
        }
        return $v;
    }

    public static function chat(mixed $v): string
    {
        if (!is_string($v)) {
            throw new GameError('Message invalide.');
        }
        // Retire les caractères de contrôle, garde le texte brut (affiché via textContent côté client).
        $v = trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $v) ?? '');
        if ($v === '' || mb_strlen($v) > 120) {
            throw new GameError('Le message doit faire entre 1 et 120 caractères.');
        }
        return $v;
    }

    public static function emoji(mixed $v): string
    {
        if (!is_string($v) || !in_array($v, self::EMOJIS, true)) {
            throw new GameError('Réaction invalide.');
        }
        return $v;
    }

    /** Réglages de partie : on ne garde que les clés connues, avec leur type. */
    public static function settings(mixed $v): array
    {
        $out = Engine::DEFAULT_SETTINGS;
        if (!is_array($v)) {
            return $out;
        }
        foreach (['bonusSix', 'bonusCapture', 'bonusFinish', 'tripleSix', 'safeCells'] as $k) {
            if (array_key_exists($k, $v)) {
                if (!is_bool($v[$k])) {
                    throw new GameError("Réglage $k invalide.");
                }
                $out[$k] = $v[$k];
            }
        }
        if (array_key_exists('turnTimeout', $v)) {
            $t = $v['turnTimeout'];
            if (!is_int($t) || !in_array($t, [0, 15, 30, 60], true)) {
                throw new GameError('Durée de tour invalide.');
            }
            $out['turnTimeout'] = $t;
        }
        return $out;
    }
}
