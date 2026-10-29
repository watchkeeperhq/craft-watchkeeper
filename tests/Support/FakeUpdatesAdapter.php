<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use RuntimeException;
use watchkeeperhq\protocol\Schema\PackageType;
use watchkeeperhq\watchkeeper\adapters\PackageUpdate;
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

    public function availableUpdates(): array
    {
        $this->calls[] = __FUNCTION__;
        $this->guard(__FUNCTION__);

        return $this->availableUpdates;
    }

    public function hasCachedUpdateInfo(): bool
    {
        $this->calls[] = __FUNCTION__;
        $this->guard(__FUNCTION__);

        return $this->hasCachedUpdateInfo;
    }

    public function isCritical(PackageType $type, string $handle): bool
    {
        $this->guard(__FUNCTION__);

        return $this->critical["{$type->value}:{$handle}"] ?? throw new RuntimeException(self::FAILURE_MESSAGE);
    }

    public function migrationsPending(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->migrationsPending;
    }
}
