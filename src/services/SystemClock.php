<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use watchkeeperhq\protocol\Contracts\Clock;

class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}
