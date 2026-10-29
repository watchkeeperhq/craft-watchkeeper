<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface PushQueue
{
    public function hasWaitingJob(): bool;

    public function push(): void;
}
