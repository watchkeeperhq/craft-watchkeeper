<?php

declare(strict_types=1);

use craft\services\ProjectConfig;
use craft\services\Updates;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\protocol\schema\ReportValidator;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\console\controllers\PreviewController;
use watchkeeperhq\watchkeeper\console\controllers\StatusController;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;
use watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache;

const COMMAND_DASHBOARD_URL = 'https://dashboard.example.com:8443/ingest/site-path?token=query-secret#fragment';

const COMMAND_USERINFO_URL = 'https://watch-user:watch-password@dashboard.example.com:8443/ingest/site-path?token=query-secret#fragment';

const COMMAND_UPDATE_DATA = [
    'cms' => [
        'status' => 'eligible',
        'packageName' => 'craftcms/cms',
        'releases' => [['version' => '5.99.1', 'critical' => true]],
    ],
    'plugins' => [],
];

class CapturingPreviewController extends PreviewController
{
    public string $output = '';

    public function stdout($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }

    public function stderr($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }
}

class CapturingStatusController extends StatusController
{
    public string $output = '';

    public function stdout($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }

    public function stderr($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }
}

/**
 * @return array{int, string}
 */
function runPreview(): array
{
    $controller = new CapturingPreviewController('preview', loadedPlugin());
    ob_start();

    try {
        $exitCode = $controller->actionIndex();
    } finally {
        $echoed = (string) ob_get_clean();
    }

    return [$exitCode, $echoed . $controller->output];
}

/**
 * @return array{int, string}
 */
function runStatus(): array
{
    $controller = new CapturingStatusController('status', loadedPlugin());
    ob_start();

    try {
        $exitCode = $controller->actionIndex();
    } finally {
        $echoed = (string) ob_get_clean();
    }

    return [$exitCode, $echoed . $controller->output];
}

/**
 * @template T
 *
 * @param Closure(): T $callback
 * @return T
 */
function configuredSite(Closure $callback): mixed
{
    return withEnvironment([
        'WATCHKEEPER_PRIVATE_KEY' => KeyPair::fromSeed(str_repeat("\x03", SODIUM_CRYPTO_SIGN_SEEDBYTES))->secretKeyBase64Url(),
        'WATCHKEEPER_DASHBOARD_URL' => COMMAND_DASHBOARD_URL,
    ], fn (): mixed => withPluginSettings(['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL'], $callback));
}

beforeEach(function() {
    CraftComponents::save(['api', 'cache', 'updates']);

    craftApp()->set('api', new OfflineApi());
    craftApp()->set('cache', new WriteTrackingCache());
    craftApp()->set('updates', new Updates());
    craftCache()->set(craftApp()->getUpdates()->cacheKey, COMMAND_UPDATE_DATA, 86400);
    trackingCache()->writes = [];
});

afterEach(function() {
    CraftComponents::restore();
});

it('registers the preview and status commands under the plugin handle', function(string $route, string $class) {
    $created = craftApp()->createController($route);

    expect(is_array($created) ? $created[0]::class : null)->toBe($class);
})->with([
    ['watchkeeper/preview', PreviewController::class],
    ['watchkeeper/status', StatusController::class],
]);

it('prints the exact body a push would send for the same clock and state (CAP-3)', function() {
    [$exitCode, $output] = runPreview();
    $body = substr($output, 0, -strlen(PHP_EOL));
    $result = (new ReportValidator())->validate($body, (int) strtotime(generatedAt($body)));

    expect($exitCode)->toBe(0)
        ->and($output)->toBe($body . PHP_EOL)
        ->and($body)->toBe(encodedReportAt(generatedAt($body), 3600))
        ->and($result->droppedKeys)->toBe(0)
        ->and($result->report->pushInterval)->toBe(3600)
        ->and($result->report->agentVersion)->toBe((new RuntimeAgentAdapter())->version())
        ->and($result->report->updates->total)->toBe(1)
        ->and($result->report->updates->criticalAvailable)->toBeTrue()
        ->and(craftApp()->getApi() instanceof OfflineApi ? craftApp()->getApi()->calls : null)->toBe(0)
    ;
});

it('previews the push interval resolved from the environment', function() {
    $output = withEnvironment(
        ['WATCHKEEPER_TEST_PUSH_INTERVAL' => '900'],
        fn (): string => withPluginSettings(['pushInterval' => '$WATCHKEEPER_TEST_PUSH_INTERVAL'], fn (): string => runPreview()[1]),
    );
    $body = trim($output);

    expect($body)->toBe(encodedReportAt(generatedAt($body), 900))
        ->and($body)->toContain('"pushInterval":900')
    ;
});

it('prints one line and exits non-zero when the report cannot be built', function() {
    [$exitCode, $output] = withPluginSettings(['pushInterval' => 30], fn (): array => runPreview());

    expect($exitCode)->toBe(1)
        ->and($output)->toBe('Cannot build the report: pushInterval is invalid.' . PHP_EOL)
    ;
});

it('shows the status of a configured site without secrets (CAP-3)', function() {
    craftCache()->set(PushStateReader::LAST_ATTEMPT_KEY, 1800000000);
    craftCache()->set(PushStateReader::LAST_SUCCESS_KEY, 1799996400);
    $keyPair = KeyPair::fromSeed(str_repeat("\x03", SODIUM_CRYPTO_SIGN_SEEDBYTES));

    [$exitCode, $output] = configuredSite(fn (): array => runStatus());

    expect($exitCode)->toBe(0)
        ->and($output)->toBe(implode(PHP_EOL, [
            'Transport: push',
            'Dashboard host: dashboard.example.com',
            "Key fingerprint: {$keyPair->keyId()->value}",
            'Push interval: 3600 seconds',
            'Web trigger: on',
            'Timeout: 10 seconds',
            'Warnings: logged',
            'Last attempt: 2027-01-15T08:00:00Z',
            'Last success: 2027-01-15T07:00:00Z',
        ]) . PHP_EOL)
    ;

    foreach ([$keyPair->secretKeyBase64Url(), COMMAND_DASHBOARD_URL, 'user', 'secret', '8443', '/ingest', 'site-path', 'token', 'query-secret', 'fragment'] as $secret) {
        expect(str_contains($output, $secret))->toBeFalse();
    }
});

it('says not configured and never on an unconfigured site', function() {
    [$exitCode, $output] = withEnvironment(['WATCHKEEPER_PRIVATE_KEY' => null], fn (): array => runStatus());

    expect($exitCode)->toBe(0)
        ->and(explode(PHP_EOL, trim($output)))->toBe([
            'Transport: push',
            'Dashboard host: not configured (dashboardUrl)',
            'Key fingerprint: not configured (privateKey)',
            'Push interval: 3600 seconds',
            'Web trigger: on',
            'Timeout: 10 seconds',
            'Warnings: logged',
            'Last attempt: never',
            'Last success: never',
        ])
    ;
});

it('says invalid for a malformed key and a non-https URL without echoing them', function() {
    [$exitCode, $output] = withEnvironment(
        ['WATCHKEEPER_PRIVATE_KEY' => 'malformed-private-key', 'WATCHKEEPER_DASHBOARD_URL' => 'http://insecure.example.com/ingest-path'],
        fn (): array => withPluginSettings(['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL'], fn (): array => runStatus()),
    );

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Dashboard host: invalid (dashboardUrl)')
        ->and($output)->toContain('Key fingerprint: invalid (privateKey)')
        ->and($output)->not->toContain('malformed-private-key')
        ->and($output)->not->toContain('insecure.example.com')
        ->and($output)->not->toContain('ingest-path')
    ;
});

it('says invalid for a dashboard URL with a user name and password without printing any part of it', function() {
    [$exitCode, $output] = withEnvironment(
        ['WATCHKEEPER_DASHBOARD_URL' => COMMAND_USERINFO_URL],
        fn (): array => withPluginSettings(['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL'], fn (): array => runStatus()),
    );

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Dashboard host: invalid (dashboardUrl)')
    ;

    foreach ([COMMAND_USERINFO_URL, 'watch-user', 'watch-password', 'example.com', '8443', '/ingest', 'site-path', 'token', 'query-secret', 'fragment'] as $part) {
        expect(str_contains($output, $part))->toBeFalse();
    }
});

it('never prints the private key, the URL path or query, or environment values in either command', function() {
    $outputs = configuredSite(fn (): string => runPreview()[1] . runStatus()[1]);

    $secrets = [
        (string) getenv('CRAFT_LICENSE_KEY'),
        craftApp()->getConfig()->getGeneral()->securityKey,
        KeyPair::fromSeed(str_repeat("\x03", SODIUM_CRYPTO_SIGN_SEEDBYTES))->secretKeyBase64Url(),
        COMMAND_DASHBOARD_URL,
        'user',
        'secret',
        'site-path',
        'query-secret',
        'fragment',
        dirname(__DIR__, 2),
    ];

    expect($outputs)->toContain('Transport: push')->toContain('"reportVersion":1');

    foreach ($secrets as $secret) {
        expect($secret)->not->toBe('')
            ->and(str_contains($outputs, $secret))->toBeFalse()
        ;
    }
});

it('writes nothing to the database or files and no cache entry of its own when previewing and checking status', function() {
    $database = databaseSnapshot();
    $files = siteFilesSnapshot();
    trackingCache()->writes = [];

    [$coldExit] = configuredSite(fn (): array => runPreview());
    $coldWrites = trackingCache()->writes;
    $coldDatabase = databaseSnapshot();
    $coldFiles = siteFilesSnapshot();
    trackingCache()->writes = [];

    [$warmExit] = configuredSite(fn (): array => runPreview());
    $warmWrites = trackingCache()->writes;
    trackingCache()->writes = [];

    encodedReportAt(gmdate('Y-m-d\TH:i:s\Z'), 3600);
    $builderWrites = trackingCache()->writes;
    trackingCache()->writes = [];

    [$statusExit] = configuredSite(fn (): array => runStatus());

    expect([$coldExit, $warmExit, $statusExit])->toBe([0, 0, 0])
        ->and(trackingCache()->writes)->toBe([])
        ->and($coldWrites)->toBe(['set ' . trackingCache()->buildKey(ProjectConfig::CACHE_KEY)])
        ->and($warmWrites)->toBe([])
        ->and($builderWrites)->toBe([])
        ->and($coldDatabase)->toBe($database)
        ->and($coldFiles)->toBe($files)
        ->and(databaseSnapshot())->toBe($database)
        ->and(siteFilesSnapshot())->toBe($files)
    ;
});

it('checks status on a cold cache without writing to it', function() {
    craftApp()->set('cache', new WriteTrackingCache());

    [$exitCode] = configuredSite(fn (): array => runStatus());

    expect($exitCode)->toBe(0)
        ->and(trackingCache()->writes)->toBe([])
    ;
});

it('detects writes with the same snapshots it uses to prove read-only', function() {
    $database = databaseSnapshot();
    $files = siteFilesSnapshot();
    $db = craftApp()->getDb();
    $transaction = $db->beginTransaction();
    $marker = __DIR__ . '/../_craft/storage/watchkeeper-snapshot-check';

    try {
        $db->createCommand()->insert('{{%queue}}', [
            'job' => 'x',
            'description' => 'test',
            'timePushed' => 1,
            'ttr' => 300,
            'priority' => 1024,
            'channel' => 'queue',
        ])->execute();
        file_put_contents($marker, 'x');
        trackingCache()->writes = [];
        craftCache()->set('watchkeeper.snapshotCheck', 1);
        $writes = trackingCache()->writes;

        expect($writes)->toBe(['set ' . trackingCache()->buildKey('watchkeeper.snapshotCheck')])
            ->and(databaseSnapshot())->not->toBe($database)
            ->and(siteFilesSnapshot())->not->toBe($files)
        ;
    } finally {
        $transaction->rollBack();
        unlink($marker);
    }
});
