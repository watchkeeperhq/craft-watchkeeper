<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

class PushSchedule
{
    public function __construct(
        public readonly ?int $lastAttempt,
        public readonly int $failures,
    ) {
    }
}
