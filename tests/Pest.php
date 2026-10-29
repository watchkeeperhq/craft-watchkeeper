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

/**
 * @return array{valid: list<array{name: string, baseUrl: string, host: string, path: string, url: string}>, invalid: list<array{name: string, baseUrl: string}>}
 */
function endpointVectors(): array
{
    /** @var array{valid: list<array{name: string, baseUrl: string, host: string, path: string, url: string}>, invalid: list<array{name: string, baseUrl: string}>} */
    return json_decode((string) file_get_contents(__DIR__ . '/../vendor/watchkeeperhq/watchkeeper-protocol/vectors/endpoint.json'), true, 512, JSON_THROW_ON_ERROR);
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

function trackingCache(): watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache
{
    $cache = craftApp()->getCache();

    return $cache instanceof watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache ? $cache : throw new RuntimeException('The cache is not tracking writes.');
}

function encodedReportAt(string $generatedAt, int $pushInterval): string
{
    return (new watchkeeperhq\watchkeeper\services\ReportEncoder(new watchkeeperhq\watchkeeper\services\ReportBuilder(
        new watchkeeperhq\watchkeeper\adapters\RuntimeCraftAdapter(),
        new watchkeeperhq\watchkeeper\adapters\RuntimePhpAdapter(),
        new watchkeeperhq\watchkeeper\adapters\RuntimeUpdatesAdapter(),
        new watchkeeperhq\watchkeeper\adapters\RuntimePluginsAdapter(),
        new watchkeeperhq\watchkeeper\adapters\RuntimeHealthAdapter(),
        new watchkeeperhq\watchkeeper\tests\Support\FixedClock(strtotime($generatedAt) ?: throw new RuntimeException('Bad generatedAt.')),
        new watchkeeperhq\watchkeeper\tests\Support\RecordingLog(),
    )))->encode($pushInterval, (new watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter())->version(), watchkeeperhq\watchkeeper\services\AgentSettings::DEFAULT_TIMEOUT);
}

function generatedAt(string $body): string
{
    $report = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

    return is_array($report) && is_string($report['generatedAt'] ?? null) ? $report['generatedAt'] : throw new RuntimeException('No generatedAt.');
}

/**
 * @return array<string, string>
 */
function databaseSnapshot(): array
{
    $db = craftApp()->getDb();
    $hashes = [];

    foreach ($db->getSchema()->getTableNames() as $table) {
        $rows = array_map(serialize(...), (new craft\db\Query())->from($table)->all($db));
        sort($rows);
        $hashes[$table] = sha1(implode("\n", $rows));
    }

    return $hashes;
}

/**
 * @return array<string, string>
 */
function siteFilesSnapshot(): array
{
    $root = (string) realpath(__DIR__ . '/_craft');
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->isFile()) {
            $files[substr($file->getPathname(), strlen($root))] = (string) sha1_file($file->getPathname());
        }
    }

    ksort($files);

    return $files;
}
