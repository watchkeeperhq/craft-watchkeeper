<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use watchkeeperhq\protocol\Schema\PackageType;

interface UpdatesAdapter
{
    /**
     * @return list<PackageUpdate>
     */
    public function availableUpdates(): array;

    public function hasCachedUpdateInfo(): bool;

    public function isCritical(PackageType $type, string $handle): bool;

    public function migrationsPending(): bool;
}
