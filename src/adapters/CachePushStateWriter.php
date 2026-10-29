<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use RuntimeException;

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

    private function write(string $key, int $timestamp): void
    {
        $cache = CraftApplication::current()->getCache() ?? throw new RuntimeException('Craft has no cache component.');

        if (! $cache->set($key, $timestamp, self::NEVER_EXPIRES)) {
            throw new RuntimeException('The push state was not saved.');
        }
    }
}
