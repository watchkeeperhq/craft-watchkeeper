<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use watchkeeperhq\protocol\Schema\Environment;

class ProtocolValues
{
    public const VERSION = '/^[0-9A-Za-z][0-9A-Za-z.+~_-]{0,63}$/D';

    public const HANDLE = '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D';

    public const PACKAGE_NAME = '/^[a-z0-9][a-z0-9._-]*\/[a-z0-9][a-z0-9._-]*$/D';

    public const REPLACEMENT = '/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/D';

    public const MEMORY_LIMIT = '/^(-1|[0-9]{1,18}[KkMmGg]?)$/D';

    public const MAX_STRING_LENGTH = 255;

    public const MAX_LIST_COUNT = 500;

    public const MAX_COUNT = 2147483647;

    public const MIN_PUSH_INTERVAL = 60;

    public const MAX_PUSH_INTERVAL = 86400;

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
        if ($value === null || strlen($value) > self::MAX_STRING_LENGTH || preg_match($pattern, $value) !== 1) {
            return null;
        }

        return $value;
    }

    public static function count(?int $value): ?int
    {
        if ($value === null || $value < 0 || $value > self::MAX_COUNT) {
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
