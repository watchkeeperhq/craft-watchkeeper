<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use RuntimeException;
use watchkeeperhq\watchkeeper\services\Attempt;
use yii\caching\CacheInterface;

class CachePushStateWriter implements PushStateWriter
{
    // Zero keeps the entry until the cache is cleared, instead of Craft's default cache duration.
    private const NEVER_EXPIRES = 0;

    public function recordAttempt(int $timestamp): void
    {
        $this->write(PushStateReader::LAST_ATTEMPT_KEY, $timestamp);
    }

    public function recordSuccess(int $timestamp): void
    {
        $this->write(PushStateReader::LAST_SUCCESS_KEY, $timestamp);
    }

    public function recordOutcome(Attempt $attempt, ?string $report): void
    {
        $history = [[$attempt->at, $attempt->outcome->value, $attempt->statusCode]];

        foreach ((new CachePushStateReader())->recentAttempts() as $previous) {
            $history[] = [$previous->at, $previous->outcome->value, $previous->statusCode];
        }

        $this->write(PushStateReader::ATTEMPTS_KEY, array_slice($history, 0, Attempt::KEPT));

        if ($report !== null) {
            $this->write(PushStateReader::LAST_REPORT_KEY, $report);
        }
    }

    /**
     * @param int|string|list<array{int, string, ?int}> $value
     */
    private function write(string $key, int|string|array $value): void
    {
        if (! $this->cache()->set($key, $value, self::NEVER_EXPIRES)) {
            throw new RuntimeException('The push state was not saved.');
        }
    }

    private function cache(): CacheInterface
    {
        return CraftApplication::current()->getCache() ?? throw new RuntimeException('Craft has no cache component.');
    }
}
