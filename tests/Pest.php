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

function loadedPlugin(): watchkeeperhq\watchkeeper\Plugin
{
    $plugin = craftApp()->getPlugins()->getPlugin('watchkeeper');

    return $plugin instanceof watchkeeperhq\watchkeeper\Plugin ? $plugin : throw new RuntimeException('The plugin is not loaded.');
}

function pluginSettings(watchkeeperhq\watchkeeper\Plugin $plugin): watchkeeperhq\watchkeeper\models\Settings
{
    $settings = $plugin->getSettings();

    return $settings instanceof watchkeeperhq\watchkeeper\models\Settings ? $settings : throw new RuntimeException('The plugin has no settings model.');
}

/**
 * @template T
 *
 * @param array<string, string|null> $variables
 * @param Closure(): T $callback
 * @return T
 */
function withEnvironment(array $variables, Closure $callback): mixed
{
    $previous = [];

    foreach ($variables as $name => $value) {
        $previous[$name] = [$_SERVER[$name] ?? null, getenv($name)];
        unset($_SERVER[$name]);
        putenv($name);

        if ($value !== null) {
            $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }
    }

    try {
        return $callback();
    } finally {
        foreach ($previous as $name => [$server, $process]) {
            unset($_SERVER[$name]);
            putenv($name);

            if (is_string($server)) {
                $_SERVER[$name] = $server;
            }

            if ($process !== false) {
                putenv("{$name}={$process}");
            }
        }
    }
}

/**
 * @template T
 *
 * @param array<string, bool|float|int|string|null> $values
 * @param Closure(): T $callback
 * @return T
 */
function withPluginSettings(array $values, Closure $callback): mixed
{
    $settings = pluginSettings(loadedPlugin());
    $original = $settings->getAttributes();
    $settings->setAttributes($values, false);

    try {
        return $callback();
    } finally {
        $settings->setAttributes($original, false);
    }
}
