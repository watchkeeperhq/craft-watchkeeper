<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Throwable;
use watchkeeperhq\protocol\Contracts\Clock;
use watchkeeperhq\protocol\Schema\ConfigInfo;
use watchkeeperhq\protocol\Schema\CraftInfo;
use watchkeeperhq\protocol\Schema\Edition;
use watchkeeperhq\protocol\Schema\HealthInfo;
use watchkeeperhq\protocol\Schema\LicenceStatus;
use watchkeeperhq\protocol\Schema\PackageType;
use watchkeeperhq\protocol\Schema\PhpInfo;
use watchkeeperhq\protocol\Schema\PluginInfo;
use watchkeeperhq\protocol\Schema\ReportValidator;
use watchkeeperhq\protocol\Schema\UpdatePackage;
use watchkeeperhq\protocol\Schema\UpdatesInfo;
use watchkeeperhq\protocol\Schema\UpdateStatus;
use watchkeeperhq\protocol\Schema\ValidatedReport;
use watchkeeperhq\watchkeeper\adapters\CraftAdapter;
use watchkeeperhq\watchkeeper\adapters\HealthAdapter;
use watchkeeperhq\watchkeeper\adapters\InstalledPlugin;
use watchkeeperhq\watchkeeper\adapters\PackageUpdate;
use watchkeeperhq\watchkeeper\adapters\PhpAdapter;
use watchkeeperhq\watchkeeper\adapters\PluginsAdapter;
use watchkeeperhq\watchkeeper\adapters\UpdatesAdapter;

class ReportBuilder
{
    public function __construct(
        private readonly CraftAdapter $craft,
        private readonly PhpAdapter $php,
        private readonly UpdatesAdapter $updates,
        private readonly PluginsAdapter $plugins,
        private readonly HealthAdapter $health,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(int $pushInterval, string $agentVersion): array
    {
        $now = $this->clock->now();
        $craftVersion = ProtocolValues::matching($this->probe($this->craft->version(...)), ProtocolValues::VERSION);
        $plugins = $this->plugins();

        $report = (new ValidatedReport(
            generatedAt: gmdate('Y-m-d\TH:i:s\Z', $now),
            agentVersion: $agentVersion,
            pushInterval: $pushInterval,
            craft: $this->craftInfo($craftVersion),
            php: $this->phpInfo(),
            config: $this->configInfo(),
            updates: $this->updatesInfo($craftVersion, $plugins),
            plugins: $plugins,
            health: $this->healthInfo(),
        ))->toArray();

        (new ReportValidator())->validate(json_encode($report, JSON_THROW_ON_ERROR), $now);

        return $report;
    }

    private function craftInfo(?string $version): CraftInfo
    {
        $edition = $this->probe($this->craft->editionHandle(...));

        return new CraftInfo(
            version: $version,
            edition: $edition === null ? null : Edition::tryFrom($edition),
            environment: ProtocolValues::environment($this->probe($this->craft->environment(...))),
            maintenanceMode: $this->probe($this->craft->maintenanceMode(...)),
        );
    }

    private function phpInfo(): PhpInfo
    {
        return new PhpInfo(
            version: ProtocolValues::matching($this->probe($this->php->version(...)), ProtocolValues::VERSION),
            opcacheEnabled: $this->probe($this->php->opcacheEnabled(...)),
            memoryLimit: ProtocolValues::matching($this->probe($this->php->memoryLimit(...)), ProtocolValues::MEMORY_LIMIT),
            maxExecutionTime: ProtocolValues::count($this->probe($this->php->maxExecutionTime(...))),
        );
    }

    private function configInfo(): ConfigInfo
    {
        return new ConfigInfo(
            devMode: $this->probe($this->craft->devMode(...)),
            allowAdminChanges: $this->probe($this->craft->allowAdminChanges(...)),
            allowUpdates: $this->probe($this->craft->allowUpdates(...)),
            securityKeySet: $this->probe($this->craft->securityKeySet(...)),
            sendPoweredByHeader: $this->probe($this->craft->sendPoweredByHeader(...)),
        );
    }

    /**
     * @param list<PluginInfo> $plugins
     */
    private function updatesInfo(?string $craftVersion, array $plugins): UpdatesInfo
    {
        // Fetching the updates first lets Craft fill its cache, so the cache entry read next reflects this check.
        $available = $this->probe($this->updates->availableUpdates(...));
        $checkSucceeded = $this->probe($this->updates->hasCachedUpdateInfo(...));
        $migrationsPending = $this->probe($this->updates->migrationsPending(...));

        if ($available === null || $checkSucceeded === false) {
            return new UpdatesInfo($checkSucceeded, null, null, $migrationsPending, []);
        }

        $currentVersions = [PackageType::Cms->value . ':craft' => $craftVersion];

        foreach ($plugins as $plugin) {
            $currentVersions[PackageType::Plugin->value . ':' . $plugin->handle] = $plugin->version;
        }

        $allPackages = array_map(
            fn (PackageUpdate $update): UpdatePackage => $this->package($update, $currentVersions[$update->type->value . ':' . $update->handle] ?? null),
            $available,
        );
        $packages = array_values(array_filter(
            $allPackages,
            fn (UpdatePackage $package): bool => ProtocolValues::matching($package->handle, ProtocolValues::HANDLE) !== null,
        ));

        return new UpdatesInfo(
            checkSucceeded: $checkSucceeded,
            total: count($available),
            criticalAvailable: $this->anyCritical($allPackages),
            migrationsPending: $migrationsPending,
            packages: array_slice($packages, 0, ProtocolValues::MAX_LIST_COUNT),
        );
    }

    private function package(PackageUpdate $update, ?string $currentVersion): UpdatePackage
    {
        return new UpdatePackage(
            type: $update->type,
            handle: $update->handle,
            packageName: ProtocolValues::matching($update->packageName, ProtocolValues::PACKAGE_NAME),
            currentVersion: $currentVersion,
            latestVersion: ProtocolValues::matching($update->releaseVersions[0] ?? null, ProtocolValues::VERSION),
            releasesBehind: ProtocolValues::count(count($update->releaseVersions)),
            critical: $this->probe(fn (): bool => $this->updates->isCritical($update->type, $update->handle)),
            breaking: $update->status === UpdateStatus::Breakpoint->value,
            abandoned: $update->abandoned,
            replacement: ProtocolValues::matching($update->replacementName, ProtocolValues::REPLACEMENT),
            status: UpdateStatus::tryFrom($update->status),
        );
    }

    /**
     * @param list<UpdatePackage> $packages
     */
    private function anyCritical(array $packages): ?bool
    {
        $critical = array_map(fn (UpdatePackage $package): ?bool => $package->critical, $packages);

        if (in_array(true, $critical, true)) {
            return true;
        }

        return in_array(null, $critical, true) ? null : false;
    }

    /**
     * @return list<PluginInfo>
     */
    private function plugins(): array
    {
        $installed = array_values(array_filter(
            $this->probe($this->plugins->installedPlugins(...)) ?? [],
            fn (InstalledPlugin $plugin): bool => ProtocolValues::matching($plugin->handle, ProtocolValues::HANDLE) !== null,
        ));

        return array_map(
            fn (InstalledPlugin $plugin): PluginInfo => new PluginInfo(
                handle: $plugin->handle,
                packageName: ProtocolValues::matching($plugin->packageName, ProtocolValues::PACKAGE_NAME),
                version: ProtocolValues::matching($plugin->version, ProtocolValues::VERSION),
                enabled: $plugin->enabled,
                licenceStatus: $plugin->licenseKeyStatus === null ? null : LicenceStatus::tryFrom($plugin->licenseKeyStatus),
            ),
            array_slice($installed, 0, ProtocolValues::MAX_LIST_COUNT),
        );
    }

    private function healthInfo(): HealthInfo
    {
        return new HealthInfo(
            queueTotalJobs: ProtocolValues::count($this->probe($this->health->queueTotalJobs(...))),
            queueFailedJobs: ProtocolValues::count($this->probe($this->health->queueFailedJobs(...))),
            deprecationWarnings: ProtocolValues::count($this->probe($this->health->deprecationWarnings(...))),
            pendingProjectConfigChanges: $this->probe($this->health->pendingProjectConfigChanges(...)),
        );
    }

    /**
     * @template T
     *
     * @param callable(): T $probe
     * @return T|null
     */
    private function probe(callable $probe): mixed
    {
        try {
            return $probe();
        } catch (Throwable) {
            return null;
        }
    }
}
