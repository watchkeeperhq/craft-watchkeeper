<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

class FixedClock implements ClockInterface
{
    public function __construct(
        public int $now,
    ) {
    }

    public function now(): DateTimeImmutable
    {
        return (new DateTimeImmutable())->setTimestamp($this->now);
    }
}
