<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Psr\Clock\ClockInterface;
use Throwable;
use watchkeeperhq\protocol\contracts\RequestIdGenerator;
use watchkeeperhq\protocol\schema\Limits;
use watchkeeperhq\watchkeeper\adapters\AgentLog;
use watchkeeperhq\watchkeeper\adapters\ClaimMutex;
use watchkeeperhq\watchkeeper\adapters\PushGateStore;
use watchkeeperhq\watchkeeper\adapters\PushSchedule;
use watchkeeperhq\watchkeeper\adapters\PushStateWriter;

class PushGate
{
    public const MAX_WAIT = Limits::MAX_PUSH_INTERVAL;

    public const MAX_FAILURES = 32;

    public const LOCK_GRACE_SECONDS = 60;

    public function __construct(
        private readonly PushGateStore $store,
        private readonly ClaimMutex $mutex,
        private readonly PushStateWriter $state,
        private readonly ClockInterface $clock,
        private readonly RequestIdGenerator $tokens,
        private readonly AgentLog $log,
    ) {
    }

    public static function wait(int $pushInterval, int $failures): int
    {
        if ($failures <= 0) {
            return $pushInterval;
        }

        return min($pushInterval * 2 ** min($failures - 1, self::MAX_FAILURES), self::MAX_WAIT);
    }

    public static function lockSeconds(int $timeout): int
    {
        return 2 * $timeout + self::LOCK_GRACE_SECONDS;
    }

    public function isDue(int $pushInterval): bool
    {
        $dueAt = self::dueAt($this->store->schedule(), $pushInterval);

        return $dueAt === null || $this->clock->now()->getTimestamp() >= $dueAt;
    }

    public function mayQueue(int $pushInterval): bool
    {
        if (! $this->isDue($pushInterval)) {
            return false;
        }

        if ($this->store->isLocked()) {
            return false;
        }

        return $this->store->markQueued($pushInterval);
    }

    public function clearQueued(): void
    {
        $this->store->clearQueued();
    }

    public function claim(int $pushInterval, int $timeout, bool $force): PushClaim|PushResult
    {
        try {
            if (! $this->mutex->acquire()) {
                return new PushResult(PushOutcome::Busy);
            }
        } catch (Throwable) {
            return $this->fail(new PushResult(PushOutcome::StateUnavailable));
        }

        try {
            return $this->claimWhileHeld($pushInterval, $timeout, $force);
        } catch (Throwable) {
            return $this->fail(new PushResult(PushOutcome::StateUnavailable));
        } finally {
            $this->releaseMutex();
        }
    }

    public function finish(PushClaim $claim, PushResult $result): PushResult
    {
        $recorded = $this->record($claim, $result);
        $recorded = $this->unlock($claim->token) && $recorded;

        if ($recorded) {
            return $result;
        }

        if ($result->succeeded()) {
            return $this->fail(new PushResult(PushOutcome::SuccessNotRecorded, $result->statusCode));
        }

        $this->fail(new PushResult(PushOutcome::StateNotRecorded));

        return $result;
    }

    private static function dueAt(PushSchedule $schedule, int $pushInterval): ?int
    {
        return $schedule->lastAttempt === null ? null : $schedule->lastAttempt + self::wait($pushInterval, $schedule->failures);
    }

    private function claimWhileHeld(int $pushInterval, int $timeout, bool $force): PushClaim|PushResult
    {
        $now = $this->clock->now()->getTimestamp();
        $schedule = $this->store->schedule();
        $dueAt = self::dueAt($schedule, $pushInterval);

        if (! $force && $dueAt !== null && $now < $dueAt) {
            return new PushResult(PushOutcome::NotDue, notDueUntil: $dueAt);
        }

        $token = $this->tokens->generate();

        if (! $this->store->lock($token, self::lockSeconds($timeout))) {
            return new PushResult(PushOutcome::Busy);
        }

        try {
            $this->state->recordAttempt($now);
        } catch (Throwable) {
            $this->store->unlock($token);

            return $this->fail(new PushResult(PushOutcome::AttemptNotRecorded));
        }

        return new PushClaim($token, $schedule->failures);
    }

    private function record(PushClaim $claim, PushResult $result): bool
    {
        try {
            if (! $result->succeeded()) {
                $this->store->recordFailures(min($claim->failures + 1, self::MAX_FAILURES));

                return true;
            }

            $this->state->recordSuccess($this->clock->now()->getTimestamp());

            if ($claim->failures > 0) {
                $this->store->recordFailures(0);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    // Under Craft's mutex, so a lock that expired and was taken by another run between the read and the delete is never removed.
    private function unlock(string $token): bool
    {
        try {
            if (! $this->mutex->acquire()) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }

        try {
            $this->store->unlock($token);

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            $this->releaseMutex();
        }
    }

    private function releaseMutex(): void
    {
        try {
            $this->mutex->release();
        } catch (Throwable) {
            $this->fail(new PushResult(PushOutcome::StateNotRecorded));
        }
    }

    private function fail(PushResult $result): PushResult
    {
        try {
            $this->log->warning($result->outcome->value);
        } catch (Throwable) {
            // A log that cannot be written must not turn a reported failure into an escaping exception.
        }

        return $result;
    }
}
