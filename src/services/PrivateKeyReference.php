<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use InvalidArgumentException;
use SensitiveParameter;
use watchkeeperhq\protocol\Keys\KeyPair;

class PrivateKeyReference
{
    public const PATTERN = '/^\$[A-Za-z_][A-Za-z0-9_]*$/D';

    public const DEFAULT = '$' . Keygen::ENV_VARIABLE;

    // A key whose characters happen to fit the name pattern, typed after a `$`, is still a literal key.
    public static function isReference(#[SensitiveParameter] bool|float|int|string|null $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1 && ! self::isKey(substr($value, 1));
    }

    public static function variableName(#[SensitiveParameter] bool|float|int|string|null $value): ?string
    {
        return self::isReference($value) ? substr((string) $value, 1) : null;
    }

    private static function isKey(#[SensitiveParameter] string $name): bool
    {
        try {
            KeyPair::fromSecretKey($name);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }
}
