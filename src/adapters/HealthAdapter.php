<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface HealthAdapter
{
    public function queueTotalJobs(): int;

    public function queueFailedJobs(): int;

    public function deprecationWarnings(): int;

    public function pendingProjectConfigChanges(): bool;
}
