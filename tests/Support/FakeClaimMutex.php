<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\ClaimMutex;

class FakeClaimMutex implements ClaimMutex
{
    use FailsOnDemand;

    public bool $held = false;

    public bool $heldElsewhere = false;

    /** @var list<string> */
    public array $calls = [];

    /** @var list<bool|string> answers for the next acquire() calls: true, false or 'throw' */
    public array $answers = [];

    public function acquire(): bool
    {
        $this->calls[] = __FUNCTION__;
        $this->guard(__FUNCTION__);
        $answer = array_shift($this->answers);

        if ($answer === 'throw') {
            throw new \RuntimeException(self::FAILURE_MESSAGE);
        }

        if ($answer === false) {
            return false;
        }

        if ($this->heldElsewhere) {
            return false;
        }

        $this->held = true;

        return true;
    }

    public function release(): void
    {
        $this->calls[] = __FUNCTION__;
        $this->held = false;
        $this->guard(__FUNCTION__);
    }
}
