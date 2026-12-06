<?php

declare(strict_types=1);

use watchkeeperhq\protocol\envelope\Headers;
use watchkeeperhq\protocol\envelope\RandomRequestIdGenerator;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\services\PushClaim;
use watchkeeperhq\watchkeeper\services\Attempt;
use watchkeeperhq\watchkeeper\services\PushClient;
use watchkeeperhq\watchkeeper\services\PushGate;
use watchkeeperhq\watchkeeper\services\PushOutcome;
use watchkeeperhq\watchkeeper\services\PushResult;
use watchkeeperhq\watchkeeper\services\PushScheduler;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\services\WebTrigger;
use watchkeeperhq\watchkeeper\tests\Support\FakeAgentAdapter;
use watchkeeperhq\watchkeeper\tests\Support\FakeClaimMutex;
use watchkeeperhq\watchkeeper\tests\Support\FakePushGateStore;
use watchkeeperhq\watchkeeper\tests\Support\FakePushQueue;
use watchkeeperhq\watchkeeper\tests\Support\FakePushStateWriter;
use watchkeeperhq\watchkeeper\tests\Support\FakeSite;
use watchkeeperhq\watchkeeper\tests\Support\FixedClock;
use watchkeeperhq\watchkeeper\tests\Support\RecordingLog;
use watchkeeperhq\watchkeeper\tests\Support\RecordingTransport;
use watchkeeperhq\watchkeeper\tests\Support\SequenceRequestIds;

const SCHEDULE_INTERVAL = 3600;

class ScheduleHarness
{
    public FakeSite $site;

    public FakeAgentAdapter $agent;

    public FixedClock $clock;

    public RecordingTransport $transport;

    public FakePushStateWriter $state;

    public FakePushGateStore $store;

    public FakeClaimMutex $mutex;

    public FakePushQueue $queue;

    public RecordingLog $log;

    public KeyPair $keyPair;

    public function __construct()
    {
        $this->site = FakeSite::fromFixture('healthy');
        $this->keyPair = KeyPair::fromSeed(str_repeat("\x06", SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $this->agent = new FakeAgentAdapter();
        $this->agent->dashboardUrl = 'https://dashboard.example.com';
        $this->agent->privateKey = $this->keyPair->secretKeyBase64Url();
        $this->clock = $this->site->clock;
        $this->transport = new RecordingTransport();
        $this->state = new FakePushStateWriter();
        $this->store = new FakePushGateStore($this->state);
        $this->mutex = new FakeClaimMutex();
        $this->queue = new FakePushQueue();
        $this->log = new RecordingLog();
    }

    public function gate(): PushGate
    {
        return new PushGate($this->store, $this->mutex, $this->state, $this->clock, new SequenceRequestIds(), $this->log);
    }

    public function scheduler(): PushScheduler
    {
        $client = new PushClient($this->agent, new ReportEncoder($this->site->builder()), $this->clock, new RandomRequestIdGenerator(), $this->transport, $this->log);

        return new PushScheduler($this->agent, $this->gate(), $client, $this->log);
    }

    public function trigger(): WebTrigger
    {
        return new WebTrigger($this->agent, $this->gate(), $this->queue, $this->log);
    }

    public function run(bool $force = false): PushResult
    {
        return $this->scheduler()->run($force);
    }

    public function attemptedAt(int $timestamp, int $failures = 0): void
    {
        $this->state->attempts = [$timestamp];
        $this->store->failures = $failures;
    }

    /**
     * @return list<string>
     */
    public function reasons(): array
    {
        return array_map(fn (array $warning): string => $warning[0], $this->log->warnings);
    }
}

it('sends when no push was ever attempted, stamping the attempt before the report is built (CAP-2)', function() {
    $push = new ScheduleHarness();

    $result = $push->run();

    expect($result->outcome)->toBe(PushOutcome::Sent)
        ->and($push->transport->requests)->toHaveCount(1)
        ->and($push->state->attempts)->toBe([$push->clock->now])
        ->and($push->state->successes)->toBe([$push->clock->now])
        ->and($push->store->calls)->toBe(['schedule', 'lock', 'unlock'])
        ->and($push->store->lockSeconds)->toBe(80)
        ->and($push->store->lock)->toBeNull()
        ->and($push->mutex->calls)->toBe(['acquire', 'release', 'acquire', 'release'])
        ->and($push->log->warnings)->toBe([])
    ;
});

it('sends once the interval has elapsed since the last attempt', function() {
    $push = new ScheduleHarness();
    $push->attemptedAt($push->clock->now - SCHEDULE_INTERVAL);

    expect($push->run()->outcome)->toBe(PushOutcome::Sent)
        ->and($push->transport->requests)->toHaveCount(1)
    ;
});

it('builds no report and runs no update check when a push is not due (CAP-2)', function() {
    $push = new ScheduleHarness();
    $push->attemptedAt($push->clock->now - SCHEDULE_INTERVAL + 1);

    $result = $push->run();

    expect($result->outcome)->toBe(PushOutcome::NotDue)
        ->and($result->notDueUntil)->toBe($push->clock->now + 1)
        ->and($result->line())->toBe('Not sent: not due until ' . gmdate('Y-m-d\TH:i:s\Z', $push->clock->now + 1) . '.')
        ->and($result->commandResult()->exitCode)->toBe(0)
        ->and($push->site->updates->calls)->toBe([])
        ->and($push->transport->requests)->toBe([])
        ->and($push->store->calls)->toBe(['schedule'])
        ->and($push->state->attempts)->toBe([$push->clock->now - SCHEDULE_INTERVAL + 1])
        ->and($push->mutex->calls)->toBe(['acquire', 'release'])
        ->and($push->log->warnings)->toBe([])
    ;
});

it('uses the configured interval for the due check', function() {
    $push = new ScheduleHarness();
    $push->agent->pushInterval = 900;
    $push->attemptedAt($push->clock->now - 900);

    expect($push->run()->outcome)->toBe(PushOutcome::Sent);
});

it('times a run with the default interval when the configured one is invalid, and still refuses to send', function() {
    $push = new ScheduleHarness();
    $push->agent->pushInterval = 5;
    $push->attemptedAt($push->clock->now - SCHEDULE_INTERVAL + 1);

    expect($push->run()->outcome)->toBe(PushOutcome::NotDue);

    $push->attemptedAt($push->clock->now - SCHEDULE_INTERVAL);

    expect($push->run()->outcome)->toBe(PushOutcome::BadSettings)
        ->and($push->store->lockSeconds)->toBe(80)
        ->and($push->store->failures)->toBe(1)
    ;
});

it('holds the cache lock for twice the timeout plus a minute', function() {
    $push = new ScheduleHarness();
    $push->agent->timeout = 60;

    $push->run();

    expect($push->store->lockSeconds)->toBe(180);
});

it('waits the interval after one failure, then doubles the wait up to a day (CAP-2)', function(int $interval, int $failures, int $wait) {
    expect(PushGate::wait($interval, $failures))->toBe($wait);
})->with([
    'no failures' => [3600, 0, 3600],
    'one failure' => [3600, 1, 3600],
    'two failures' => [3600, 2, 7200],
    'three failures' => [3600, 3, 14400],
    'five failures' => [3600, 5, 57600],
    'capped at a day' => [3600, 6, 86400],
    'many failures' => [3600, PushGate::MAX_FAILURES, 86400],
    'minimum interval' => [900, 4, 7200],
    'interval of a day never shortens' => [86400, 3, 86400],
    'negative count is none' => [3600, -1, 3600],
]);

it('backs off after failed pushes before trying again (CAP-2)', function() {
    $push = new ScheduleHarness();
    $push->attemptedAt($push->clock->now - 2 * SCHEDULE_INTERVAL + 1, 2);

    expect($push->run()->outcome)->toBe(PushOutcome::NotDue)
        ->and($push->transport->requests)->toBe([])
    ;

    $push->clock->now++;

    expect($push->run()->outcome)->toBe(PushOutcome::Sent)
        ->and($push->store->failures)->toBe(0)
        ->and($push->store->calls)->toBe(['schedule', 'schedule', 'lock', 'recordFailures', 'unlock'])
    ;
});

it('counts every failed run and resets the count after a success, with a fresh request ID per attempt (CAP-2)', function() {
    $push = new ScheduleHarness();
    $push->transport->status = 401;
    $requestIds = [];

    foreach ([1, 2, 3] as $expectedFailures) {
        expect($push->run()->outcome)->toBe(PushOutcome::Rejected)
            ->and($push->store->failures)->toBe($expectedFailures)
            ->and($push->run()->outcome)->toBe(PushOutcome::NotDue)
        ;
        $push->clock->now += PushGate::wait(SCHEDULE_INTERVAL, $expectedFailures);
    }

    $push->transport->status = 202;

    expect($push->run()->outcome)->toBe(PushOutcome::Sent)
        ->and($push->store->failures)->toBe(0)
        ->and($push->transport->requests)->toHaveCount(4)
    ;

    foreach ($push->transport->requests as $request) {
        $requestIds[] = $request['headers'][Headers::REQUEST_ID];
    }

    expect(array_unique($requestIds))->toHaveCount(4)
        ->and($push->reasons())->toBe(['rejected', 'rejected', 'rejected'])
    ;
});

it('does not grow the failure count past its cap', function() {
    $push = new ScheduleHarness();
    $push->transport->status = 500;
    $push->store->failures = PushGate::MAX_FAILURES;

    $push->run(force: true);

    expect($push->store->failures)->toBe(PushGate::MAX_FAILURES);
});

it('counts a run refused for bad settings as a failure, so a broken setup backs off too', function() {
    $push = new ScheduleHarness();
    $push->agent->privateKey = null;

    expect($push->run()->outcome)->toBe(PushOutcome::BadSettings)
        ->and($push->state->attempts)->toBe([$push->clock->now])
        ->and($push->store->failures)->toBe(1)
        ->and($push->run()->outcome)->toBe(PushOutcome::NotDue)
        ->and($push->reasons())->toBe(['bad_settings'])
    ;
});

it('sends with --force although not due or backing off, still taking the mutex (CAP-2)', function() {
    $push = new ScheduleHarness();
    $push->attemptedAt($push->clock->now - 1, 4);

    $result = $push->run(force: true);

    expect($result->outcome)->toBe(PushOutcome::Sent)
        ->and($push->transport->requests)->toHaveCount(1)
        ->and($push->mutex->calls)->toBe(['acquire', 'release', 'acquire', 'release'])
        ->and($push->store->calls)->toBe(['schedule', 'lock', 'recordFailures', 'unlock'])
        ->and($push->state->attempts)->toBe([$push->clock->now - 1, $push->clock->now])
        ->and($push->store->failures)->toBe(0)
    ;
});

it('refuses with --force while another run holds the cache lock', function() {
    $push = new ScheduleHarness();
    $push->store->lock = 'other-run';

    $result = $push->run(force: true);

    expect($result->outcome)->toBe(PushOutcome::Busy)
        ->and($result->line())->toBe('Not sent: another push is running.')
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($push->transport->requests)->toBe([])
        ->and($push->site->updates->calls)->toBe([])
        ->and($push->state->attempts)->toBe([])
        ->and($push->store->lock)->toBe('other-run')
        ->and($push->mutex->held)->toBeFalse()
        ->and($push->log->warnings)->toBe([])
    ;
});

it('refuses when Craft\'s mutex is held by another claim', function(bool $force) {
    $push = new ScheduleHarness();
    $push->mutex->heldElsewhere = true;

    $result = $push->run($force);

    expect($result->outcome)->toBe(PushOutcome::Busy)
        ->and($push->store->calls)->toBe([])
        ->and($push->mutex->calls)->toBe(['acquire'])
        ->and($push->transport->requests)->toBe([])
    ;
})->with(['scheduled' => [false], 'forced' => [true]]);

it('sends nothing when the push state cannot be read or locked', function(string $failing, array $mutexCalls) {
    $push = new ScheduleHarness();

    if ($failing === 'acquire') {
        $push->mutex->throwing = ['acquire'];
    } else {
        $push->store->throwing = [$failing];
    }

    $result = $push->run();

    expect($result->outcome)->toBe(PushOutcome::StateUnavailable)
        ->and($result->line())->toBe('Not sent: the push state cannot be read.')
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($push->transport->requests)->toBe([])
        ->and($push->site->updates->calls)->toBe([])
        ->and($push->mutex->calls)->toBe($mutexCalls)
        ->and($push->mutex->held)->toBeFalse()
        ->and($push->log->warnings)->toBe([['state_unavailable', []]])
    ;
})->with([
    'schedule' => ['schedule', ['acquire', 'release']],
    'lock' => ['lock', ['acquire', 'release']],
    'mutex' => ['acquire', ['acquire']],
]);

it('sends nothing and releases the lock when the attempt cannot be recorded', function() {
    $push = new ScheduleHarness();
    $push->state->throwing = ['recordAttempt'];

    $result = $push->run();

    expect($result->outcome)->toBe(PushOutcome::AttemptNotRecorded)
        ->and($result->line())->toBe('Not sent: the push state cannot be saved.')
        ->and($push->transport->requests)->toBe([])
        ->and($push->site->updates->calls)->toBe([])
        ->and($push->store->lock)->toBeNull()
        ->and($push->store->calls)->toBe(['schedule', 'lock', 'unlock'])
        ->and($push->log->warnings)->toBe([['attempt_not_recorded', []]])
    ;
});

it('still sends when Craft\'s mutex cannot be released, and logs it', function() {
    $push = new ScheduleHarness();
    $push->mutex->throwing = ['release'];

    expect($push->run()->outcome)->toBe(PushOutcome::Sent)
        ->and($push->store->lock)->toBeNull()
        ->and($push->log->warnings)->toBe([['state_not_recorded', []], ['state_not_recorded', []]])
    ;
});

it('unlocks only under Craft\'s mutex, leaving the lock to expire when the mutex cannot be taken', function(bool|string $answer, bool $succeeds, array $reasons) {
    $push = new ScheduleHarness();
    $push->transport->status = $succeeds ? 202 : 401;
    $push->mutex->answers = [true, $answer];

    $result = $push->run();

    expect($result->outcome)->toBe($succeeds ? PushOutcome::SuccessNotRecorded : PushOutcome::Rejected)
        ->and($push->store->lock)->not->toBeNull()
        ->and($push->store->calls)->not->toContain('unlock')
        ->and($push->reasons())->toBe($reasons)
    ;
})->with([
    'mutex held after a success' => [false, true, ['success_not_recorded']],
    'mutex fails after a success' => ['throw', true, ['success_not_recorded']],
    'mutex held after a failure' => [false, false, ['rejected', 'state_not_recorded']],
]);

it('reports a delivered push whose success cannot be recorded as a failure', function(string $failing) {
    $push = new ScheduleHarness();
    $push->store->failures = 0;

    if ($failing === 'recordSuccess') {
        $push->state->throwing = ['recordSuccess'];
    } else {
        $push->store->throwing = [$failing];
        $push->store->failures = 1;
        $push->attemptedAt($push->clock->now - SCHEDULE_INTERVAL, 1);
    }

    $result = $push->run();

    expect($result->outcome)->toBe(PushOutcome::SuccessNotRecorded)
        ->and($result->statusCode)->toBe(202)
        ->and($result->line())->toBe('Delivered, but the push state cannot be saved.')
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($push->transport->requests)->toHaveCount(1)
        ->and($push->log->warnings)->toBe([['success_not_recorded', []]])
    ;
})->with(['recordSuccess', 'recordFailures', 'unlock']);

it('keeps the push failure when the failure count cannot be recorded, and logs that too', function(string $failing) {
    $push = new ScheduleHarness();
    $push->transport->status = 401;
    $push->store->throwing = [$failing];

    $result = $push->run();

    expect($result->outcome)->toBe(PushOutcome::Rejected)
        ->and($push->reasons())->toBe(['rejected', 'state_not_recorded'])
    ;
})->with(['recordFailures', 'unlock']);

it('catches a settings failure before the gate', function() {
    $push = new ScheduleHarness();
    $push->agent->throwing = ['settings'];

    expect($push->run()->outcome)->toBe(PushOutcome::Failed)
        ->and($push->mutex->calls)->toBe([])
        ->and($push->log->warnings)->toBe([['push_failed', []]])
    ;
});

it('returns gate failures even when the log cannot be written', function() {
    $push = new ScheduleHarness();
    $push->log->throwing = ['warning'];
    $push->store->throwing = ['schedule'];

    expect($push->run()->outcome)->toBe(PushOutcome::StateUnavailable);

    $push->store->throwing = [];
    $push->agent->throwing = ['settings'];

    expect($push->run()->outcome)->toBe(PushOutcome::Failed);
});

it('clears the queued marker when the job starts, then runs the same gated push', function() {
    $push = new ScheduleHarness();
    $push->store->queuedSeconds = SCHEDULE_INTERVAL;

    $result = $push->scheduler()->runQueued();

    expect($result->outcome)->toBe(PushOutcome::Sent)
        ->and($push->store->queuedSeconds)->toBeNull()
        ->and($push->store->calls)->toBe(['clearQueued', 'schedule', 'lock', 'unlock'])
    ;
});

it('still runs the queued push when the marker cannot be cleared', function() {
    $push = new ScheduleHarness();
    $push->store->throwing = ['clearQueued'];

    expect($push->scheduler()->runQueued()->outcome)->toBe(PushOutcome::Sent)
        ->and($push->log->warnings)->toBe([['state_not_recorded', []]])
    ;
});

it('names every outcome in one line', function(PushOutcome $outcome) {
    expect((new PushResult($outcome, 401, notDueUntil: 1800000000))->line() !== '')->toBeTrue();
})->with(array_combine(
    array_map(fn (PushOutcome $outcome): string => $outcome->value, PushOutcome::cases()),
    array_map(fn (PushOutcome $outcome): array => [$outcome], PushOutcome::cases()),
));

it('queues one job from a web request when a push is due and the lock is free (CAP-2)', function() {
    $push = new ScheduleHarness();

    $push->trigger()->fire();

    expect($push->queue->pushed)->toBe(1)
        ->and($push->store->calls)->toBe(['schedule', 'isLocked', 'markQueued'])
        ->and($push->store->queuedSeconds)->toBe(SCHEDULE_INTERVAL)
        ->and($push->transport->requests)->toBe([])
        ->and($push->site->updates->calls)->toBe([])
        ->and($push->mutex->calls)->toBe([])
        ->and($push->state->attempts)->toBe([])
        ->and($push->log->warnings)->toBe([])
    ;
});

it('makes one cache read and queues nothing from a web request when no push is due (CAP-2)', function() {
    $push = new ScheduleHarness();
    $push->attemptedAt($push->clock->now - 10);

    $push->trigger()->fire();

    expect($push->queue->pushed)->toBe(0)
        ->and($push->store->calls)->toBe(['schedule'])
    ;
});

it('queues nothing while a push holds the lock or a job is already queued', function(string $state) {
    $push = new ScheduleHarness();

    if ($state === 'locked') {
        $push->store->lock = 'running';
    } else {
        $push->store->queuedSeconds = SCHEDULE_INTERVAL;
    }

    $push->trigger()->fire();
    $push->trigger()->fire();

    expect($push->queue->pushed)->toBe(0);
})->with(['locked', 'queued']);

it('queues one job for many web requests in the same interval', function() {
    $push = new ScheduleHarness();

    foreach (range(1, 5) as $request) {
        $push->trigger()->fire();
    }

    expect($push->queue->pushed)->toBe(1);
});

it('reads no cache when the web trigger is off or invalid', function(bool|string $webTrigger) {
    $push = new ScheduleHarness();
    $push->agent->webTrigger = $webTrigger;

    $push->trigger()->fire();

    expect($push->queue->pushed)->toBe(0)
        ->and($push->store->calls)->toBe([])
        ->and($push->log->warnings)->toBe([])
    ;
})->with(['off' => [false], 'off as a word' => ['false'], 'invalid' => ['sometimes']]);

it('queues with other settings broken, so the job logs them on the back-off schedule', function() {
    $push = new ScheduleHarness();
    $push->agent->privateKey = null;

    $push->trigger()->fire();

    expect($push->queue->pushed)->toBe(1);
});

it('reads only the web trigger and push interval on a web request, never the key or the dashboard URL', function(?string $pushInterval, int $queuedSeconds) {
    $push = new ScheduleHarness();
    $push->agent->privateKey = 'not-a-key';
    $push->agent->dashboardUrl = 'http://not valid';
    $push->agent->pushInterval = $pushInterval;

    $push->trigger()->fire();

    expect($push->queue->pushed)->toBe(1)
        ->and($push->store->queuedSeconds)->toBe($queuedSeconds)
        ->and((string) file_get_contents(dirname(__DIR__) . '/src/services/WebTrigger.php'))->not->toContain('AgentSettings::from(')
    ;
})->with(['set' => ['7200', 7200], 'invalid, so the default' => ['60', SCHEDULE_INTERVAL]]);

it('never throws into the web request and logs one reason when the trigger fails', function(Closure $arrange, array $calls) {
    $push = new ScheduleHarness();
    $arrange($push);

    $push->trigger()->fire();

    expect($push->log->warnings)->toBe([['web_trigger_failed', []]])
        ->and($push->store->calls)->toBe($calls)
    ;
})->with([
    'settings' => [function(ScheduleHarness $push) {
        $push->agent->throwing = ['settings'];
    }, []],
    'cache read' => [function(ScheduleHarness $push) {
        $push->store->throwing = ['schedule'];
    }, ['schedule']],
]);

it('keeps the queued marker when the queue push fails, so it retries and logs once per interval', function() {
    $push = new ScheduleHarness();
    $push->queue->throwing = ['push'];

    foreach (range(1, 5) as $request) {
        $push->trigger()->fire();
    }

    $markerAfterFailure = $push->store->queuedSeconds;
    $push->store->queuedSeconds = null;
    $push->trigger()->fire();

    expect($markerAfterFailure)->toBe(SCHEDULE_INTERVAL)
        ->and($push->queue->pushed)->toBe(0)
        ->and($push->log->warnings)->toBe([['web_trigger_failed', []], ['web_trigger_failed', []]])
    ;
});

it('never queues a second job while one is waiting, even when nothing runs the queue for days', function() {
    $push = new ScheduleHarness();

    foreach (range(1, 30) as $day) {
        $push->trigger()->fire();
        $push->store->queuedSeconds = null;
        $push->clock->now += 86400;
    }

    expect($push->queue->pushed)->toBe(1)
        ->and($push->log->warnings)->toBe([])
    ;
});

it('logs a failed check for a waiting job once and keeps the marker', function() {
    $push = new ScheduleHarness();
    $push->queue->throwing = ['hasWaitingJob'];

    $push->trigger()->fire();
    $push->trigger()->fire();

    expect($push->queue->pushed)->toBe(0)
        ->and($push->store->queuedSeconds)->toBe(SCHEDULE_INTERVAL)
        ->and($push->log->warnings)->toBe([['web_trigger_failed', []]])
    ;
});

it('swallows a log failure in the web trigger rather than reach the visitor', function() {
    $push = new ScheduleHarness();
    $push->agent->throwing = ['settings'];
    $push->log->throwing = ['warning'];

    $push->trigger()->fire();

    expect($push->log->warnings)->toBe([['web_trigger_failed', []]]);
});

it('keeps a claim token and failure count together', function() {
    $claim = new PushClaim('token', 3);

    expect($claim->token)->toBe('token')->and($claim->failures)->toBe(3);
});

it('records each attempt it makes in the history, keeping the accepted report body and nothing for a refusal', function() {
    $push = new ScheduleHarness();

    $push->run(true);
    $push->transport->status = 401;
    $push->run(true);

    expect(array_map(fn (Attempt $attempt): array => [$attempt->at, $attempt->outcome, $attempt->statusCode], $push->state->outcomes))->toBe([
        [$push->clock->now, PushOutcome::Sent, 202],
        [$push->clock->now, PushOutcome::Rejected, 401],
    ])
        ->and($push->state->reports)->toBe([$push->transport->requests[0]['body']])
    ;
});

it('records nothing in the history for a push that was not due or found another running', function() {
    $push = new ScheduleHarness();
    $push->attemptedAt($push->clock->now);

    $push->run();
    $push->mutex->heldElsewhere = true;
    $push->run(true);

    expect($push->state->outcomes)->toBe([]);
});

it('keeps the result and the schedule when the history cannot be written, and logs one reason code', function() {
    $push = new ScheduleHarness();
    $push->state->throwing = ['recordOutcome'];

    $result = $push->run();

    expect($result->outcome)->toBe(PushOutcome::Sent)
        ->and($push->state->successes)->toBe([$push->clock->now])
        ->and($push->reasons())->toBe([PushGate::HISTORY_NOT_RECORDED])
        ->and($push->store->lock)->toBeNull()
    ;
});
