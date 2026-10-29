<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface ClaimMutex
{
    public function acquire(): bool;

    public function release(): void;
}
