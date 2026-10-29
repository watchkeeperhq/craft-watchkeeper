<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\HealthAdapter;

class FakeHealthAdapter implements HealthAdapter
{
    use FailsOnDemand;

    public int $queueTotalJobs = 0;

    public int $queueFailedJobs = 0;

    public int $deprecationWarnings = 0;

    public bool $pendingProjectConfigChanges = false;

    public function queueTotalJobs(): int
    {
        $this->guard(__FUNCTION__);

        return $this->queueTotalJobs;
    }

    public function queueFailedJobs(): int
    {
        $this->guard(__FUNCTION__);

        return $this->queueFailedJobs;
    }

    public function deprecationWarnings(): int
    {
        $this->guard(__FUNCTION__);

        return $this->deprecationWarnings;
    }

    public function pendingProjectConfigChanges(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->pendingProjectConfigChanges;
    }
}
