<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\protocol\Contracts\Clock;

class FixedClock implements Clock
{
    public function __construct(
        public int $now,
    ) {
    }

    public function now(): int
    {
        return $this->now;
    }
}
