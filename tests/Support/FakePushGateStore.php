<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\PushGateStore;
use watchkeeperhq\watchkeeper\adapters\PushSchedule;

class FakePushGateStore implements PushGateStore
{
    use FailsOnDemand;

    public int $failures = 0;

    public ?string $lock = null;

    public ?int $lockSeconds = null;

    public ?int $queuedSeconds = null;

    /** @var list<string> */
    public array $calls = [];

    public function __construct(
        public readonly FakePushStateWriter $state,
    ) {
    }

    public function schedule(): PushSchedule
    {
        $this->call(__FUNCTION__);

        return new PushSchedule($this->state->attempts === [] ? null : $this->state->attempts[array_key_last($this->state->attempts)], $this->failures);
    }

    public function lock(string $token, int $seconds): bool
    {
        $this->call(__FUNCTION__);

        if ($this->lock !== null) {
            return false;
        }

        $this->lock = $token;
        $this->lockSeconds = $seconds;

        return true;
    }

    public function isLocked(): bool
    {
        $this->call(__FUNCTION__);

        return $this->lock !== null;
    }

    public function unlock(string $token): void
    {
        $this->call(__FUNCTION__);

        if ($this->lock === $token) {
            $this->lock = null;
        }
    }

    public function recordFailures(int $failures): void
    {
        $this->call(__FUNCTION__);
        $this->failures = $failures;
    }

    public function markQueued(int $seconds): bool
    {
        $this->call(__FUNCTION__);

        if ($this->queuedSeconds !== null) {
            return false;
        }

        $this->queuedSeconds = $seconds;

        return true;
    }

    public function clearQueued(): void
    {
        $this->call(__FUNCTION__);
        $this->queuedSeconds = null;
    }

    private function call(string $method): void
    {
        $this->calls[] = $method;
        $this->guard($method);
    }
}
