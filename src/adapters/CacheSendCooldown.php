<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use RuntimeException;
use yii\caching\CacheInterface;

/**
 * Send report now runs at most once a minute, so a held key or a script cannot flood the dashboard from the control panel.
 */
class CacheSendCooldown
{
    public const KEY = 'watchkeeper.sendNow';

    public const SECONDS = 60;

    // Cache add only writes when no entry is there, so two requests in the same minute cannot both start a send.
    public function start(int $now): bool
    {
        return $this->cache()->add(self::KEY, $now, self::SECONDS);
    }

    public function startedAt(): ?int
    {
        $startedAt = $this->cache()->get(self::KEY);

        return is_int($startedAt) ? $startedAt : null;
    }

    private function cache(): CacheInterface
    {
        return CraftApplication::current()->getCache() ?? throw new RuntimeException('Craft has no cache component.');
    }
}
