<?php

declare(strict_types=1);

use craft\models\UpdateRelease;
use craft\services\ProjectConfig;
use craft\services\Updates;
use watchkeeperhq\protocol\Schema\ReportValidator;
use watchkeeperhq\watchkeeper\adapters\AgentLog;
use watchkeeperhq\watchkeeper\adapters\CraftAdapter;
use watchkeeperhq\watchkeeper\adapters\CraftAgentLog;
use watchkeeperhq\watchkeeper\adapters\CraftApplication;
use watchkeeperhq\watchkeeper\adapters\RuntimeCraftAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimeHealthAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimePhpAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimePluginsAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimeUpdatesAdapter;
use watchkeeperhq\watchkeeper\services\ReportBuilder;
use watchkeeperhq\watchkeeper\services\SystemClock;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\FakeCraftAdapter;
use watchkeeperhq\watchkeeper\tests\Support\Fixtures;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;
use watchkeeperhq\watchkeeper\tests\Support\PluginsWithExtra;
use watchkeeperhq\watchkeeper\tests\Support\ReadCountingCache;
use watchkeeperhq\watchkeeper\tests\Support\RecordingLog;
use watchkeeperhq\watchkeeper\tests\Support\StallingServer;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use yii\base\Event;
use yii\caching\ArrayCache;

const PLUGIN_LICENCE_KEY = 'ABCD1234EFGH5678IJKL9012';

const RELEASE_NOTES = 'Fixes a vulnerability described in these private release notes';

const UPDATE_DATA = [
    'cms' => [
        'status' => 'eligible',
        'packageName' => 'craftcms/cms',
        'releases' => [
            ['version' => '5.11.7', 'critical' => false, 'notes' => RELEASE_NOTES],
            ['version' => '5.11.6', 'critical' => true, 'notes' => RELEASE_NOTES],
        ],
    ],
    'plugins' => [
        'watchkeeper' => [
            'status' => 'breakpoint',
            'packageName' => 'watchkeeperhq/craft-watchkeeper',
            'abandoned' => true,
            'replacementName' => 'watchkeeperhq/craft-watchkeeper-next',
            'releases' => [['version' => '2.0.0', 'notes' => RELEASE_NOTES]],
        ],
        'unnamed' => [
            'status' => 'expired',
            'releases' => [['version' => '1.0.1']],
        ],
        'current' => [
            'status' => 'eligible',
            'packageName' => 'vendor/current',
            'releases' => [],
        ],
    ],
];

/**
 * @return array<string, mixed>
 */
function buildCraftReport(?CraftAdapter $craft = null, ?AgentLog $log = null, int $updateCheckTimeout = 10): array
{
    return (new ReportBuilder(
        $craft ?? new RuntimeCraftAdapter(),
        new RuntimePhpAdapter(),
        new RuntimeUpdatesAdapter(),
        new RuntimePluginsAdapter(),
        new RuntimeHealthAdapter(),
        new SystemClock(),
        $log ?? new RecordingLog(),
    ))->build(3600, '1.0.0', $updateCheckTimeout);
}

function seedUpdateCache(): void
{
    craftCache()->set(craftApp()->getUpdates()->cacheKey, UPDATE_DATA, 86400);
}

/**
 * @return array<mixed>
 */
function installedPluginInfo(): array
{
    $info = craftApp()->getPlugins()->getAllPluginInfo()['watchkeeper'] ?? null;

    return is_array($info) ? $info : throw new RuntimeException('The plugin is not listed.');
}

function offlineApi(): OfflineApi
{
    $api = craftApp()->getApi();

    return $api instanceof OfflineApi ? $api : throw new RuntimeException('The API is not offline.');
}

/**
 * @return array<string, mixed>
 */
function queueRow(bool $fail, string $channel): array
{
    return [
        'job' => 'x',
        'description' => 'test',
        'timePushed' => 1,
        'ttr' => 300,
        'delay' => 0,
        'priority' => 1024,
        'attempt' => $fail ? 1 : null,
        'fail' => $fail,
        'channel' => $channel,
    ];
}

/**
 * @return array<string, mixed>
 */
function deprecationRow(int $index): array
{
    $now = Db::prepareDateForDb(new DateTime());

    return [
        'key' => "watchkeeper-test-{$index}",
        'fingerprint' => "watchkeeper-test-{$index}",
        'lastOccurrence' => $now,
        'file' => 'test.php',
        'line' => $index,
        'message' => 'test',
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ];
}

/**
 * @return array{files: array<string, string>, rows: string}
 */
function projectConfigState(): array
{
    $directory = dirname(craftApp()->getPath()->getProjectConfigFilePath());
    $files = [];

    if (is_dir($directory)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[substr((string) $file->getPathname(), strlen($directory))] = (string) sha1_file((string) $file->getPathname());
            }
        }
    }

    ksort($files);

    return [
        'files' => $files,
        'rows' => sha1(serialize((new craft\db\Query())->from('{{%projectconfig}}')->orderBy(['path' => SORT_ASC])->all())),
    ];
}

beforeEach(function() {
    CraftComponents::save(['api', 'cache', 'updates', 'queue', 'plugins']);

    craftApp()->set('api', new OfflineApi());
    craftApp()->set('cache', new ArrayCache());
    craftApp()->set('updates', new Updates());
});

afterEach(function() {
    CraftComponents::restore();
    Event::off(UpdateRelease::class, UpdateRelease::EVENT_IS_CRITICAL);
});

it('builds a report from real Craft that validates with nothing dropped (CAP-3)', function() {
    $report = buildCraftReport();
    $result = (new ReportValidator())->validate(json_encode($report, JSON_THROW_ON_ERROR), time());

    expect($result->droppedKeys)->toBe(0)
        ->and($result->report->toArray())->toBe($report)
        ->and(array_keys($report))->toBe(array_keys(Fixtures::report('healthy')))
    ;
});

it('reads the Craft version and edition from the running site', function() {
    expect(buildCraftReport()['craft'])->toMatchArray([
        'version' => craftApp()->getVersion(),
        'edition' => craftApp()->edition->handle(),
        'maintenanceMode' => false,
    ]);
});

it('reads the environment Craft booted with and maps a changed one', function() {
    $env = craftApp()->env;

    expect(App::env('CRAFT_ENVIRONMENT'))->toBe('test')
        ->and($env)->toBe('test')
        ->and((new RuntimeCraftAdapter())->environment())->toBe('test')
    ;

    try {
        craftApp()->env = 'Live';
        expect(Fixtures::get(buildCraftReport(), 'craft.environment'))->toBe('production');

        craftApp()->env = null;
        expect(Fixtures::get(buildCraftReport(), 'craft.environment'))->toBeNull();
    } finally {
        craftApp()->env = $env;
    }
});

it('reads maintenance mode through Craft', function() {
    craftApp()->enableMaintenanceMode();

    try {
        $report = buildCraftReport();
    } finally {
        craftApp()->disableMaintenanceMode();
    }

    expect(Fixtures::get($report, 'craft.maintenanceMode'))->toBeTrue()
        ->and(Fixtures::get(buildCraftReport(), 'craft.maintenanceMode'))->toBeFalse()
    ;
});

it('reads each config flag from its own general config setting', function(bool $devMode, bool $allowAdminChanges, bool $allowUpdates, bool $securityKeySet, bool $sendPoweredByHeader) {
    $general = craftApp()->getConfig()->getGeneral();
    $original = [$general->devMode, $general->allowAdminChanges, $general->allowUpdates, $general->securityKey, $general->sendPoweredByHeader];

    try {
        $general->devMode = $devMode;
        $general->allowAdminChanges = $allowAdminChanges;
        $general->allowUpdates = $allowUpdates;
        $general->securityKey = $securityKeySet ? 'a-test-security-key' : '';
        $general->sendPoweredByHeader = $sendPoweredByHeader;

        $config = buildCraftReport()['config'];
    } finally {
        [$general->devMode, $general->allowAdminChanges, $general->allowUpdates, $general->securityKey, $general->sendPoweredByHeader] = $original;
    }

    expect($config)->toBe([
        'devMode' => $devMode,
        'allowAdminChanges' => $allowAdminChanges,
        'allowUpdates' => $allowUpdates,
        'securityKeySet' => $securityKeySet,
        'sendPoweredByHeader' => $sendPoweredByHeader,
    ]);
})->with([
    // Every pair of flags differs in at least one row, so swapping any two fails.
    [true, false, true, false, true],
    [false, true, true, false, false],
    [false, false, false, true, true],
    [true, true, true, true, true],
    [false, false, false, false, false],
]);

it('reads the PHP version and the memory and time limits from the ini settings', function(string $memoryLimit, string $maxExecutionTime) {
    $original = [ini_get('memory_limit'), ini_get('max_execution_time')];

    try {
        ini_set('memory_limit', $memoryLimit);
        ini_set('max_execution_time', $maxExecutionTime);

        $php = buildCraftReport()['php'];
    } finally {
        ini_set('memory_limit', (string) $original[0]);
        ini_set('max_execution_time', (string) $original[1]);
    }

    expect($php)->toMatchArray([
        'version' => PHP_VERSION,
        'memoryLimit' => $memoryLimit,
        'maxExecutionTime' => (int) $maxExecutionTime,
    ]);
})->with([
    ['768M', '37'],
    ['-1', '0'],
    ['1073741824', '600'],
]);

it('reports opcache as enabled only when the extension is loaded and enabled', function() {
    $loaded = extension_loaded('Zend OPcache');
    $enabled = filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL);

    expect((new RuntimePhpAdapter())->opcacheEnabled())->toBe($loaded && $enabled);

    // Opcache can be switched off at runtime but not back on, so this runs last.
    try {
        ini_set('opcache.enable', '0');

        expect(Fixtures::get(buildCraftReport(), 'php.opcacheEnabled'))->toBeFalse();
    } finally {
        ini_restore('opcache.enable');
    }
})->skip(! extension_loaded('Zend OPcache'), 'Needs the opcache extension to test both outcomes.');

it('lists the installed plugin with its licence status from the plugin info', function() {
    $info = installedPluginInfo();

    expect(buildCraftReport()['plugins'])->toBe([[
        'handle' => 'watchkeeper',
        'packageName' => 'watchkeeperhq/craft-watchkeeper',
        'version' => $info['version'],
        'enabled' => true,
        'licenceStatus' => 'unknown',
    ]]);
});

it('reports a disabled plugin as installed but not enabled', function() {
    craftApp()->getPlugins()->disablePlugin('watchkeeper');

    try {
        $plugins = buildCraftReport()['plugins'];
    } finally {
        craftApp()->getPlugins()->enablePlugin('watchkeeper');
    }

    expect(Fixtures::get(['plugins' => $plugins], 'plugins.0'))->toMatchArray(['handle' => 'watchkeeper', 'enabled' => false])
        ->and(craftApp()->getPlugins()->isPluginEnabled('watchkeeper'))->toBeTrue()
    ;
});

it('leaves out plugins that are present but not installed', function() {
    craftApp()->set('plugins', new PluginsWithExtra(
        craftApp()->getPlugins(),
        ['uninstalled' => ['name' => 'Aardvark', 'packageName' => 'vendor/uninstalled', 'version' => '1.0.0']],
    ));

    expect(craftApp()->getPlugins()->getComposerPluginInfo('uninstalled'))->not->toBeNull()
        ->and(array_column((array) buildCraftReport()['plugins'], 'handle'))->toBe(['watchkeeper'])
    ;
});

it('counts queue jobs, failed jobs and deprecation warnings exactly', function() {
    $db = craftApp()->getDb();
    $transaction = $db->beginTransaction();

    try {
        $db->createCommand()->delete('{{%queue}}')->execute();
        $db->createCommand()->delete('{{%deprecationerrors}}')->execute();

        foreach ([false, false, false, true, true] as $fail) {
            $db->createCommand()->insert('{{%queue}}', queueRow($fail, 'queue'))->execute();
        }

        $db->createCommand()->insert('{{%queue}}', queueRow(true, 'another-channel'))->execute();

        foreach (range(1, 3) as $index) {
            $db->createCommand()->insert('{{%deprecationerrors}}', deprecationRow($index))->execute();
        }

        $health = buildCraftReport()['health'];
    } finally {
        $transaction->rollBack();
    }

    expect($health)->toMatchArray([
        'queueTotalJobs' => 5,
        'queueFailedJobs' => 2,
        'deprecationWarnings' => 3,
    ]);
});

it('reports pending project config changes as Craft does', function() {
    expect(Fixtures::get(buildCraftReport(), 'health.pendingProjectConfigChanges'))
        ->toBe(craftApp()->getProjectConfig()->areChangesPending())
    ;
});

it('reports a failed update check after Craft caches an empty result', function() {
    $updates = buildCraftReport()['updates'];

    expect($updates)->toBe([
        'checkSucceeded' => false,
        'total' => null,
        'criticalAvailable' => null,
        'migrationsPending' => false,
        'packages' => [],
    ])
        ->and(offlineApi()->calls)->toBe(1)
        ->and(craftCache()->get(craftApp()->getUpdates()->cacheKey))->toBe([])
    ;
});

it('maps cached update data onto the report packages (CAP-3)', function() {
    seedUpdateCache();

    $updates = buildCraftReport()['updates'];

    expect($updates)->toBe([
        'checkSucceeded' => true,
        'total' => 3,
        'criticalAvailable' => true,
        'migrationsPending' => false,
        'packages' => [
            [
                'type' => 'cms',
                'handle' => 'craft',
                'packageName' => 'craftcms/cms',
                'currentVersion' => craftApp()->getVersion(),
                'latestVersion' => '5.11.7',
                'releasesBehind' => 2,
                'critical' => true,
                'breaking' => false,
                'abandoned' => false,
                'replacement' => null,
                'status' => 'eligible',
            ],
            [
                'type' => 'plugin',
                'handle' => 'watchkeeper',
                'packageName' => 'watchkeeperhq/craft-watchkeeper',
                'currentVersion' => installedPluginInfo()['version'],
                'latestVersion' => '2.0.0',
                'releasesBehind' => 1,
                'critical' => false,
                'breaking' => true,
                'abandoned' => true,
                'replacement' => 'watchkeeperhq/craft-watchkeeper-next',
                'status' => 'breakpoint',
            ],
            [
                'type' => 'plugin',
                'handle' => 'unnamed',
                'packageName' => null,
                'currentVersion' => null,
                'latestVersion' => '1.0.1',
                'releasesBehind' => 1,
                'critical' => false,
                'breaking' => false,
                'abandoned' => false,
                'replacement' => null,
                'status' => 'expired',
            ],
        ],
    ])
        ->and(offlineApi()->calls)->toBe(0)
    ;
});

it('asks each release whether it is critical so plugins can overrule it', function() {
    seedUpdateCache();
    Event::on(UpdateRelease::class, UpdateRelease::EVENT_IS_CRITICAL, function(Event $event) {
        $event->handled = true;
    });

    $updates = buildCraftReport()['updates'];

    expect(Fixtures::get(['updates' => $updates], 'updates.packages.0.critical'))->toBeFalse()
        ->and(Fixtures::get(['updates' => $updates], 'updates.criticalAvailable'))->toBeFalse()
    ;
});

it('never sends release notes, keys, paths, account or site details', function() {
    seedUpdateCache();
    craftApp()->getPlugins()->setPluginLicenseKey('watchkeeper', PLUGIN_LICENCE_KEY);

    try {
        $json = json_encode(buildCraftReport(), JSON_THROW_ON_ERROR);
        $storedKey = craftApp()->getPlugins()->getStoredPluginInfo('watchkeeper')['licenseKey'] ?? null;
    } finally {
        craftApp()->getPlugins()->setPluginLicenseKey('watchkeeper', null);
    }

    $neverSent = [
        RELEASE_NOTES,
        '"notes"',
        craftApp()->getConfig()->getGeneral()->securityKey,
        str_repeat('0', 32),
        'licenseKey',
        PLUGIN_LICENCE_KEY,
        str_replace('/', '\\/', dirname(__DIR__, 2)),
        'watchkeeper-test-password',
        'test@example.com',
        '"admin"',
        'admin',
        'https:\\/\\/watchkeeper.test',
        'watchkeeper.test',
    ];

    expect($storedKey)->toBe(PLUGIN_LICENCE_KEY);

    foreach ($neverSent as $value) {
        expect(str_contains($json, $value))->toBeFalse();
    }
});

it('nulls a failing probe on real Craft and logs only the reason code', function() {
    seedUpdateCache();
    $craft = new FakeCraftAdapter();
    $craft->throwing = ['version', 'environment'];
    $logger = Craft::getLogger();
    $flushInterval = $logger->flushInterval;
    $errorLog = (string) tempnam(sys_get_temp_dir(), 'errorlog');
    $previousErrorLog = ini_set('error_log', $errorLog);
    $logger->flushInterval = PHP_INT_MAX;
    $before = count($logger->messages);

    try {
        $report = buildCraftReport($craft, new CraftAgentLog());
        $logged = array_map(
            fn (mixed $message): string => is_array($message) && is_string($message[0] ?? null) && is_string($message[2] ?? null) ? "{$message[2]} {$message[0]}" : '?',
            array_slice($logger->messages, $before),
        );
        $errorLogContents = (string) file_get_contents($errorLog);
    } finally {
        $logger->flushInterval = $flushInterval;
        ini_set('error_log', (string) $previousErrorLog);
        unlink($errorLog);
    }

    expect(Fixtures::get($report, 'craft.version'))->toBeNull()
        ->and(Fixtures::get($report, 'craft.environment'))->toBeNull()
        ->and(Fixtures::get($report, 'craft.edition'))->toBe('pro')
        ->and($logged)->toBe([
            'watchkeeper reason=probe_failed probe=craft.version',
            'watchkeeper reason=probe_failed probe=craft.environment',
        ])
        ->and($errorLogContents)->toBe('')
    ;
});

it('reports unknown queue totals when the queue cannot count jobs', function() {
    craftApp()->set('queue', new yii\queue\sync\Queue());

    expect(buildCraftReport()['health'])->toMatchArray(['queueTotalJobs' => null, 'queueFailedJobs' => null]);
});

it('reports no pending project config changes without writing when Craft had file write issues', function() {
    $before = projectConfigState();
    craftCache()->set(ProjectConfig::FILE_ISSUES_CACHE_KEY, true);

    expect(craftApp()->getProjectConfig()->getHadFileWriteIssues())->toBeTrue()
        ->and((new RuntimeHealthAdapter())->pendingProjectConfigChanges())->toBeFalse()
        ->and(projectConfigState())->toBe($before)
    ;
});

it('reports no pending project config changes without regenerating a missing config file', function() {
    $file = craftApp()->getPath()->getProjectConfigFilePath();
    $moved = "{$file}.watchkeeper-test";
    rename($file, $moved);

    try {
        $before = projectConfigState();

        expect(craftApp()->getProjectConfig()->getDoesExternalConfigExist())->toBeFalse()
            ->and((new RuntimeHealthAdapter())->pendingProjectConfigChanges())->toBeFalse()
            ->and(projectConfigState())->toBe($before)
            ->and(file_exists($file))->toBeFalse()
        ;
    } finally {
        rename($moved, $file);
    }
});

it('checks for updates when the cache entry is missing and reports a failed check', function() {
    craftCache()->delete(craftApp()->getUpdates()->cacheKey);

    $check = (new RuntimeUpdatesAdapter())->updateCheck(10);

    expect($check->succeeded)->toBeFalse()
        ->and($check->packages)->toBe([])
        ->and(offlineApi()->calls)->toBe(1)
    ;
});

it('reports an unknown update check when Craft has no cache', function() {
    craftApp()->set('cache', null);

    $log = new RecordingLog();

    expect(buildCraftReport(log: $log)['updates'])->toBe([
            'checkSucceeded' => null,
            'total' => null,
            'criticalAvailable' => null,
            'migrationsPending' => false,
            'packages' => [],
        ])
        ->and($log->warnings)->toContain(['probe_failed', ['probe' => 'updates.check']])
    ;
});

it('reports criticality as unknown when a site listener fails while Craft asks a release', function() {
    seedUpdateCache();
    Event::on(UpdateRelease::class, UpdateRelease::EVENT_IS_CRITICAL, function() {
        throw new RuntimeException('listener failed reading /var/www/secret');
    });
    $log = new RecordingLog();

    $updates = buildCraftReport(log: $log)['updates'];

    expect(Fixtures::get(['updates' => $updates], 'updates.packages.0.critical'))->toBeNull()
        ->and(Fixtures::get(['updates' => $updates], 'updates.packages.1.critical'))->toBeFalse()
        ->and(Fixtures::get(['updates' => $updates], 'updates.criticalAvailable'))->toBeNull()
        ->and($log->warnings)->toBe([['probe_failed', ['probe' => 'updates.critical']]])
    ;
});

it('fails clearly when Craft is not booted', function() {
    $app = Craft::$app;
    Craft::$app = null;

    try {
        CraftApplication::current();
    } finally {
        Craft::$app = $app;
    }
})->throws(RuntimeException::class, 'Craft is not booted.');

it('counts failed queue jobs without touching expired reservations', function() {
    $db = craftApp()->getDb();
    $row = fn (bool $fail): array => [
        'job' => 'x',
        'description' => 'test',
        'timePushed' => 1,
        'ttr' => 1,
        'delay' => 0,
        'priority' => 1024,
        'dateReserved' => '2020-01-01 00:00:00',
        'timeUpdated' => 1,
        'progress' => 50,
        'attempt' => 1,
        'fail' => $fail,
        'channel' => 'queue',
    ];

    $db->createCommand()->insert('{{%queue}}', $row(false))->execute();
    $reservedId = (int) $db->getLastInsertID();
    $db->createCommand()->insert('{{%queue}}', $row(true))->execute();

    try {
        expect((new RuntimeHealthAdapter())->queueFailedJobs())->toBe(1);

        $reserved = (new craft\db\Query())->from('{{%queue}}')->where(['id' => $reservedId])->one();

        expect($reserved)->toMatchArray(['progress' => 50, 'timeUpdated' => 1])
            ->and(is_array($reserved) ? $reserved['dateReserved'] : null)->not->toBeNull()
        ;
    } finally {
        $db->createCommand()->delete('{{%queue}}')->execute();
    }
});

it('reflects a changed update cache entry in a long-running process', function() {
    seedUpdateCache();
    $first = Fixtures::get(buildCraftReport(), 'updates.packages.0.latestVersion');
    $memoised = craftApp()->getUpdates()->getUpdates();
    craftCache()->set(craftApp()->getUpdates()->cacheKey, [
        'cms' => ['status' => 'eligible', 'packageName' => 'craftcms/cms', 'releases' => [['version' => '5.12.0', 'critical' => false]]],
        'plugins' => [],
    ], 86400);

    $updates = buildCraftReport()['updates'];

    expect($first)->toBe('5.11.7')
        ->and(craftApp()->getUpdates()->getUpdates())->toBe($memoised)
        ->and($memoised->cms->releases[0]->version ?? null)->toBe('5.11.7')
        ->and(Fixtures::get(['updates' => $updates], 'updates.packages.0.latestVersion'))->toBe('5.12.0')
        ->and(Fixtures::get(['updates' => $updates], 'updates.criticalAvailable'))->toBeFalse()
        ->and(Fixtures::get(['updates' => $updates], 'updates.total'))->toBe(1)
        ->and(offlineApi()->calls)->toBe(0)
    ;
});

it('bounds Craft\'s own update check by the agent timeout and reports it as failed', function() {
    $server = StallingServer::start();
    $baseApiUrl = craftApp()->baseApiUrl;
    craftApp()->baseApiUrl = "http://127.0.0.1:{$server->port}/v1/";
    craftApp()->set('api', new craft\services\Api());
    $client = craftApp()->getApi()->client;
    $database = databaseSnapshot();
    $projectConfig = projectConfigState();
    $started = microtime(true);

    try {
        $updates = buildCraftReport(updateCheckTimeout: 1)['updates'];
        $elapsed = microtime(true) - $started;
        $accepted = $server->accepted();
    } finally {
        craftApp()->baseApiUrl = $baseApiUrl;
        $server->stop();
    }

    expect($elapsed)->toBeLessThan(4.0)
        ->and($accepted)->toBeGreaterThanOrEqual(1)
        ->and($updates)->toBe([
            'checkSucceeded' => false,
            'total' => null,
            'criticalAvailable' => null,
            'migrationsPending' => false,
            'packages' => [],
        ])
        ->and(craftCache()->get(craftApp()->getUpdates()->cacheKey))->toBe([])
        ->and(craftApp()->getApi()->client)->toBe($client)
        ->and(databaseSnapshot())->toBe($database)
        ->and(projectConfigState())->toBe($projectConfig)
    ;
});

it('gives Craft\'s update check a client with the agent timeout and Craft\'s API base URL', function() {
    $api = new class () extends craft\services\Api {
        /** @var list<array<string, mixed>> */
        public array $configs = [];

        /**
         * @return array<mixed>
         */
        public function getUpdates(array $maxVersions = []): array
        {
            $this->configs[] = [
                'base_uri' => ($uri = $this->client->getConfig('base_uri')) instanceof Psr\Http\Message\UriInterface ? (string) $uri : null,
                'connect_timeout' => $this->client->getConfig('connect_timeout'),
                'timeout' => $this->client->getConfig('timeout'),
            ];

            return [];
        }
    };
    craftApp()->set('api', $api);
    $client = $api->client;

    buildCraftReport(updateCheckTimeout: 7);

    expect($api->configs)->toBe([[
        'base_uri' => craftApp()->baseApiUrl,
        'connect_timeout' => 7,
        'timeout' => 7,
    ]])
        ->and($client->getConfig('timeout'))->toBeNull()
        ->and($api->client)->toBe($client)
    ;
});

it('checks again in a long-running process once the cache entry has expired', function() {
    seedUpdateCache();
    craftApp()->getUpdates()->getUpdates();
    craftCache()->delete(craftApp()->getUpdates()->cacheKey);

    $updates = buildCraftReport()['updates'];

    expect(offlineApi()->calls)->toBe(1)
        ->and($updates)->toMatchArray(['checkSucceeded' => false, 'packages' => []])
        ->and(craftCache()->get(craftApp()->getUpdates()->cacheKey))->toBe([])
    ;
});

it('reads the update cache entry once per report however many packages it holds', function() {
    $cache = new ReadCountingCache();
    craftApp()->set('cache', $cache);
    seedUpdateCache();
    $cache->reads = [];

    $updates = buildCraftReport()['updates'];

    expect(count((array) Fixtures::get(['updates' => $updates], 'updates.packages')))->toBe(3)
        ->and($cache->readsOf(craftApp()->getUpdates()->cacheKey))->toBe(1)
    ;
});

it('ignores keys a newer Craft adds to the update cache entry, and malformed entries', function() {
    $data = UPDATE_DATA;
    $data['newTopLevel'] = ['anything'];
    $data['cms']['newUpdateKey'] = 'x';
    $data['cms']['releases'][0]['newReleaseKey'] = 'y';
    $data['plugins']['watchkeeper']['newUpdateKey'] = 1;
    $data['plugins']['malformed'] = 'not an update';
    craftCache()->set(craftApp()->getUpdates()->cacheKey, $data, 86400);
    $log = new RecordingLog();

    $updates = buildCraftReport(log: $log)['updates'];
    seedUpdateCache();

    expect(fn () => new craft\models\Updates($data))->toThrow(yii\base\UnknownPropertyException::class)
        ->and($updates)->toBe(buildCraftReport()['updates'])
        ->and(Fixtures::get(['updates' => $updates], 'updates.total'))->toBe(3)
        ->and($log->warnings)->toBe([])
    ;
});

it('keeps a site\'s own API client middleware during the bounded update check', function() {
    $seen = [];
    $stack = GuzzleHttp\HandlerStack::create(new GuzzleHttp\Handler\MockHandler([
        new GuzzleHttp\Psr7\Response(200, [], (string) json_encode(UPDATE_DATA)),
    ]));
    $stack->push(GuzzleHttp\Middleware::mapRequest(function(Psr\Http\Message\RequestInterface $request) use (&$seen) {
        $seen[] = (string) $request->getUri();

        return $request->withHeader('X-Site-Middleware', 'yes');
    }));
    $client = new GuzzleHttp\Client(['base_uri' => 'https://api.example.test/v1/', 'handler' => $stack]);
    $api = new class (['client' => $client]) extends craft\services\Api {
        /** @var list<array{mixed, mixed}> */
        public array $bounds = [];

        /**
         * @param array<mixed> $options
         */
        public function request(string $method, string $uri, array $options = []): Psr\Http\Message\ResponseInterface
        {
            $this->bounds[] = [$this->client->getConfig('connect_timeout'), $this->client->getConfig('timeout')];

            return parent::request($method, $uri, $options);
        }
    };
    craftApp()->set('api', $api);

    $updates = buildCraftReport(updateCheckTimeout: 6)['updates'];

    expect($seen)->toBe(['https://api.example.test/v1/updates'])
        ->and($api->bounds)->toBe([[6, 6]])
        ->and($api->client)->toBe($client)
        ->and($updates)->toMatchArray(['checkSucceeded' => true, 'total' => 3])
    ;
});
