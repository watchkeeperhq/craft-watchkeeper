<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\models\Update;
use craft\models\UpdateRelease;
use craft\models\Updates as UpdatesModel;
use craft\services\Updates;
use RuntimeException;
use watchkeeperhq\protocol\Schema\PackageType;

class RuntimeUpdatesAdapter implements UpdatesAdapter
{
    public function availableUpdates(): array
    {
        $model = $this->model();
        $packages = [];

        if ($model->cms->getHasReleases()) {
            $packages[] = $this->package(PackageType::Cms, 'craft', $model->cms);
        }

        foreach ($model->plugins as $handle => $update) {
            if ($update->getHasReleases()) {
                $packages[] = $this->package(PackageType::Plugin, (string) $handle, $update);
            }
        }

        return $packages;
    }

    public function hasCachedUpdateInfo(): bool
    {
        $entry = CraftApplication::current()->getCache()?->get($this->service()->cacheKey);

        return is_array($entry) && $entry !== [];
    }

    public function isCritical(PackageType $type, string $handle): bool
    {
        $model = $this->model();
        $update = $type === PackageType::Cms ? $model->cms : ($model->plugins[$handle] ?? null);

        return $update?->getHasCritical() ?? throw new RuntimeException('No update for the package.');
    }

    public function migrationsPending(): bool
    {
        return $this->service()->getAreMigrationsPending();
    }

    private function package(PackageType $type, string $handle, Update $update): PackageUpdate
    {
        return new PackageUpdate(
            type: $type,
            handle: $handle,
            packageName: isset($update->packageName) ? $update->packageName : null,
            releaseVersions: array_values(array_map(fn (UpdateRelease $release): string => $release->version, $update->releases)),
            status: $update->status,
            abandoned: $update->abandoned,
            replacementName: $update->replacementName,
        );
    }

    private function model(): UpdatesModel
    {
        return $this->service()->getUpdates();
    }

    private function service(): Updates
    {
        return CraftApplication::current()->getUpdates();
    }
}
