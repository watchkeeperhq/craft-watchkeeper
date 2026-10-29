<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface UpdatesAdapter
{
    public function updateCheck(int $checkTimeoutSeconds): UpdateCheck;

    public function migrationsPending(): bool;
}
