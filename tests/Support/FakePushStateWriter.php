<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\PushStateWriter;
use watchkeeperhq\watchkeeper\services\Attempt;

class FakePushStateWriter implements PushStateWriter
{
    use FailsOnDemand;

    /** @var list<int> */
    public array $attempts = [];

    /** @var list<int> */
    public array $successes = [];

    /** @var list<Attempt> */
    public array $outcomes = [];

    /** @var list<string> */
    public array $reports = [];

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

    public function recordOutcome(Attempt $attempt, ?string $report): void
    {
        $this->guard(__FUNCTION__);
        $this->outcomes[] = $attempt;

        if ($report !== null) {
            $this->reports[] = $report;
        }
    }
}
