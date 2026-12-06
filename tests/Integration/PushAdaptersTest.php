<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\adapters\CachePushStateReader;
use watchkeeperhq\watchkeeper\adapters\CachePushStateWriter;
use craft\log\MonologTarget;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use watchkeeperhq\watchkeeper\adapters\CachePushGateStore;
use watchkeeperhq\watchkeeper\adapters\CraftAgentLog;
use watchkeeperhq\watchkeeper\adapters\CraftClaimMutex;
use watchkeeperhq\watchkeeper\adapters\CraftPushQueue;
use watchkeeperhq\watchkeeper\adapters\PushGateStore;
use watchkeeperhq\watchkeeper\adapters\WebRequests;
use watchkeeperhq\watchkeeper\jobs\PushJob;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\services\Attempt;
use watchkeeperhq\watchkeeper\services\PushOutcome;
use watchkeeperhq\watchkeeper\tests\Support\CapturedLog;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\CacheCallCounter;
use watchkeeperhq\watchkeeper\tests\Support\RecordingQueue;
use watchkeeperhq\watchkeeper\tests\Support\MemoryLogTarget;
use yii\caching\ArrayCache;

class DurationRecordingCache extends ArrayCache
{
    /** @var array<string, int> */
    public array $durations = [];

    public bool $refusing = false;

    protected function setValue($key, $value, $duration): bool
    {
        $this->durations[$key] = $duration;

        return ! $this->refusing && parent::setValue($key, $value, $duration);
    }
}

function durationCache(): DurationRecordingCache
{
    $cache = craftApp()->getCache();

    return $cache instanceof DurationRecordingCache ? $cache : throw new RuntimeException('The cache is not recording durations.');
}

beforeEach(function() {
    CraftComponents::save(['cache']);
    craftApp()->set('cache', new DurationRecordingCache());
});

afterEach(function() {
    CraftComponents::restore();
});

it('writes the last attempt and last success as plain integers that status reads back, without expiry', function() {
    $writer = new CachePushStateWriter();
    $reader = new CachePushStateReader();

    $writer->recordAttempt(1800000000);
    $writer->recordSuccess(1799996400);

    expect($reader->lastAttempt())->toBe(1800000000)
        ->and($reader->lastSuccess())->toBe(1799996400)
        ->and(craftCache()->get(PushStateReader::LAST_ATTEMPT_KEY))->toBe(1800000000)
        ->and(craftCache()->get(PushStateReader::LAST_SUCCESS_KEY))->toBe(1799996400)
        ->and(durationCache()->durations)->toBe([
            durationCache()->buildKey(PushStateReader::LAST_ATTEMPT_KEY) => 0,
            durationCache()->buildKey(PushStateReader::LAST_SUCCESS_KEY) => 0,
        ])
    ;
});

it('overwrites an earlier attempt and leaves the last success alone', function() {
    $writer = new CachePushStateWriter();
    $writer->recordSuccess(1700000000);
    $writer->recordAttempt(1700000000);

    $writer->recordAttempt(1800000000);

    expect((new CachePushStateReader())->lastAttempt())->toBe(1800000000)
        ->and((new CachePushStateReader())->lastSuccess())->toBe(1700000000)
    ;
});

it('throws when the cache refuses the write', function(string $method) {
    durationCache()->refusing = true;

    expect(fn () => (new CachePushStateWriter())->{$method}(1800000000))->toThrow(RuntimeException::class, 'The push state was not saved.');
})->with(['recordAttempt', 'recordSuccess']);

it('keeps the last ten attempts newest first and the last accepted report, without expiry', function() {
    $writer = new CachePushStateWriter();

    foreach (range(1, 12) as $n) {
        $writer->recordOutcome(new Attempt(1800000000 + $n, $n % 2 === 0 ? PushOutcome::Sent : PushOutcome::Rejected, $n % 2 === 0 ? 202 : 401), $n === 4 ? '{"report":4}' : null);
    }

    $attempts = (new CachePushStateReader())->recentAttempts();

    expect(array_map(fn (Attempt $attempt): int => $attempt->at, $attempts))->toBe(range(1800000012, 1800000003, -1))
        ->and($attempts[0]->outcome)->toBe(PushOutcome::Sent)
        ->and($attempts[0]->statusCode)->toBe(202)
        ->and($attempts[1]->succeeded())->toBeFalse()
        ->and((new CachePushStateReader())->lastReport())->toBe('{"report":4}')
        ->and(durationCache()->durations[durationCache()->buildKey(PushStateReader::ATTEMPTS_KEY)])->toBe(0)
        ->and(durationCache()->durations[durationCache()->buildKey(PushStateReader::LAST_REPORT_KEY)])->toBe(0)
    ;
});

it('reads no history, report or failures from an empty cache or from entries in another shape', function() {
    $reader = new CachePushStateReader();
    $empty = [$reader->recentAttempts(), $reader->lastReport(), $reader->failures()];
    craftCache()->set(PushStateReader::ATTEMPTS_KEY, [[0, 'sent', 202], ['x', 'sent'], [1800000000, 'unknown'], 'junk', [1800000001, 'transport_failed', 'x'], [1800000002, 'sent', 202]]);
    craftCache()->set(PushStateReader::LAST_REPORT_KEY, '');
    craftCache()->set(PushGateStore::FAILURES_KEY, -2);

    $attempts = $reader->recentAttempts();

    expect($empty)->toBe([[], null, 0])
        ->and(array_map(fn (Attempt $attempt): array => [$attempt->at, $attempt->outcome, $attempt->statusCode], $attempts))->toBe([
            [1800000001, PushOutcome::TransportFailed, null],
            [1800000002, PushOutcome::Sent, 202],
        ])
        ->and($reader->lastReport())->toBeNull()
        ->and($reader->failures())->toBe(0)
    ;
});

it('reads the failure count the gate records', function() {
    (new CachePushGateStore())->recordFailures(3);

    expect((new CachePushStateReader())->failures())->toBe(3);
});

it('throws when the cache refuses the history', function() {
    durationCache()->refusing = true;

    expect(fn () => (new CachePushStateWriter())->recordOutcome(new Attempt(1800000000, PushOutcome::Sent, 202), '{}'))->toThrow(RuntimeException::class, 'The push state was not saved.');
});

it('throws when Craft has no cache', function() {
    craftApp()->set('cache', null);

    expect(fn () => (new CachePushStateWriter())->recordAttempt(1800000000))->toThrow(RuntimeException::class, 'Craft has no cache component.');
});

it('logs one warning line with the reason code and identifiers under the plugin category', function() {
    $log = new CapturedLog();

    try {
        (new CraftAgentLog())->warning('rejected', ['keyId' => 'LlSGXeF_TbwKbCPnIfyKhg', 'status' => 401]);
        (new CraftAgentLog())->warning('push_failed');
        $lines = $log->agentLines();
        $dispatched = $log->dispatched->lines;
    } finally {
        $log->restore();
    }

    expect($lines)->toBe([
        'warning watchkeeper reason=rejected keyId=LlSGXeF_TbwKbCPnIfyKhg status=401',
        'warning watchkeeper reason=push_failed',
    ])->and($dispatched)->toBe([]);
});

it('logs to the enabled one of Craft\'s default targets', function() {
    $web = new TestHandler();
    $queue = new TestHandler();
    $targets = craftApp()->getLog()->targets;
    craftApp()->getLog()->targets = [
        'web' => new MonologTarget(['name' => 'web', 'enabled' => false, 'logger' => fn (): Logger => (new Logger('web'))->pushHandler($web)]),
        'queue' => new MonologTarget(['name' => 'queue', 'logger' => fn (): Logger => (new Logger('queue'))->pushHandler($queue)]),
    ];

    try {
        (new CraftAgentLog())->warning('rejected');
    } finally {
        craftApp()->getLog()->targets = $targets;
    }

    expect($web->getRecords())->toBe([])
        ->and(array_map(fn (Monolog\LogRecord $record): string => $record->message, $queue->getRecords()))->toBe(['reason=rejected'])
    ;
});

it('writes nothing when the site has replaced Craft\'s default log targets', function() {
    Craft::getLogger()->flush(true);
    $targets = craftApp()->getLog()->targets;
    $custom = new MemoryLogTarget();
    craftApp()->getLog()->targets = ['console' => $custom, 'disabled' => new MonologTarget(['name' => 'web', 'enabled' => false])];

    try {
        (new CraftAgentLog())->warning('rejected');
        Craft::getLogger()->flush(true);
    } finally {
        craftApp()->getLog()->targets = $targets;
    }

    expect($custom->lines)->toBe([]);
});

it('reads the last attempt and failure count in one cache call', function() {
    $cache = new CacheCallCounter();
    craftApp()->set('cache', $cache);
    $store = new CachePushGateStore();

    $empty = $store->schedule();
    $cache->set(PushStateReader::LAST_ATTEMPT_KEY, 1800000000);
    $cache->set(PushGateStore::FAILURES_KEY, 3);
    $cache->reads = 0;
    $schedule = $store->schedule();

    expect([$empty->lastAttempt, $empty->failures])->toBe([null, 0])
        ->and([$schedule->lastAttempt, $schedule->failures])->toBe([1800000000, 3])
        ->and($cache->reads)->toBe(1)
    ;
});

it('treats malformed schedule entries as absent', function(mixed $lastAttempt, mixed $failures) {
    craftCache()->set(PushStateReader::LAST_ATTEMPT_KEY, $lastAttempt);
    craftCache()->set(PushGateStore::FAILURES_KEY, $failures);

    $schedule = (new CachePushGateStore())->schedule();

    expect([$schedule->lastAttempt, $schedule->failures])->toBe([null, 0]);
})->with([
    'strings' => ['1800000000', '3'],
    'zero and negative' => [0, -2],
    'floats' => [1800000000.0, 3.0],
]);

it('locks once with an expiry, and unlocks only for the holder', function() {
    $store = new CachePushGateStore();

    $first = $store->lock('first', 80);
    $second = $store->lock('second', 80);
    $locked = $store->isLocked();
    $store->unlock('second');
    $stillLocked = $store->isLocked();
    $store->unlock('first');

    expect($first)->toBeTrue()
        ->and($second)->toBeFalse()
        ->and($locked)->toBeTrue()
        ->and($stillLocked)->toBeTrue()
        ->and($store->isLocked())->toBeFalse()
        ->and(durationCache()->durations[durationCache()->buildKey(PushGateStore::LOCK_KEY)] ?? null)->toBeNull()
    ;
});

it('lets a lock left by a crashed run expire on the real Craft cache', function() {
    $cache = CraftComponents::saved('cache');
    expect($cache)->toBeInstanceOf(yii\caching\FileCache::class);
    craftApp()->set('cache', $cache);
    $store = new CachePushGateStore();
    craftCache()->delete(PushGateStore::LOCK_KEY);

    try {
        $locked = $store->lock('crashed', 1);
        $blocked = $store->lock('next', 80);
        sleep(2);
        $afterExpiry = $store->lock('next', 80);
    } finally {
        craftCache()->delete(PushGateStore::LOCK_KEY);
    }

    expect([$locked, $blocked, $afterExpiry])->toBe([true, false, true]);
});

it('records the failure count without expiry and throws when the cache refuses it', function() {
    $store = new CachePushGateStore();
    $store->recordFailures(2);

    expect(craftCache()->get(PushGateStore::FAILURES_KEY))->toBe(2)
        ->and(durationCache()->durations[durationCache()->buildKey(PushGateStore::FAILURES_KEY)])->toBe(0)
    ;

    durationCache()->refusing = true;

    expect(fn () => $store->recordFailures(3))->toThrow(RuntimeException::class, 'The failure count was not saved.');
});

it('marks a queued job once until cleared', function() {
    $store = new CachePushGateStore();

    $first = $store->markQueued(3600);
    $second = $store->markQueued(3600);
    $store->clearQueued();

    expect([$first, $second, $store->markQueued(3600)])->toBe([true, false, true]);
});

it('throws from every gate call when Craft has no cache', function(string $method, array $arguments) {
    craftApp()->set('cache', null);

    expect(fn () => (new CachePushGateStore())->{$method}(...$arguments))->toThrow(RuntimeException::class, 'Craft has no cache component.');
})->with([
    'schedule' => ['schedule', []],
    'lock' => ['lock', ['token', 80]],
    'isLocked' => ['isLocked', []],
    'unlock' => ['unlock', ['token']],
    'recordFailures' => ['recordFailures', [1]],
    'markQueued' => ['markQueued', [60]],
    'clearQueued' => ['clearQueued', []],
]);

it('claims through Craft\'s mutex component, which another holder blocks', function() {
    $mutex = new CraftClaimMutex();
    // Advisory locks are re-entrant per database session, so the other holder needs its own connection.
    $connection = clone craftApp()->getDb();
    $other = new yii\mutex\PgsqlMutex(['db' => $connection]);

    expect(craftApp()->getMutex())->toBeInstanceOf(craft\mutex\Mutex::class)
        ->and($other->acquire(CraftClaimMutex::NAME))->toBeTrue()
    ;

    $started = microtime(true);
    $blocked = $mutex->acquire();
    $waited = microtime(true) - $started;
    $other->release(CraftClaimMutex::NAME);
    $acquired = $mutex->acquire();
    $mutex->release();

    expect($blocked)->toBeFalse()
        ->and($waited)->toBeGreaterThanOrEqual(CraftClaimMutex::TIMEOUT_SECONDS - 0.1)
        ->and($acquired)->toBeTrue()
        ->and($other->acquire(CraftClaimMutex::NAME))->toBeTrue()
    ;

    $other->release(CraftClaimMutex::NAME);
    $connection->close();
});

it('pushes one job carrying no data onto Craft\'s queue', function() {
    CraftComponents::save(['queue']);
    $queue = new RecordingQueue();
    craftApp()->set('queue', $queue);

    (new CraftPushQueue())->push();

    $job = $queue->jobs[0] ?? null;

    expect($queue->jobs)->toHaveCount(1)
        ->and($job)->toBeInstanceOf(PushJob::class)
        ->and($job instanceof PushJob ? get_object_vars($job) : null)->toBe(['description' => null])
    ;

    $queue->refusing = true;

    expect(fn () => (new CraftPushQueue())->push())->toThrow(RuntimeException::class, 'The push job was not queued.');
});

it('registers nothing in a console request, and fires the web trigger after a web response is sent', function() {
    CraftComponents::save(['request', 'response', 'queue']);
    $queue = new RecordingQueue();
    craftApp()->set('queue', $queue);

    $console = WebRequests::fireWebTriggerAfterEach();
    $request = new craft\web\Request();
    $request->setIsConsoleRequest(false);
    craftApp()->set('request', $request);
    $consoleResponse = WebRequests::fireWebTriggerAfterEach();
    $response = new craft\web\Response();
    craftApp()->set('response', $response);
    $handler = WebRequests::fireWebTriggerAfterEach();
    $queuedBeforeSend = count($queue->jobs);
    $response->trigger(yii\web\Response::EVENT_AFTER_SEND);
    $registered = $response->off(yii\web\Response::EVENT_AFTER_SEND, $handler);

    expect($console)->toBeNull()
        ->and($consoleResponse)->toBeNull()
        ->and($handler)->toBeInstanceOf(Closure::class)
        ->and($queuedBeforeSend)->toBe(0)
        ->and($registered)->toBeTrue()
        ->and($queue->jobs)->toHaveCount(1)
        ->and($queue->jobs[0] ?? null)->toBeInstanceOf(PushJob::class)
    ;
});

it('finds a push job waiting or running in Craft\'s queue without rewriting the queue', function() {
    $queue = craftApp()->getQueue();
    expect($queue)->toBeInstanceOf(craft\queue\Queue::class);
    $table = $queue instanceof craft\queue\Queue ? $queue->tableName : '';
    $adapter = new CraftPushQueue();

    try {
        $none = $adapter->hasWaitingJob();
        $adapter->push();
        $before = databaseSnapshot();
        $waiting = $adapter->hasWaitingJob();
        $unchanged = databaseSnapshot() === $before;
        craftApp()->getDb()->createCommand()->update($table, ['fail' => true], ['description' => PushJob::DESCRIPTION])->execute();
        $failed = $adapter->hasWaitingJob();
    } finally {
        craftApp()->getDb()->createCommand()->delete($table, ['description' => PushJob::DESCRIPTION])->execute();
    }

    expect([$none, $waiting, $unchanged, $failed])->toBe([false, true, true, false]);
});

it('looks for no waiting job on a queue that is not Craft\'s own', function() {
    CraftComponents::save(['queue']);
    craftApp()->set('queue', new RecordingQueue());

    expect((new CraftPushQueue())->hasWaitingJob())->toBeFalse();
});

it('says whether warnings are written to one of Craft\'s default log targets', function() {
    $log = new CapturedLog();

    try {
        $writes = (new CraftAgentLog())->writesWarnings();
    } finally {
        $log->restore();
    }

    $targets = craftApp()->getLog()->targets;
    craftApp()->getLog()->targets = ['custom' => new MemoryLogTarget()];

    try {
        $replaced = (new CraftAgentLog())->writesWarnings();
    } finally {
        craftApp()->getLog()->targets = $targets;
    }

    expect([$writes, $replaced])->toBe([true, false]);
});
