<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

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

    private function timestamp(string $key): ?int
    {
        $value = CraftApplication::current()->getCache()?->get($key);

        return is_int($value) && $value > 0 ? $value : null;
    }
}
