<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\PushQueue;

/**
 * A queue nothing ever runs: a pushed job keeps waiting.
 */
class FakePushQueue implements PushQueue
{
    use FailsOnDemand;

    public int $pushed = 0;

    public bool $waiting = false;

    public function hasWaitingJob(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->waiting;
    }

    public function push(): void
    {
        $this->guard(__FUNCTION__);
        $this->pushed++;
        $this->waiting = true;
    }
}
