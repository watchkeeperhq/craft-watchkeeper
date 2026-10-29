<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use watchkeeperhq\protocol\Schema\Environment;
use watchkeeperhq\protocol\Schema\Limits;
use watchkeeperhq\protocol\Schema\Patterns;

class ProtocolValues
{
    private const ENVIRONMENTS = [
        'production' => Environment::Production,
        'prod' => Environment::Production,
        'live' => Environment::Production,
        'staging' => Environment::Staging,
        'stage' => Environment::Staging,
        'dev' => Environment::Dev,
        'development' => Environment::Dev,
        'local' => Environment::Dev,
    ];

    public static function matching(?string $value, string $pattern): ?string
    {
        if ($value === null || ! Patterns::matches($value, $pattern)) {
            return null;
        }

        return $value;
    }

    public static function count(?int $value): ?int
    {
        if ($value === null || $value < 0 || $value > Limits::MAX_COUNT) {
            return null;
        }

        return $value;
    }

    public static function environment(?string $name): ?Environment
    {
        if ($name === null || $name === '') {
            return null;
        }

        return self::ENVIRONMENTS[strtolower($name)] ?? Environment::Other;
    }
}
