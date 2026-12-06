<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use watchkeeperhq\watchkeeper\services\Attempt;
use watchkeeperhq\watchkeeper\services\PushOutcome;

class CachePushStateReader implements PushStateReader
{
    public function lastAttempt(): ?int
    {
        return $this->timestamp(self::LAST_ATTEMPT_KEY);
    }

    public function lastSuccess(): ?int
    {
        return $this->timestamp(self::LAST_SUCCESS_KEY);
    }

    public function failures(): int
    {
        $failures = $this->read(PushGateStore::FAILURES_KEY);

        return is_int($failures) && $failures > 0 ? $failures : 0;
    }

    public function recentAttempts(): array
    {
        $stored = $this->read(self::ATTEMPTS_KEY);
        $attempts = [];

        foreach (is_array($stored) ? $stored : [] as $entry) {
            $attempt = self::attempt($entry);

            if ($attempt !== null) {
                $attempts[] = $attempt;
            }
        }

        return array_slice($attempts, 0, Attempt::KEPT);
    }

    public function lastReport(): ?string
    {
        $report = $this->read(self::LAST_REPORT_KEY);

        return is_string($report) && $report !== '' ? $report : null;
    }

    // A cache entry is only trusted in the shape the writer stores, so a stale or foreign value is skipped.
    public static function attempt(mixed $entry): ?Attempt
    {
        if (! is_array($entry) || ! is_int($entry[0] ?? null) || ! is_string($entry[1] ?? null)) {
            return null;
        }

        $outcome = PushOutcome::tryFrom($entry[1]);
        $status = $entry[2] ?? null;

        return $outcome === null || $entry[0] <= 0 ? null : new Attempt($entry[0], $outcome, is_int($status) ? $status : null);
    }

    private function timestamp(string $key): ?int
    {
        $value = $this->read($key);

        return is_int($value) && $value > 0 ? $value : null;
    }

    private function read(string $key): mixed
    {
        return CraftApplication::current()->getCache()?->get($key);
    }
}
