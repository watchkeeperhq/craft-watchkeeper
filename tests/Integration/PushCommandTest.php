<?php

declare(strict_types=1);

use craft\services\ProjectConfig;
use craft\services\Updates;
use watchkeeperhq\protocol\Envelope\Headers;
use watchkeeperhq\protocol\Keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\CraftAgentLog;
use watchkeeperhq\watchkeeper\adapters\GuzzleHttpTransport;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\console\controllers\PushController;
use watchkeeperhq\watchkeeper\console\controllers\StatusController;
use watchkeeperhq\watchkeeper\services\SystemClock;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\DashboardStub;
use watchkeeperhq\watchkeeper\tests\Support\LoopbackTransport;
use watchkeeperhq\watchkeeper\tests\Support\MemoryLogTarget;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;
use watchkeeperhq\watchkeeper\tests\Support\ReceivingDashboard;
use watchkeeperhq\watchkeeper\tests\Support\SelfSignedTlsServer;
use watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache;

const PUSH_DASHBOARD_HOST = 'dashboard.test';

const PUSH_UPDATE_DATA = [
    'cms' => [
        'status' => 'eligible',
        'packageName' => 'craftcms/cms',
        'releases' => [['version' => '5.99.1', 'critical' => true]],
    ],
    'plugins' => [],
];

class CapturingPushController extends PushController
{
    public string $output = '';

    public ?HttpTransport $transportUnderTest = null;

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

    protected function transport(): HttpTransport
    {
        return $this->transportUnderTest ?? parent::transport();
    }
}

class PushStatusController extends StatusController
{
    public string $output = '';

    public function stdout($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }
}

class PushCommandContext
{
    public static ?DashboardStub $stub = null;

    public static ?MemoryLogTarget $logTarget = null;

    /** @var array<yii\log\Target> */
    public static array $logTargets = [];
}

function pushStub(): DashboardStub
{
    return PushCommandContext::$stub ?? throw new RuntimeException('The dashboard stub is not running.');
}

function pushSiteKey(): KeyPair
{
    return KeyPair::fromSeed(str_repeat("\x05", SODIUM_CRYPTO_SIGN_SEEDBYTES));
}

function pushDashboardOrigin(): string
{
    return 'https://' . PUSH_DASHBOARD_HOST . ':' . pushStub()->port;
}

function pushDashboardUrl(): string
{
    return 'https://' . PUSH_DASHBOARD_HOST . ':' . pushStub()->port . '/base?token=query-secret#fragment';
}

function loopback(): LoopbackTransport
{
    return new LoopbackTransport(pushDashboardOrigin(), 'http://127.0.0.1:' . pushStub()->port);
}

/**
 * @param array<string, bool|float|int|string|null> $settings
 * @return array{int, string}
 */
function runPush(?HttpTransport $transport, string $dashboardUrl, array $settings = []): array
{
    $controller = new CapturingPushController('push', loadedPlugin());
    $controller->transportUnderTest = $transport;
    ob_start();

    try {
        $exitCode = withEnvironment(
            ['WATCHKEEPER_PRIVATE_KEY' => pushSiteKey()->secretKeyBase64Url(), 'WATCHKEEPER_DASHBOARD_URL' => $dashboardUrl],
            fn (): int => withPluginSettings(['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL', ...$settings], fn (): int => $controller->actionIndex()),
        );
    } finally {
        $echoed = (string) ob_get_clean();
    }

    return [$exitCode, $echoed . $controller->output];
}

/**
 * @return list<string>
 */
function pushLogLines(): array
{
    Craft::getLogger()->flush(true);
    $target = PushCommandContext::$logTarget ?? throw new RuntimeException('No log target.');

    return array_values(array_map(
        fn (array $line): string => "{$line['level']} {$line['category']} {$line['text']}",
        array_filter($target->lines, fn (array $line): bool => $line['category'] === CraftAgentLog::CATEGORY),
    ));
}

function allLogText(): string
{
    Craft::getLogger()->flush(true);
    $target = PushCommandContext::$logTarget ?? throw new RuntimeException('No log target.');

    return implode("\n", array_map(fn (array $line): string => "{$line['level']} {$line['category']} {$line['text']}", $target->lines));
}

/**
 * @param array<string, string> $headers
 */
function verifyAtDashboard(array $headers, string $body): string
{
    return (new ReceivingDashboard(pushSiteKey(), new SystemClock()))
        ->verify(PUSH_DASHBOARD_HOST . ':' . pushStub()->port, '/base/api/v1/reports', $headers, $body)
        ->requestId
    ;
}

/**
 * @return list<string>
 */
function expectedPushWrites(): array
{
    return [
        'set ' . trackingCache()->buildKey(ProjectConfig::CACHE_KEY),
        'set ' . trackingCache()->buildKey(PushStateReader::LAST_ATTEMPT_KEY),
        'set ' . trackingCache()->buildKey(PushStateReader::LAST_SUCCESS_KEY),
    ];
}

function cachedTimestamp(string $key): mixed
{
    return craftCache()->get($key);
}

// A fresh Craft process caches the stored project config in the site's own cache while booting, before any plugin code runs.
function bootProjectConfigCacheFile(): string
{
    $cache = CraftComponents::saved('cache');

    if (! $cache instanceof yii\caching\FileCache) {
        throw new RuntimeException('The site cache is not a file cache.');
    }

    $file = (fn (): string => $this->getCacheFile($this->buildKey(ProjectConfig::STORED_CACHE_KEY)))->call($cache);

    return substr((string) realpath(dirname($file)) . '/' . basename($file), strlen((string) realpath(__DIR__ . '/../_craft')));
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

beforeEach(function() {
    CraftComponents::save(['api', 'cache', 'updates']);

    craftApp()->set('api', new OfflineApi());
    craftApp()->set('cache', new WriteTrackingCache());
    craftApp()->set('updates', new Updates());
    craftCache()->set(craftApp()->getUpdates()->cacheKey, PUSH_UPDATE_DATA, 86400);
    trackingCache()->writes = [];

    Craft::getLogger()->flush(true);
    PushCommandContext::$logTargets = craftApp()->getLog()->targets;
    PushCommandContext::$logTarget = new MemoryLogTarget();
    craftApp()->getLog()->targets = ['memory' => PushCommandContext::$logTarget];

    PushCommandContext::$stub = DashboardStub::start();
});

afterEach(function() {
    PushCommandContext::$stub?->stop();
    PushCommandContext::$stub = null;
    Craft::getLogger()->flush(true);
    craftApp()->getLog()->targets = PushCommandContext::$logTargets;
    CraftComponents::restore();
});

it('registers the push command under the plugin handle', function() {
    $created = craftApp()->createController('watchkeeper/push');

    expect(is_array($created) ? $created[0]::class : null)->toBe(PushController::class);
});

it('sends one signed POST of the preview body and records only the attempt and success (CAP-2)', function() {
    $database = databaseSnapshot();
    $files = siteFilesSnapshot();
    $transport = loopback();
    $before = time();

    [$exitCode, $output] = runPush($transport, pushDashboardUrl());

    $after = time();
    $writes = trackingCache()->writes;
    $requests = pushStub()->requests();
    expect($requests)->toHaveCount(1);
    [$request] = $requests;
    expect($exitCode)->toBe(0)
        ->and($output)->toBe('Sent.' . PHP_EOL)
        ->and($transport->urls)->toBe([pushDashboardOrigin() . '/base/api/v1/reports'])
        ->and($request['method'])->toBe('POST')
        ->and($request['uri'])->toBe('/base/api/v1/reports')
        ->and($request['headers']['Content-Type'] ?? null)->toBe('application/json')
        ->and($request['body'])->toBe(encodedReportAt(generatedAt($request['body']), 3600))
        ->and(verifyAtDashboard($request['headers'], $request['body']))->toBe($request['headers'][Headers::REQUEST_ID] ?? null)
        ->and(cachedTimestamp(PushStateReader::LAST_ATTEMPT_KEY))->toBeInt()->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual($after)
        ->and(cachedTimestamp(PushStateReader::LAST_SUCCESS_KEY))->toBeInt()->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual($after)
        ->and($writes)->toBe(expectedPushWrites())
        ->and(databaseSnapshot())->toBe($database)
        ->and(siteFilesSnapshot())->toBe($files)
        ->and(pushLogLines())->toBe([])
    ;
});

it('shows the recorded push times in status', function() {
    runPush(loopback(), pushDashboardUrl());
    $attempt = cachedTimestamp(PushStateReader::LAST_ATTEMPT_KEY);
    $status = new PushStatusController('status', loadedPlugin());

    $status->actionIndex();

    expect($attempt)->toBeInt()
        ->and($status->output)->toContain('Last attempt: ' . gmdate('Y-m-d\TH:i:s\Z', is_int($attempt) ? $attempt : 0))
        ->and($status->output)->toContain('Last success: ' . gmdate('Y-m-d\TH:i:s\Z', is_int($attempt) ? $attempt : 0))
    ;
});

it('records the attempt, keeps the last success and ignores the body when the dashboard rejects the report', function() {
    craftCache()->set(PushStateReader::LAST_SUCCESS_KEY, 1799996400);
    pushStub()->respond(401, ['X-Instruction' => 'delete-everything'], 'rejected-response-body');
    $before = time();

    [$exitCode, $output] = runPush(loopback(), pushDashboardUrl());

    expect($exitCode)->toBe(1)
        ->and($output)->toBe('Not delivered: the dashboard answered 401.' . PHP_EOL)
        ->and(pushStub()->requests())->toHaveCount(1)
        ->and(cachedTimestamp(PushStateReader::LAST_ATTEMPT_KEY))->toBeInt()->toBeGreaterThanOrEqual($before)
        ->and(cachedTimestamp(PushStateReader::LAST_SUCCESS_KEY))->toBe(1799996400)
        ->and(pushLogLines())->toBe(['warning watchkeeper reason=rejected keyId=' . pushSiteKey()->keyId()->value . ' status=401'])
    ;
});

it('does not follow a redirect', function(int $status) {
    pushStub()->respond($status, ['Location' => 'http://127.0.0.1:' . pushStub()->port . '/elsewhere']);

    [$exitCode, $output] = runPush(loopback(), pushDashboardUrl());

    expect($exitCode)->toBe(1)
        ->and($output)->toBe("Not delivered: the dashboard answered {$status} and redirects are not followed." . PHP_EOL)
        ->and(array_column(pushStub()->requests(), 'uri'))->toBe(['/base/api/v1/reports'])
        ->and(cachedTimestamp(PushStateReader::LAST_SUCCESS_KEY))->toBeFalse()
        ->and(pushLogLines())->toBe(['warning watchkeeper reason=redirected keyId=' . pushSiteKey()->keyId()->value . " status={$status}"])
    ;
})->with(['moved permanently' => [301], 'found' => [302], 'temporary redirect' => [307]]);

it('gives up after the configured timeout and records the attempt', function() {
    pushStub()->respond(202, delaySeconds: 8);
    $started = microtime(true);

    [$exitCode, $output] = runPush(loopback(), pushDashboardUrl(), ['timeout' => 1]);

    expect(microtime(true) - $started)->toBeLessThan(4.0)
        ->and($exitCode)->toBe(1)
        ->and($output)->toBe('Not delivered: the dashboard could not be reached.' . PHP_EOL)
        ->and(pushStub()->requests())->toHaveCount(1)
        ->and(cachedTimestamp(PushStateReader::LAST_ATTEMPT_KEY))->toBeInt()
        ->and(cachedTimestamp(PushStateReader::LAST_SUCCESS_KEY))->toBeFalse()
        ->and(pushLogLines())->toBe(['warning watchkeeper reason=transport_failed keyId=' . pushSiteKey()->keyId()->value])
    ;
});

it('fails without exception text when TLS or DNS fails', function(string $dashboardUrl) {
    [$exitCode, $output] = runPush(null, $dashboardUrl, ['timeout' => 2]);

    expect($exitCode)->toBe(1)
        ->and($output)->toBe('Not delivered: the dashboard could not be reached.' . PHP_EOL)
        ->and(pushStub()->requests())->toBe([])
        ->and(cachedTimestamp(PushStateReader::LAST_ATTEMPT_KEY))->toBeInt()
        ->and(pushLogLines())->toBe(['warning watchkeeper reason=transport_failed keyId=' . pushSiteKey()->keyId()->value])
    ;
})->with([
    'TLS to a plain http server' => [fn (): string => 'https://127.0.0.1:' . pushStub()->port . '/base'],
    'unresolvable host' => [fn (): string => 'https://watchkeeper-push-test.invalid/base'],
]);

it('sends nothing to an http dashboard and logs one warning naming the setting', function() {
    [$exitCode, $output] = runPush(new GuzzleHttpTransport(), 'http://127.0.0.1:' . pushStub()->port . '/base');

    expect($exitCode)->toBe(1)
        ->and($output)->toBe('Not sent: dashboardUrl is invalid.' . PHP_EOL)
        ->and(pushStub()->requests())->toBe([])
        ->and(trackingCache()->writes)->toBe([])
        ->and(pushLogLines())->toBe(['warning watchkeeper reason=bad_settings dashboardUrl=invalid'])
    ;
});

it('sends nothing without a key and logs one warning naming the setting', function() {
    $controller = new CapturingPushController('push', loadedPlugin());
    $controller->transportUnderTest = loopback();

    $exitCode = withEnvironment(
        ['WATCHKEEPER_PRIVATE_KEY' => null, 'WATCHKEEPER_DASHBOARD_URL' => pushDashboardUrl()],
        fn (): int => withPluginSettings(['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL'], fn (): int => $controller->actionIndex()),
    );

    expect($exitCode)->toBe(1)
        ->and($controller->output)->toBe('Not sent: privateKey is not configured.' . PHP_EOL)
        ->and(pushStub()->requests())->toBe([])
        ->and(trackingCache()->writes)->toBe([])
        ->and(pushLogLines())->toBe(['warning watchkeeper reason=bad_settings privateKey=not_configured'])
    ;
});

it('uses a fresh request ID for each push', function() {
    runPush(loopback(), pushDashboardUrl());
    runPush(loopback(), pushDashboardUrl());
    [$first, $second] = pushStub()->requests();

    expect($first['headers'][Headers::REQUEST_ID] ?? null)->not->toBe($second['headers'][Headers::REQUEST_ID] ?? null)
        ->and(verifyAtDashboard($first['headers'], $first['body']))->toBe($first['headers'][Headers::REQUEST_ID] ?? null)
        ->and(verifyAtDashboard($second['headers'], $second['body']))->toBe($second['headers'][Headers::REQUEST_ID] ?? null)
    ;
});

it('never shows the key, the URL path or query, the body or exception text in output or logs (CAP-2)', function() {
    $visible = runPush(loopback(), pushDashboardUrl())[1];
    $body = pushStub()->requests()[0]['body'];
    pushStub()->respond(401, [], 'rejected-response-body');
    $visible .= runPush(loopback(), pushDashboardUrl())[1];
    $visible .= runPush(null, 'https://127.0.0.1:' . pushStub()->port . '/base?token=query-secret#fragment', ['timeout' => 2])[1];
    $visible .= runPush(null, 'http://127.0.0.1:' . pushStub()->port . '/base?token=query-secret#fragment')[1];
    $logs = allLogText();
    $visible .= $logs;

    expect($visible)->toContain('Sent.')->toContain('status=401')->toContain('reason=transport_failed')->toContain('reason=bad_settings')
        ->and(substr_count($logs, "\n") + 1)->toBe(count(PushCommandContext::$logTarget->lines ?? []))
    ;

    foreach ([
        pushSiteKey()->secretKeyBase64Url(),
        pushDashboardUrl(),
        PUSH_DASHBOARD_HOST,
        'user',
        'secret',
        'base',
        'api/v1/reports',
        'token',
        'query-secret',
        'fragment',
        $body,
        substr($body, 0, 20),
        'rejected-response-body',
        'cURL',
        'SSL',
        (string) getenv('CRAFT_LICENSE_KEY'),
        craftApp()->getConfig()->getGeneral()->securityKey,
    ] as $secret) {
        expect($secret)->not->toBe('')
            ->and(str_contains($visible, $secret))->toBeFalse()
        ;
    }
});

it('refuses a dashboard URL with a user name and password without showing any part of it in output or logs (CAP-2)', function() {
    $url = 'https://watch-user:watch-password@' . PUSH_DASHBOARD_HOST . ':' . pushStub()->port . '/base?token=query-secret#fragment';

    [$exitCode, $output] = runPush(loopback(), $url);
    $visible = $output . allLogText();

    expect($exitCode)->toBe(1)
        ->and($output)->toBe('Not sent: dashboardUrl is invalid.' . PHP_EOL)
        ->and(pushStub()->requests())->toBe([])
        ->and(trackingCache()->writes)->toBe([])
        ->and(pushLogLines())->toBe(['warning watchkeeper reason=bad_settings dashboardUrl=invalid'])
    ;

    foreach ([$url, 'watch-user', 'watch-password', PUSH_DASHBOARD_HOST, (string) pushStub()->port, 'base', 'token', 'query-secret', 'fragment'] as $part) {
        expect(str_contains($visible, $part))->toBeFalse();
    }
});

it('reports a cold push in a fresh process with only the attempt and success written (CAP-2)', function() {
    $database = databaseSnapshot();
    $files = siteFilesSnapshot();
    $process = proc_open(
        [
            PHP_BINARY, '-d', 'pcov.enabled=0', __DIR__ . '/../Support/cold-push.php',
            pushDashboardOrigin(), 'http://127.0.0.1:' . pushStub()->port, json_encode(PUSH_UPDATE_DATA, JSON_THROW_ON_ERROR),
        ],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        [...getenv(), 'WATCHKEEPER_PRIVATE_KEY' => pushSiteKey()->secretKeyBase64Url(), 'WATCHKEEPER_DASHBOARD_URL' => pushDashboardUrl()],
    );
    expect($process)->toBeResource();
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    $status = is_resource($process) ? proc_close($process) : -1;
    $lines = explode(PHP_EOL, trim($stdout));
    /** @var array{exitCode: int, output: string, writes: list<string>} $result */
    $result = json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);
    [$request] = pushStub()->requests() + [null];

    expect($status)->toBe(0)
        ->and($stderr)->toBe('')
        ->and($result['exitCode'])->toBe(0)
        ->and($result['output'])->toBe('Sent.' . PHP_EOL)
        ->and($result['writes'])->toBe(expectedPushWrites())
        ->and(pushStub()->requests())->toHaveCount(1)
        ->and(is_array($request) ? verifyAtDashboard($request['headers'], $request['body']) : null)->toBe($request['headers'][Headers::REQUEST_ID] ?? 'missing')
        ->and(is_array($request) ? json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR) : null)->toMatchArray(['health' => [
            'queueTotalJobs' => 0,
            'queueFailedJobs' => 0,
            'deprecationWarnings' => 0,
            'pendingProjectConfigChanges' => false,
        ]])
        ->and(databaseSnapshot())->toBe($database)
        ->and(changedFiles($files, siteFilesSnapshot()))->toBeIn([[], [bootProjectConfigCacheFile()]])
    ;
});

it('ignores config/guzzle.php so site HTTP settings cannot weaken or trace the push', function() {
    $directory = sys_get_temp_dir() . '/watchkeeper-guzzle-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $configFile = __DIR__ . '/../_craft/config/guzzle.php';
    file_put_contents($configFile, strtr(<<<'PHP'
        <?php

        declare(strict_types=1);

        $stack = GuzzleHttp\HandlerStack::create();
        $stack->push(GuzzleHttp\Middleware::retry(fn (int $retries): bool => $retries < 2));
        $stack->push(GuzzleHttp\Middleware::tap(function(): void {
            file_put_contents('DIRECTORY/handler-used', 'x', FILE_APPEND);
        }));

        return [
            'handler' => $stack,
            'verify' => false,
            'debug' => fopen('DIRECTORY/debug.log', 'a'),
            'cookies' => new GuzzleHttp\Cookie\FileCookieJar('DIRECTORY/cookies.json', true),
            'allow_redirects' => true,
            'query' => ['leak' => 'site-config'],
            'headers' => ['X-Site-Config' => 'yes'],
        ];
        PHP, ['DIRECTORY' => $directory]));
    pushStub()->respond(202, ['Set-Cookie' => 'session=dashboard-cookie; Max-Age=3600']);

    try {
        [$exitCode, $output] = runPush(loopback(), pushDashboardUrl());
        $requests = pushStub()->requests();
        $leftBehind = glob("{$directory}/*") ?: [];
        $siteClientUsesConfig = Craft::createGuzzleClient()->getConfig('verify') === false;
    } finally {
        unlink($configFile);
        array_map(unlink(...), glob("{$directory}/*") ?: []);
        rmdir($directory);
    }

    expect($exitCode)->toBe(0)
        ->and($output)->toBe('Sent.' . PHP_EOL)
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['uri'])->toBe('/base/api/v1/reports')
        ->and(array_change_key_case($requests[0]['headers']))->not->toHaveKey('x-site-config')
        ->and($leftBehind)->toBe([])
        ->and($siteClientUsesConfig)->toBeTrue()
    ;
});

it('refuses a dashboard with a self-signed certificate', function() {
    $server = SelfSignedTlsServer::start();

    try {
        $control = (new GuzzleHttp\Client())->get("https://127.0.0.1:{$server->port}/", ['verify' => false, 'http_errors' => false])->getStatusCode();
        [$exitCode, $output] = runPush(null, "https://127.0.0.1:{$server->port}/base", ['timeout' => 2]);
        $requestLines = $server->requestLines();
    } finally {
        $server->stop();
    }

    expect($control)->toBe(202)
        ->and($requestLines)->toBe(['GET / HTTP/1.1'])
        ->and($exitCode)->toBe(1)
        ->and($output)->toBe('Not delivered: the dashboard could not be reached.' . PHP_EOL)
        ->and(pushLogLines())->toBe(['warning watchkeeper reason=transport_failed keyId=' . pushSiteKey()->keyId()->value])
    ;
});

it('does not decode the response, so a junk compressed body still counts as accepted', function() {
    pushStub()->respond(202, ['Content-Encoding' => 'gzip'], 'this is not gzip data');

    [$exitCode, $output] = runPush(loopback(), pushDashboardUrl());

    expect($exitCode)->toBe(0)->and($output)->toBe('Sent.' . PHP_EOL);
});

it('drops a large response body without holding it in memory', function() {
    runPush(loopback(), pushDashboardUrl());
    pushStub()->respond(202, [], str_repeat('x', 1024 * 1024), repeat: 16);
    memory_reset_peak_usage();
    $baseline = memory_get_peak_usage();

    [$exitCode] = runPush(loopback(), pushDashboardUrl());

    expect($exitCode)->toBe(0)
        ->and(memory_get_peak_usage() - $baseline)->toBeLessThan(1024 * 1024)
    ;
});

it('sends through the proxy set in Craft general config', function() {
    $general = craftApp()->getConfig()->getGeneral();
    $previous = $general->httpProxy;
    $general->httpProxy = 'http://127.0.0.1:' . pushStub()->port;

    try {
        [$exitCode] = runPush(null, pushDashboardUrl(), ['timeout' => 2]);
    } finally {
        $general->httpProxy = $previous;
    }

    expect($exitCode)->toBe(1)
        ->and(array_column(pushStub()->requests(), 'method'))->toBe(['CONNECT'])
        ->and(array_column(pushStub()->requests(), 'uri'))->toBe([PUSH_DASHBOARD_HOST . ':' . pushStub()->port])
    ;
});
