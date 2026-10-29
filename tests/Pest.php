<?php

declare(strict_types=1);

/**
 * @return array{type: string, require: array<string, string>, extra: array{handle: string}}
 */
function manifest(): array
{
    /** @var array{type: string, require: array<string, string>, extra: array{handle: string}} */
    return json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
}

function craftApp(): craft\console\Application
{
    $app = Craft::$app;

    if (! $app instanceof craft\console\Application) {
        throw new RuntimeException('Craft is not booted as a console application.');
    }

    return $app;
}

function craftCache(): yii\caching\CacheInterface
{
    return craftApp()->getCache() ?? throw new RuntimeException('Craft has no cache component.');
}
