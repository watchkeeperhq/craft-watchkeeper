<?php

declare(strict_types=1);

use craft\helpers\FileHelper;
use craft\services\ProjectConfig;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\PushGateStore;
use watchkeeperhq\watchkeeper\adapters\CacheSendCooldown;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\adapters\SettingsPage;
use watchkeeperhq\watchkeeper\console\controllers\KeygenController;
use watchkeeperhq\watchkeeper\console\controllers\PreviewController;
use watchkeeperhq\watchkeeper\console\controllers\PushController;
use watchkeeperhq\watchkeeper\console\controllers\StatusController;
use watchkeeperhq\watchkeeper\jobs\PushJob;
use watchkeeperhq\watchkeeper\models\Settings;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\tests\Support\CapturesOutput;
use watchkeeperhq\watchkeeper\tests\Support\LoopbackTransport;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;
use watchkeeperhq\watchkeeper\tests\Support\OnboardingRequests;
use watchkeeperhq\watchkeeper\tests\Support\RecordingFileCache;
use watchkeeperhq\watchkeeper\tests\Support\RecordingFileWrapper;
use watchkeeperhq\watchkeeper\tests\Support\RecordingQueryTarget;
use watchkeeperhq\watchkeeper\tests\Support\RefusingUrlWrapper;
use yii\caching\TagDependency;
use yii\web\Response;

/*
 * Runs one agent path in a fresh Craft process with HTTP, SQL, cache and filesystem recorders installed, and prints
 * what each recorded as the last line of JSON. Arguments: path, https origin, http origin, cached update data.
 */

[$path, $httpsOrigin, $httpOrigin, $updateData] = array_map(fn (mixed $argument): string => is_string($argument) ? $argument : '', array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1, 4)) + ['', '', '', ''];

if ($path === 'web-trigger') {
    $_SERVER = [
        ...$_SERVER,
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/actions/app/health-check',
        'SCRIPT_NAME' => '/index.php',
        'SCRIPT_FILENAME' => __DIR__ . '/../_craft/web/index.php',
        'PHP_SELF' => '/index.php',
        'HTTP_HOST' => 'watchkeeper.test',
        'SERVER_NAME' => 'watchkeeper.test',
        'SERVER_PORT' => '443',
        'HTTPS' => 'on',
    ];
    putenv('WATCHKEEPER_TEST_WEB_APPLICATION=1');
}

if ($path === 'keygen') {
    unset($_SERVER['WATCHKEEPER_PRIVATE_KEY']);
    putenv('WATCHKEEPER_PRIVATE_KEY');
}

require __DIR__ . '/../bootstrap.php';

$app = Craft::$app;

if (! $app instanceof craft\console\Application && ! $app instanceof craft\web\Application) {
    exit(2);
}

$plugin = $app->getPlugins()->getPlugin('watchkeeper');
$settings = $plugin instanceof Plugin ? $plugin->getSettings() : null;

if (! $plugin instanceof Plugin || ! $settings instanceof Settings) {
    exit(2);
}

$cacheDirectory = sys_get_temp_dir() . '/watchkeeper-read-only-' . bin2hex(random_bytes(8));
$cache = new RecordingFileCache(['cachePath' => $cacheDirectory]);
$api = new OfflineApi();
$app->set('api', $api);
$app->set('cache', $cache);
$cache->set($app->getUpdates()->cacheKey, json_decode($updateData, true, 512, JSON_THROW_ON_ERROR), 86400);
$settings->setAttributes(['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL'], false);

match ($path) {
    'forced-push', 'cp-test-connection', 'cp-send-report' => $cache->set(PushStateReader::LAST_ATTEMPT_KEY, time() - 60),
    'queued-job' => $cache->set(PushGateStore::QUEUED_KEY, true, 3600),
    default => null,
};

$schema = $app->getDb()->getSchema();
$agentKeys = [
    PushGateStore::FAILURES_KEY,
    PushGateStore::LOCK_KEY,
    PushGateStore::QUEUED_KEY,
    PushStateReader::LAST_ATTEMPT_KEY,
    PushStateReader::LAST_SUCCESS_KEY,
    PushStateReader::ATTEMPTS_KEY,
    PushStateReader::LAST_REPORT_KEY,
    CacheSendCooldown::KEY,
];
$keyNames = [
    ...array_combine(array_map($cache->buildKey(...), $agentKeys), $agentKeys),
    $cache->buildKey(ProjectConfig::CACHE_KEY) => 'project config cache',
    $cache->buildKey($app->getUpdates()->cacheKey) => 'update check cache',
    $cache->buildKey(ProjectConfig::STORED_CACHE_KEY) => 'stored project config cache',
    $cache->buildKey((fn (string $name): mixed => $this->getCacheKey($name))->call($schema, $schema->getRawTableName('{{%queue}}'))) => 'queue table schema',
    $cache->buildKey([TagDependency::class, (fn (): string => $this->getCacheTag())->call($schema)]) => 'schema cache tag',
];

$queries = new RecordingQueryTarget();
$app->getLog()->targets['watchkeeper-read-only'] = $queries;
Yii::getLogger()->flushInterval = 1;
$app->getDb()->enableProfiling = true;
$app->getDb2()->enableProfiling = true;

$transport = new LoopbackTransport($httpsOrigin, $httpOrigin);

// The test's own sign-in lookup is not the agent's work, so it happens before recording starts.
$admin = str_starts_with($path, 'cp-') ? OnboardingRequests::admin() : null;

$startRecording = function() use ($cache, $queries): void {
    $cache->writes = [];
    $queries->recording = true;
    RecordingFileWrapper::install();
    RefusingUrlWrapper::install();
};

$push = new class ('push', $plugin) extends PushController {
    use CapturesOutput;

    public ?HttpTransport $loopback = null;

    protected function transport(): HttpTransport
    {
        return $this->loopback ?? parent::transport();
    }
};
$push->loopback = $transport;
$job = new class () extends PushJob {
    public ?HttpTransport $loopback = null;

    protected function transport(): HttpTransport
    {
        return $this->loopback ?? parent::transport();
    }
};
$job->loopback = $transport;
$preview = new class ('preview', $plugin) extends PreviewController {
    use CapturesOutput;
};
$status = new class ('status', $plugin) extends StatusController {
    use CapturesOutput;
};
$keygen = new class ('keygen', $plugin) extends KeygenController {
    use CapturesOutput;
};
$output = '';
$exitCode = 0;

if ($path === 'web-trigger') {
    $response = $app->getResponse();

    if (! $response instanceof Response) {
        exit(2);
    }

    // Craft's own handling of the page is not the agent's; the trigger runs after the response is sent.
    $response->on(Response::EVENT_AFTER_PREPARE, $startRecording);
    ob_start();
    $exitCode = $app->run();
    $output = (string) ob_get_clean();
} else {
    $startRecording();
    $exitCode = match ($path) {
        'cron-push' => $push->actionIndex(),
        'forced-push' => (function() use ($push): int {
            $push->force = true;

            return $push->actionIndex();
        })(),
        'queued-job' => (function() use ($job, $app): int {
            $job->execute($app->getQueue());

            return 0;
        })(),
        'preview' => $preview->actionIndex(),
        'status' => $status->actionIndex(),
        'keygen' => $keygen->actionIndex(),
        'cp-generate-key' => (function() use ($plugin, $admin, &$output): int {
            $response = OnboardingRequests::run($plugin, 'generate-key', ['user' => $admin]);
            $output = $response instanceof yii\web\Response && is_array($response->data) ? implode(',', array_keys($response->data)) : 'failed';

            return $response instanceof yii\web\Response ? 0 : 1;
        })(),
        'cp-test-connection' => (function() use ($plugin, $transport, $admin, &$output): int {
            $response = OnboardingRequests::run($plugin, 'test-connection', ['transport' => $transport, 'user' => $admin]);
            $output = $response instanceof yii\web\Response ? (string) json_encode($response->data) : 'failed';

            return $response instanceof yii\web\Response ? 0 : 1;
        })(),
        'cp-send-report' => (function() use ($plugin, $transport, $admin, &$output): int {
            $response = OnboardingRequests::run($plugin, 'send-report', ['transport' => $transport, 'user' => $admin]);
            $output = $response instanceof yii\web\Response ? (string) json_encode($response->data) : 'failed';

            return $response instanceof yii\web\Response ? 0 : 1;
        })(),
        'cp-settings-page' => (function() use ($plugin, &$output): int {
            $output = (string) strlen(SettingsPage::html($plugin, false)) . ' bytes';

            return 0;
        })(),
        'cp-save-settings' => (function() use ($app, $plugin, &$output): int {
            $saved = $app->getPlugins()->savePluginSettings($plugin, ['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL', 'timeout' => '20']);
            $output = $saved ? 'saved' : 'refused';

            return $saved ? 0 : 1;
        })(),
        default => 2,
    };
    $output .= $push->output . $preview->output . $status->output . $keygen->output;
}

Yii::getLogger()->flush();
RecordingFileWrapper::uninstall();
RefusingUrlWrapper::uninstall();
$queries->recording = false;

$cacheRoot = (string) realpath($cacheDirectory);
$files = array_map(
    fn (string $write): string => str_replace([$cacheRoot, $cacheDirectory], 'cache', $write),
    RecordingFileWrapper::$writes,
);
FileHelper::removeDirectory($cacheDirectory);
// Craft compiles the page's templates and publishes its script for every control panel page; neither is the plugin's write.
$craftPageRoots = array_filter([
    (string) realpath((string) Craft::getAlias($app->getConfig()->getGeneral()->resourceBasePath)),
    (string) realpath($app->getPath()->getCompiledTemplatesPath()),
]);
$craftPageWrites = array_values(array_filter($files, function(string $write) use ($craftPageRoots): bool {
    $paths = explode(' -> ', (string) preg_replace('/^\w+ /', '', $write));

    foreach ($paths as $path) {
        if (str_contains($path, '/../')) {
            return false;
        }

        $underRoot = false;

        foreach ($craftPageRoots as $root) {
            $underRoot = $underRoot || str_starts_with($path, $root . DIRECTORY_SEPARATOR);
        }

        if (! $underRoot) {
            return false;
        }
    }

    return true;
}));
$files = array_values(array_diff($files, $craftPageWrites));

echo PHP_EOL, json_encode([
    'exitCode' => $exitCode,
    'craftPageWrites' => $craftPageWrites,
    'output' => $path === 'keygen' ? (string) count(explode(PHP_EOL, trim($output))) . ' lines' : $output,
    'posted' => $transport->urls,
    'refusedUrls' => RefusingUrlWrapper::$requests,
    'craftApiCalls' => $api->calls,
    'sql' => $queries->statements,
    'cacheWrites' => array_map(
        fn (string $write): string => preg_replace_callback('/^(\w+) (.+)$/', fn (array $match): string => $match[1] . ' ' . ($keyNames[$match[2]] ?? "unknown {$match[2]}"), $write) ?? $write,
        $cache->writes,
    ),
    'fileWrites' => $files,
], JSON_THROW_ON_ERROR), PHP_EOL;
