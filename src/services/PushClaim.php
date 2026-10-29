<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

class PushClaim
{
    public function __construct(
        public readonly string $token,
        public readonly int $failures,
    ) {
    }
}
