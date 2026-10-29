<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\PackageUpdate;
use watchkeeperhq\watchkeeper\adapters\UpdateCheck;
use watchkeeperhq\watchkeeper\adapters\UpdatesAdapter;

class FakeUpdatesAdapter implements UpdatesAdapter
{
    use FailsOnDemand;

    /** @var list<PackageUpdate> */
    public array $availableUpdates = [];

    public bool $hasCachedUpdateInfo = true;

    /** @var array<string, bool> keyed by "type:handle" */
    public array $critical = [];

    public bool $migrationsPending = false;

    /** @var list<string> */
    public array $calls = [];

    /** @var list<int> */
    public array $checkTimeouts = [];

    public function updateCheck(int $checkTimeoutSeconds): UpdateCheck
    {
        $this->calls[] = __FUNCTION__;
        $this->checkTimeouts[] = $checkTimeoutSeconds;
        $this->guard('availableUpdates');
        $this->guard('hasCachedUpdateInfo');

        return new UpdateCheck($this->hasCachedUpdateInfo, array_map(fn (PackageUpdate $update): PackageUpdate => new PackageUpdate(
            $update->type,
            $update->handle,
            $update->packageName,
            $update->releaseVersions,
            $update->status,
            $update->abandoned,
            $update->replacementName,
            $this->critical($update),
        ), $this->availableUpdates));
    }

    public function migrationsPending(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->migrationsPending;
    }

    // A missing entry or a throwing 'isCritical' stands for criticality the adapter could not read.
    private function critical(PackageUpdate $update): ?bool
    {
        if (in_array('isCritical', $this->throwing, true)) {
            return null;
        }

        return $this->critical["{$update->type->value}:{$update->handle}"] ?? null;
    }
}
