<?php

declare(strict_types=1);

use craft\services\ProjectConfig;
use craft\services\Updates;
use Monolog\LogRecord;
use watchkeeperhq\protocol\envelope\Headers;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\PushGateStore;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\adapters\RuntimePush;
use watchkeeperhq\watchkeeper\console\controllers\PushController;
use watchkeeperhq\watchkeeper\jobs\PushJob;
use watchkeeperhq\watchkeeper\services\PushOutcome;
use watchkeeperhq\watchkeeper\tests\Support\CacheCallCounter;
use watchkeeperhq\watchkeeper\tests\Support\CapturedLog;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\DashboardStub;
use watchkeeperhq\watchkeeper\tests\Support\LoopbackTransport;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;
use watchkeeperhq\watchkeeper\tests\Support\ReadCountingCache;
use watchkeeperhq\watchkeeper\tests\Support\RecordingQueue;
use watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache;

const SCHEDULE_DASHBOARD_HOST = 'dashboard.test';

const SCHEDULE_UPDATE_DATA = [
    'cms' => ['status' => 'eligible', 'packageName' => 'craftcms/cms', 'releases' => []],
    'plugins' => [],
];

const SCHEDULE_STATE_KEYS = [
    PushStateReader::LAST_ATTEMPT_KEY,
    PushStateReader::LAST_SUCCESS_KEY,
    PushStateReader::ATTEMPTS_KEY,
    PushStateReader::LAST_REPORT_KEY,
    PushGateStore::FAILURES_KEY,
    PushGateStore::LOCK_KEY,
    PushGateStore::QUEUED_KEY,
];

class ScheduledPushController extends PushController
{
    public string $output = '';

    public ?HttpTransport $loopback = null;

    public function stdout($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }

    protected function transport(): HttpTransport
    {
        return $this->loopback ?? parent::transport();
    }
}

class LoopbackPushJob extends PushJob
{
    public ?HttpTransport $loopback = null;

    protected function transport(): HttpTransport
    {
        return $this->loopback ?? parent::transport();
    }
}

class ScheduleContext
{
    public static ?DashboardStub $stub = null;

    public static ?CapturedLog $log = null;
}

function scheduleStub(): DashboardStub
{
    return ScheduleContext::$stub ?? throw new RuntimeException('The dashboard stub is not running.');
}

function scheduleLog(): CapturedLog
{
    return ScheduleContext::$log ?? throw new RuntimeException('No captured log.');
}

function scheduleKey(): KeyPair
{
    return KeyPair::fromSeed(str_repeat("\x07", SODIUM_CRYPTO_SIGN_SEEDBYTES));
}

function scheduleOrigin(): string
{
    return 'https://' . SCHEDULE_DASHBOARD_HOST . ':' . scheduleStub()->port;
}

function scheduleDashboardUrl(): string
{
    return scheduleOrigin() . '/base?token=query-secret#fragment';
}

function scheduleLoopback(): LoopbackTransport
{
    return new LoopbackTransport(scheduleOrigin(), 'http://127.0.0.1:' . scheduleStub()->port);
}

/**
 * @return array<string, string>
 */
function scheduleEnvironment(): array
{
    return ['WATCHKEEPER_PRIVATE_KEY' => scheduleKey()->secretKeyBase64Url(), 'WATCHKEEPER_DASHBOARD_URL' => scheduleDashboardUrl()];
}

/**
 * @template T
 *
 * @param Closure(): T $callback
 * @param array<string, bool|float|int|string|null> $settings
 * @return T
 */
function withScheduleSettings(Closure $callback, array $settings = []): mixed
{
    return withEnvironment(scheduleEnvironment(), fn (): mixed => withPluginSettings(['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL', ...$settings], $callback));
}

/**
 * @return array{int, string}
 */
function scheduledPush(bool $force = false): array
{
    $controller = new ScheduledPushController('push', loadedPlugin());
    $controller->loopback = scheduleLoopback();
    $controller->force = $force;
    $exitCode = withScheduleSettings(fn (): int => $controller->actionIndex());

    return [$exitCode, $controller->output];
}

function runQueuedJob(): void
{
    $job = new LoopbackPushJob();
    $job->loopback = scheduleLoopback();
    withScheduleSettings(fn () => $job->execute(craftApp()->getQueue()));
}

function seedScheduleCache(yii\caching\CacheInterface $cache): void
{
    $cache->set(craftApp()->getUpdates()->cacheKey, SCHEDULE_UPDATE_DATA, 86400);
}

beforeEach(function() {
    CraftComponents::save(['api', 'cache', 'updates', 'queue']);
    craftApp()->set('api', new OfflineApi());
    craftApp()->set('cache', new WriteTrackingCache());
    craftApp()->set('updates', new Updates());
    seedScheduleCache(craftCache());
    trackingCache()->writes = [];
    ScheduleContext::$log = new CapturedLog();
    ScheduleContext::$stub = DashboardStub::start();
});

afterEach(function() {
    ScheduleContext::$stub?->stop();
    ScheduleContext::$stub = null;
    ScheduleContext::$log?->restore();
    ScheduleContext::$log = null;
    CraftComponents::restore();
});

it('sends nothing, builds no report and runs no update check when cron finds no push due (CAP-2)', function() {
    $cache = new ReadCountingCache();
    craftApp()->set('cache', $cache);
    seedScheduleCache($cache);
    $lastAttempt = time() - 60;
    $cache->set(PushStateReader::LAST_ATTEMPT_KEY, $lastAttempt);
    $cache->reads = [];

    [$exitCode, $output] = scheduledPush();

    expect($exitCode)->toBe(0)
        ->and($output)->toBe('Not sent: not due until ' . gmdate('Y-m-d\TH:i:s\Z', $lastAttempt + 3600) . '.' . PHP_EOL)
        ->and(scheduleStub()->requests())->toBe([])
        ->and($cache->readsOf(craftApp()->getUpdates()->cacheKey))->toBe(0)
        ->and($cache->readsOf(ProjectConfig::CACHE_KEY))->toBe(0)
        ->and(array_keys($cache->reads))->toBe([$cache->buildKey(PushStateReader::LAST_ATTEMPT_KEY), $cache->buildKey(PushGateStore::FAILURES_KEY)])
        ->and($cache->get(PushStateReader::LAST_ATTEMPT_KEY))->toBe($lastAttempt)
        ->and(scheduleLog()->agentLines())->toBe([])
    ;
});

it('accepts --force on the push command', function() {
    expect((new PushController('push', loadedPlugin()))->options('index'))->toContain('force');
});

it('sends with --force although no push is due (CAP-2)', function() {
    craftCache()->set(PushStateReader::LAST_ATTEMPT_KEY, time() - 60);

    [$exitCode, $output] = scheduledPush(force: true);

    expect($exitCode)->toBe(0)
        ->and($output)->toBe('Sent.' . PHP_EOL)
        ->and(scheduleStub()->requests())->toHaveCount(1)
    ;
});

it('refuses --force while another run holds the lock, and sends once the lock has gone', function() {
    craftCache()->add(PushGateStore::LOCK_KEY, 'other-run', 80);

    $busy = scheduledPush(force: true);
    craftCache()->delete(PushGateStore::LOCK_KEY);
    $sent = scheduledPush(force: true);

    expect($busy)->toBe([1, 'Not sent: another push is running.' . PHP_EOL])
        ->and($sent)->toBe([0, 'Sent.' . PHP_EOL])
        ->and(scheduleStub()->requests())->toHaveCount(1)
    ;
});

it('backs off after failed pushes and uses a fresh request ID for each attempt (CAP-2)', function() {
    scheduleStub()->respond(401);
    $rewind = function(int $seconds): void {
        $lastAttempt = craftCache()->get(PushStateReader::LAST_ATTEMPT_KEY);
        craftCache()->set(PushStateReader::LAST_ATTEMPT_KEY, (is_int($lastAttempt) ? $lastAttempt : 0) - $seconds);
    };

    $first = scheduledPush();
    $failuresAfterFirst = craftCache()->get(PushGateStore::FAILURES_KEY);
    $tooSoon = scheduledPush()[0];
    $rewind(3600);
    $second = scheduledPush();
    $failuresAfterSecond = craftCache()->get(PushGateStore::FAILURES_KEY);
    $rewind(3600);
    $backingOff = scheduledPush();
    $rewind(3600);
    scheduleStub()->respond(202);
    $third = scheduledPush();
    $requestIds = array_map(fn (array $request): ?string => $request['headers'][Headers::REQUEST_ID] ?? null, scheduleStub()->requests());

    expect($first)->toBe([1, 'Not delivered: the dashboard answered 401.' . PHP_EOL])
        ->and($failuresAfterFirst)->toBe(1)
        ->and($tooSoon)->toBe(0)
        ->and($second[0])->toBe(1)
        ->and($failuresAfterSecond)->toBe(2)
        ->and($backingOff[0])->toBe(0)
        ->and($backingOff[1])->toStartWith('Not sent: not due until ')
        ->and($third)->toBe([0, 'Sent.' . PHP_EOL])
        ->and(craftCache()->get(PushGateStore::FAILURES_KEY))->toBe(0)
        ->and($requestIds)->toHaveCount(3)
        ->and(array_unique(array_filter($requestIds)))->toHaveCount(3)
        ->and(scheduleLog()->agentLines())->toBe([
            'warning watchkeeper reason=rejected keyId=' . scheduleKey()->keyId()->value . ' status=401',
            'warning watchkeeper reason=rejected keyId=' . scheduleKey()->keyId()->value . ' status=401',
        ])
    ;
});

it('runs the queued job through the same gated push, clearing the queued marker (CAP-2)', function() {
    craftCache()->set(PushGateStore::QUEUED_KEY, true, 3600);

    runQueuedJob();
    runQueuedJob();

    expect(scheduleStub()->requests())->toHaveCount(1)
        ->and(craftCache()->get(PushGateStore::QUEUED_KEY))->toBeFalse()
        ->and(craftCache()->get(PushStateReader::LAST_SUCCESS_KEY))->toBeInt()
        ->and(craftCache()->get(PushGateStore::LOCK_KEY))->toBeFalse()
        ->and((new LoopbackPushJob())->getDescription())->toBe('Sending a Watchkeeper report')
    ;
});

it('never lets the queued job throw, even without a cache', function() {
    craftApp()->set('cache', null);

    withScheduleSettings(fn () => (new PushJob())->execute(craftApp()->getQueue()));

    expect(scheduleStub()->requests())->toBe([])
        ->and(scheduleLog()->agentLines())->toBe([
            'warning watchkeeper reason=state_not_recorded',
            'warning watchkeeper reason=state_unavailable',
        ])
    ;
});

it('makes one cache read and queues nothing from a web request when no push is due (CAP-2)', function() {
    $cache = new CacheCallCounter();
    $queue = new RecordingQueue();
    craftApp()->set('cache', $cache);
    craftApp()->set('queue', $queue);
    $cache->set(PushStateReader::LAST_ATTEMPT_KEY, time() - 60);
    $cache->reads = $cache->writes = 0;

    withScheduleSettings(fn () => RuntimePush::webTrigger()->fire());

    expect([$cache->reads, $cache->writes, count($queue->jobs)])->toBe([1, 0, 0]);
});

it('only queues a job from a web request when a push is due, with no network I/O and no report build (CAP-2)', function() {
    $cache = new CacheCallCounter();
    $queue = new RecordingQueue();
    craftApp()->set('cache', $cache);
    craftApp()->set('queue', $queue);

    withScheduleSettings(fn () => RuntimePush::webTrigger()->fire());
    withScheduleSettings(fn () => RuntimePush::webTrigger()->fire());

    expect($queue->jobs)->toHaveCount(1)
        ->and($queue->jobs[0])->toBeInstanceOf(PushJob::class)
        ->and(scheduleStub()->requests())->toBe([])
        ->and($cache->get(PushStateReader::LAST_ATTEMPT_KEY))->toBeFalse()
        ->and($cache->get(PushGateStore::QUEUED_KEY))->toBeTrue()
        ->and(scheduleLog()->agentLines())->toBe([])
    ;
});

it('queues nothing from a web request when the web trigger is off', function() {
    $queue = new RecordingQueue();
    craftApp()->set('queue', $queue);

    withScheduleSettings(fn () => RuntimePush::webTrigger()->fire(), ['webTrigger' => false]);

    expect($queue->jobs)->toBe([])->and(trackingCache()->writes)->toBe([]);
});

it('never throws into the web request when the cache or queue fails, and logs one reason', function(Closure $arrange) {
    $arrange();

    withScheduleSettings(fn () => RuntimePush::webTrigger()->fire());

    expect(scheduleLog()->agentLines())->toBe(['warning watchkeeper reason=web_trigger_failed']);
})->with([
    'no cache' => [fn () => craftApp()->set('cache', null)],
    'queue refuses' => [function() {
        $queue = new RecordingQueue();
        $queue->refusing = true;
        craftApp()->set('queue', $queue);
    }],
]);

it('queues one job on Craft\'s queue however long the queue goes unrun (CAP-2)', function() {
    craftApp()->set('queue', CraftComponents::saved('queue'));

    try {
        withScheduleSettings(fn () => RuntimePush::webTrigger()->fire());
        craftCache()->delete(PushGateStore::QUEUED_KEY);
        withScheduleSettings(fn () => RuntimePush::webTrigger()->fire());
        craftCache()->delete(PushGateStore::QUEUED_KEY);
        withScheduleSettings(fn () => RuntimePush::webTrigger()->fire());
        $jobs = (int) (new craft\db\Query())->from('{{%queue}}')->where(['description' => PushJob::DESCRIPTION])->count();
    } finally {
        craftApp()->getDb()->createCommand()->delete('{{%queue}}', ['description' => PushJob::DESCRIPTION])->execute();
    }

    expect($jobs)->toBe(1)
        ->and(craftCache()->get(PushGateStore::QUEUED_KEY))->toBeTrue()
        ->and(scheduleStub()->requests())->toBe([])
    ;
});

it('keeps the key and the dashboard URL path and query out of web and queue log context (CAP-2)', function(string $target) {
    scheduleLog()->restore();
    ScheduleContext::$log = new CapturedLog($target, logContext: true);
    scheduleStub()->respond(401);

    $outcome = withScheduleSettings(fn (): PushOutcome => RuntimePush::scheduler(scheduleLoopback())->run(true)->outcome);
    $agentLines = scheduleLog()->agentLines();
    $agentLog = scheduleLog()->everything();
    $contextRecords = array_filter(scheduleLog()->handler->getRecords(), fn (LogRecord $record): bool => $record->message === 'Request context:');
    $control = withScheduleSettings(function(): string {
        Craft::warning('control warning', 'watchkeeper-test');

        return scheduleLog()->everything();
    });

    expect($outcome)->toBe(PushOutcome::Rejected)
        ->and($agentLines)->toBe(['warning watchkeeper reason=rejected keyId=' . scheduleKey()->keyId()->value . ' status=401'])
        ->and($contextRecords)->toBe([])
        ->and($control)->toContain('Request context:')
        ->and($control)->toContain('query-secret')
        ->and($control)->not->toContain(scheduleKey()->secretKeyBase64Url())
    ;

    foreach ([scheduleKey()->secretKeyBase64Url(), scheduleDashboardUrl(), SCHEDULE_DASHBOARD_HOST, '/base', 'api/v1/reports', 'token', 'query-secret', 'fragment', 'WATCHKEEPER_'] as $secret) {
        expect(str_contains($agentLog, $secret))->toBeFalse();
    }
})->with(['web', 'queue']);

it('sends exactly one report per interval when cron and queued jobs race on the real Craft cache (CAP-2)', function() {
    $cache = CraftComponents::saved('cache');
    expect($cache)->toBeInstanceOf(craft\cache\FileCache::class);

    if (! $cache instanceof yii\caching\CacheInterface) {
        return;
    }

    $updatesKey = craftApp()->getUpdates()->cacheKey;
    $previousUpdates = $cache->get($updatesKey);
    array_map($cache->delete(...), SCHEDULE_STATE_KEYS);
    seedScheduleCache($cache);
    $rounds = [];

    try {
        foreach ([1, 2] as $round) {
            $startAt = microtime(true) + 5;
            $processes = [];
            $outputs = [];

            foreach (['cron', 'job', 'cron', 'job', 'cron', 'job', 'cron', 'job'] as $mode) {
                $processes[] = proc_open(
                    [PHP_BINARY, '-d', 'pcov.enabled=0', __DIR__ . '/../Support/race-push.php', $mode, (string) $startAt, scheduleOrigin(), 'http://127.0.0.1:' . scheduleStub()->port],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    null,
                    [...getenv(), ...scheduleEnvironment()],
                ) ?: throw new RuntimeException('A racing process did not start.');
                $outputs[] = $pipes;
            }

            $outcomes = [];
            $onTime = [];

            foreach ($processes as $index => $process) {
                $stdout = (string) stream_get_contents($outputs[$index][1]);
                $stderr = (string) stream_get_contents($outputs[$index][2]);
                expect(proc_close($process))->toBe(0)->and($stderr)->toBe('');
                $result = lastJsonLine($stdout);
                $outcome = $result['outcome'] ?? null;
                $outcomes[] = is_string($outcome) ? $outcome : 'missing';
                $onTime[] = $result['onTime'] ?? null;
            }

            $outputs = [];
            $rounds[$round] = ['requests' => count(scheduleStub()->requests()), 'outcomes' => $outcomes, 'onTime' => $onTime];
            $cache->set(PushStateReader::LAST_ATTEMPT_KEY, time() - 3600);
        }
    } finally {
        array_map($cache->delete(...), SCHEDULE_STATE_KEYS);
        $previousUpdates === false ? $cache->delete($updatesKey) : $cache->set($updatesKey, $previousUpdates);
    }

    expect($rounds[1]['requests'])->toBe(1)
        ->and($rounds[2]['requests'])->toBe(2)
    ;

    foreach ($rounds as $round) {
        expect($round['onTime'])->toBe(array_fill(0, 8, true))
            ->and(array_diff($round['outcomes'], ['sent', 'not_due', 'busy']))->toBe([])
            ->and(array_count_values($round['outcomes'])['sent'] ?? 0)->toBe(1)
        ;
    }
});

it('queues the job only after a cold web request has sent its response, changing only the queue and the agent\'s cache entry (CAP-2)', function(string $state, int $queued, array $pageWrittenAtPush, array $writes) {
    $database = databaseSnapshot();
    $files = siteFilesSnapshot();

    try {
        [$status, $stdout, $stderr] = runProcess([PHP_BINARY, '-d', 'pcov.enabled=0', __DIR__ . '/../Support/cold-web-trigger.php', $state], scheduleEnvironment());
        $result = lastJsonLine($stdout);
        $after = databaseSnapshot();
        $changedFiles = changedFiles($files, siteFilesSnapshot());
    } finally {
        craftApp()->getDb()->createCommand()->delete('{{%queue}}', ['description' => PushJob::DESCRIPTION])->execute();
    }

    expect($status)->toBe(0)
        ->and($stderr)->toBe('')
        ->and($result)->toBe([
            'console' => false,
            'status' => 200,
            'exitStatus' => 0,
            'page' => 'watchkeeper-test-page',
            'events' => ['prepared, jobs queued: 0'],
            'pageWrittenAtPush' => $pageWrittenAtPush,
            'queued' => $queued,
            'writes' => $writes,
        ])
        ->and(array_keys(array_diff_assoc($after, $database)))->toBe($queued === 1 ? ['queue'] : [])
        ->and(databaseSnapshot())->toBe($database)
        ->and($changedFiles)->toBeIn([[], [bootProjectConfigCacheFile()]])
    ;
})->with([
    'due' => ['due', 1, [true], ['add watchkeeper.queued', 'set schema cache tag', 'set queue table schema']],
    'not due' => ['not-due', 0, [], []],
]);

it('writes only the agent\'s cache entries when a cold queued job pushes (CAP-2)', function() {
    $database = databaseSnapshot();
    $files = siteFilesSnapshot();

    [$status, $stdout, $stderr] = runProcess(
        [PHP_BINARY, '-d', 'pcov.enabled=0', __DIR__ . '/../Support/cold-push.php', scheduleOrigin(), 'http://127.0.0.1:' . scheduleStub()->port, json_encode(SCHEDULE_UPDATE_DATA, JSON_THROW_ON_ERROR), 'job'],
        scheduleEnvironment(),
    );
    $result = lastJsonLine($stdout);
    $key = fn (string $name): string => trackingCache()->buildKey($name);

    expect($status)->toBe(0)
        ->and($stderr)->toBe('')
        ->and($result['writes'] ?? null)->toBe([
            'delete ' . $key(PushGateStore::QUEUED_KEY),
            'add ' . $key(PushGateStore::LOCK_KEY),
            'set ' . $key(PushStateReader::LAST_ATTEMPT_KEY),
            'set ' . $key(ProjectConfig::CACHE_KEY),
            'set ' . $key(PushStateReader::LAST_SUCCESS_KEY),
            'set ' . $key(PushStateReader::ATTEMPTS_KEY),
            'set ' . $key(PushStateReader::LAST_REPORT_KEY),
            'delete ' . $key(PushGateStore::LOCK_KEY),
        ])
        ->and(scheduleStub()->requests())->toHaveCount(1)
        ->and(databaseSnapshot())->toBe($database)
        ->and(changedFiles($files, siteFilesSnapshot()))->toBeIn([[], [bootProjectConfigCacheFile()]])
    ;
});
