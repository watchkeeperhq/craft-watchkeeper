<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use RuntimeException;
use yii\caching\CacheInterface;

class CachePushGateStore implements PushGateStore
{
    private const NEVER_EXPIRES = 0;

    public function schedule(): PushSchedule
    {
        $values = $this->cache()->multiGet([PushStateReader::LAST_ATTEMPT_KEY, self::FAILURES_KEY]);
        $lastAttempt = $values[PushStateReader::LAST_ATTEMPT_KEY] ?? null;
        $failures = $values[self::FAILURES_KEY] ?? null;

        return new PushSchedule(
            is_int($lastAttempt) && $lastAttempt > 0 ? $lastAttempt : null,
            is_int($failures) && $failures > 0 ? $failures : 0,
        );
    }

    public function lock(string $token, int $seconds): bool
    {
        return $this->cache()->add(self::LOCK_KEY, $token, $seconds);
    }

    public function isLocked(): bool
    {
        return $this->cache()->get(self::LOCK_KEY) !== false;
    }

    public function unlock(string $token): void
    {
        $cache = $this->cache();

        if ($cache->get(self::LOCK_KEY) === $token) {
            $cache->delete(self::LOCK_KEY);
        }
    }

    public function recordFailures(int $failures): void
    {
        if (! $this->cache()->set(self::FAILURES_KEY, $failures, self::NEVER_EXPIRES)) {
            throw new RuntimeException('The failure count was not saved.');
        }
    }

    public function markQueued(int $seconds): bool
    {
        return $this->cache()->add(self::QUEUED_KEY, true, $seconds);
    }

    public function clearQueued(): void
    {
        $this->cache()->delete(self::QUEUED_KEY);
    }

    private function cache(): CacheInterface
    {
        return CraftApplication::current()->getCache() ?? throw new RuntimeException('Craft has no cache component.');
    }
}
