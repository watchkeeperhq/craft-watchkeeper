<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\PushStateReader;

class FakePushState implements PushStateReader
{
    use FailsOnDemand;

    public function __construct(
        public ?int $lastAttempt = null,
        public ?int $lastSuccess = null,
    ) {
    }

    public function lastAttempt(): ?int
    {
        $this->guard(__FUNCTION__);

        return $this->lastAttempt;
    }

    public function lastSuccess(): ?int
    {
        $this->guard(__FUNCTION__);

        return $this->lastSuccess;
    }
}
