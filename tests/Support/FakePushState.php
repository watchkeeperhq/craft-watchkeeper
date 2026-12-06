<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\services\Attempt;

class FakePushState implements PushStateReader
{
    use FailsOnDemand;

    public function __construct(
        public ?int $lastAttempt = null,
        public ?int $lastSuccess = null,
        public int $failures = 0,
        /** @var list<Attempt> */
        public array $attempts = [],
        public ?string $lastReport = null,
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

    public function failures(): int
    {
        $this->guard(__FUNCTION__);

        return $this->failures;
    }

    public function recentAttempts(): array
    {
        $this->guard(__FUNCTION__);

        return $this->attempts;
    }

    public function lastReport(): ?string
    {
        $this->guard(__FUNCTION__);

        return $this->lastReport;
    }
}
