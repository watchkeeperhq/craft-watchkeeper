<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

// Craft's default FileCache add() is check-then-write, so the claim needs Craft's mutex to be atomic across processes.
class CraftClaimMutex implements ClaimMutex
{
    public const NAME = 'watchkeeper:push-claim';

    public const TIMEOUT_SECONDS = 2;

    public function acquire(): bool
    {
        return CraftApplication::current()->getMutex()->acquire(self::NAME, self::TIMEOUT_SECONDS);
    }

    public function release(): void
    {
        CraftApplication::current()->getMutex()->release(self::NAME);
    }
}
