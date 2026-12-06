<?php

declare(strict_types=1);

/**
 * @return array{type: string, license: string, require: array<string, string>, extra: array{handle: string}}
 */
function manifest(): array
{
    /** @var array{type: string, license: string, require: array<string, string>, extra: array{handle: string}} */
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

/**
 * @template T
 *
 * @param Closure(): T $callback
 * @return T
 */
function inCraftEnvironment(?string $environment, Closure $callback): mixed
{
    $previous = craftApp()->env;
    craftApp()->env = $environment;

    try {
        return $callback();
    } finally {
        craftApp()->env = $previous;
    }
}

/**
 * Every message in the value as the English text it renders to.
 *
 * @param array<array-key, mixed> $value
 * @return array<array-key, mixed>
 */
function rendered(array $value): array
{
    return array_map(fn (mixed $item): mixed => match (true) {
        $item instanceof watchkeeperhq\watchkeeper\services\Message => (string) $item,
        is_array($item) => rendered($item),
        default => $item,
    }, $value);
}

// Craft holds its project config lock until the request ends, which a test never reaches, so a later Craft process could not save.
function releaseProjectConfigLock(): void
{
    (fn () => $this->_releaseLock())->call(craftApp()->getProjectConfig());
}

/**
 * A real private key whose characters happen to fit an environment variable name, as about one key in five does.
 */
function keyShapedLikeAVariableName(): string
{
    for ($seed = 0; $seed < 1000; $seed++) {
        $keyPair = watchkeeperhq\protocol\keys\KeyPair::fromSeed(substr(str_repeat('k', 32) . $seed, -32));

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $keyPair->secretKeyBase64Url()) === 1) {
            return $keyPair->secretKeyBase64Url();
        }
    }

    throw new RuntimeException('No key fits a variable name.');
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

// A fresh Craft process caches the stored project config in the site's own cache while booting, before any plugin code runs.
function bootProjectConfigCacheFile(): string
{
    $cache = watchkeeperhq\watchkeeper\tests\Support\CraftComponents::saved('cache');

    if (! $cache instanceof yii\caching\FileCache) {
        throw new RuntimeException('The site cache is not a file cache.');
    }

    $file = (fn (): string => $this->getCacheFile($this->buildKey(craft\services\ProjectConfig::STORED_CACHE_KEY)))->call($cache);

    return substr((string) realpath(dirname($file)) . '/' . basename($file), strlen((string) realpath(__DIR__ . '/_craft')));
}

/**
 * @param array<string, string> $before
 * @param array<string, string> $after
 * @return list<string>
 */
function changedFiles(array $before, array $after): array
{
    return array_values(array_unique([...array_keys(array_diff_assoc($after, $before)), ...array_keys(array_diff_key($before, $after))]));
}

/**
 * @param list<string> $command
 * @param array<string, string> $environment
 * @return array{int, string, string}
 */
function runProcess(array $command, array $environment = []): array
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [...getenv(), ...$environment]);

    if (! is_resource($process)) {
        throw new RuntimeException('The process did not start.');
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
}

/**
 * @return array<array-key, mixed>
 */
function lastJsonLine(string $stdout): array
{
    $lines = explode(PHP_EOL, trim($stdout));
    $decoded = json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);

    return is_array($decoded) ? $decoded : throw new RuntimeException('No JSON result.');
}

/**
 * Key paths in a report body that the protocol schema does not define (AD-5's payload allowlist).
 *
 * @return list<string>
 */
function keysOutsideSchema(string $body, int $signedTimestamp): array
{
    $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    $validated = (new watchkeeperhq\protocol\schema\ReportValidator())->validate($body, $signedTimestamp)->report->toArray();

    return array_values(array_diff(keyPaths(is_array($decoded) ? $decoded : []), keyPaths($validated)));
}

/**
 * @param array<array-key, mixed> $value
 * @return list<string>
 */
function keyPaths(array $value, string $prefix = ''): array
{
    $paths = [];

    foreach ($value as $key => $child) {
        $path = $prefix . $key;
        $paths[] = $path;

        if (is_array($child)) {
            $paths = [...$paths, ...keyPaths($child, "{$path}.")];
        }
    }

    return $paths;
}
