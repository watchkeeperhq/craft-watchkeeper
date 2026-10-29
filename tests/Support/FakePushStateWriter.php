<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\PushStateWriter;

class FakePushStateWriter implements PushStateWriter
{
    use FailsOnDemand;

    /** @var list<int> */
    public array $attempts = [];

    /** @var list<int> */
    public array $successes = [];

    public function recordAttempt(int $timestamp): void
    {
        $this->guard(__FUNCTION__);
        $this->attempts[] = $timestamp;
    }

    public function recordSuccess(int $timestamp): void
    {
        $this->guard(__FUNCTION__);
        $this->successes[] = $timestamp;
    }
}
