<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface PushGateStore
{
    public const FAILURES_KEY = 'watchkeeper.failures';

    public const LOCK_KEY = 'watchkeeper.lock';

    public const QUEUED_KEY = 'watchkeeper.queued';

    public function schedule(): PushSchedule;

    public function lock(string $token, int $seconds): bool;

    public function isLocked(): bool;

    public function unlock(string $token): void;

    public function recordFailures(int $failures): void;

    public function markQueued(int $seconds): bool;

    public function clearQueued(): void;
}
