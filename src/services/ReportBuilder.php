<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Psr\Clock\ClockInterface;
use Throwable;
use watchkeeperhq\protocol\schema\Edition;
use watchkeeperhq\protocol\schema\LicenceStatus;
use watchkeeperhq\protocol\schema\Limits;
use watchkeeperhq\protocol\schema\PackageType;
use watchkeeperhq\protocol\schema\Patterns;
use watchkeeperhq\protocol\schema\PluginBuilder;
use watchkeeperhq\protocol\schema\PluginInfo;
use watchkeeperhq\protocol\schema\ReportBuilder as ProtocolReport;
use watchkeeperhq\protocol\schema\ReportValidator;
use watchkeeperhq\protocol\schema\UpdatePackage;
use watchkeeperhq\protocol\schema\UpdatePackageBuilder;
use watchkeeperhq\protocol\schema\UpdateStatus;
use watchkeeperhq\watchkeeper\adapters\AgentLog;
use watchkeeperhq\watchkeeper\adapters\CraftAdapter;
use watchkeeperhq\watchkeeper\adapters\HealthAdapter;
use watchkeeperhq\watchkeeper\adapters\InstalledPlugin;
use watchkeeperhq\watchkeeper\adapters\PackageUpdate;
use watchkeeperhq\watchkeeper\adapters\PhpAdapter;
use watchkeeperhq\watchkeeper\adapters\PluginsAdapter;
use watchkeeperhq\watchkeeper\adapters\UpdateCheck;
use watchkeeperhq\watchkeeper\adapters\UpdatesAdapter;

class ReportBuilder
{
    public function __construct(
        private readonly CraftAdapter $craft,
        private readonly PhpAdapter $php,
        private readonly UpdatesAdapter $updates,
        private readonly PluginsAdapter $plugins,
        private readonly HealthAdapter $health,
        private readonly ClockInterface $clock,
        private readonly AgentLog $log,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(int $pushInterval, string $agentVersion, int $updateCheckTimeout): array
    {
        $now = $this->clock->now()->getTimestamp();
        $craftVersion = ProtocolValues::matching($this->probe('craft.version', $this->craft->version(...)), Patterns::VERSION);
        $plugins = $this->plugins();
        $builder = new ProtocolReport(gmdate('Y-m-d\TH:i:s\Z', $now), $agentVersion, $pushInterval);

        $this->addCraft($builder, $craftVersion);
        $this->addPhp($builder);
        $this->addConfig($builder);
        $this->addUpdates($builder, $craftVersion, $plugins, $updateCheckTimeout);
        $builder->plugins($plugins);
        $this->addHealth($builder);

        $report = $builder->build()->toArray();

        (new ReportValidator())->validate(json_encode($report, JSON_THROW_ON_ERROR), $now);

        return $report;
    }

    private function addCraft(ProtocolReport $report, ?string $version): void
    {
        $edition = $this->probe('craft.edition', $this->craft->editionHandle(...));

        $report->craftVersion($version)
            ->craftEdition($edition === null ? null : Edition::tryFrom($edition))
            ->craftEnvironment(ProtocolValues::environment($this->probe('craft.environment', $this->craft->environment(...))))
            ->craftMaintenanceMode($this->probe('craft.maintenanceMode', $this->craft->maintenanceMode(...)))
        ;
    }

    private function addPhp(ProtocolReport $report): void
    {
        $report->phpVersion(ProtocolValues::matching($this->probe('php.version', $this->php->version(...)), Patterns::VERSION))
            ->phpOpcacheEnabled($this->probe('php.opcacheEnabled', $this->php->opcacheEnabled(...)))
            ->phpMemoryLimit(ProtocolValues::matching($this->probe('php.memoryLimit', $this->php->memoryLimit(...)), Patterns::MEMORY_LIMIT))
            ->phpMaxExecutionTime(ProtocolValues::count($this->probe('php.maxExecutionTime', $this->php->maxExecutionTime(...))))
        ;
    }

    private function addConfig(ProtocolReport $report): void
    {
        $report->devMode($this->probe('config.devMode', $this->craft->devMode(...)))
            ->allowAdminChanges($this->probe('config.allowAdminChanges', $this->craft->allowAdminChanges(...)))
            ->allowUpdates($this->probe('config.allowUpdates', $this->craft->allowUpdates(...)))
            ->securityKeySet($this->probe('config.securityKeySet', $this->craft->securityKeySet(...)))
            ->sendPoweredByHeader($this->probe('config.sendPoweredByHeader', $this->craft->sendPoweredByHeader(...)))
        ;
    }

    /**
     * @param list<PluginInfo> $plugins
     */
    private function addUpdates(ProtocolReport $report, ?string $craftVersion, array $plugins, int $updateCheckTimeout): void
    {
        $check = $this->probe('updates.check', fn (): UpdateCheck => $this->updates->updateCheck($updateCheckTimeout));
        $report->migrationsPending($this->probe('updates.migrationsPending', $this->updates->migrationsPending(...)));

        if ($check === null) {
            return;
        }

        if (! $check->succeeded) {
            $report->updateCheckSucceeded(false);

            return;
        }

        $available = $check->packages;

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
            fn (UpdatePackage $package): bool => ProtocolValues::matching($package->handle, Patterns::HANDLE) !== null,
        ));

        $report->updateCheckSucceeded(true)
            ->updatesTotal(count($available))
            ->criticalUpdateAvailable($this->anyCritical($allPackages))
            ->updatePackages(array_slice($packages, 0, Limits::MAX_LIST_COUNT))
        ;
    }

    private function package(PackageUpdate $update, ?string $currentVersion): UpdatePackage
    {
        $status = UpdateStatus::tryFrom($update->status);

        return UpdatePackageBuilder::for($update->type, $update->handle)
            ->packageName(ProtocolValues::matching($update->packageName, Patterns::PACKAGE_NAME))
            ->currentVersion($currentVersion)
            ->latestVersion(ProtocolValues::matching($update->releaseVersions[0] ?? null, Patterns::VERSION))
            ->releasesBehind(ProtocolValues::count(count($update->releaseVersions)))
            ->critical($this->critical($update))
            ->breaking($status === null ? null : $status === UpdateStatus::Breakpoint)
            ->abandoned($update->abandoned)
            ->replacement(ProtocolValues::matching($update->replacementName, Patterns::REPLACEMENT))
            ->status($status)
            ->build()
        ;
    }

    private function critical(PackageUpdate $update): ?bool
    {
        if ($update->critical === null) {
            $this->logFailure('updates.critical');
        }

        return $update->critical;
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
            $this->probe('plugins', $this->plugins->installedPlugins(...)) ?? [],
            fn (InstalledPlugin $plugin): bool => ProtocolValues::matching($plugin->handle, Patterns::HANDLE) !== null,
        ));

        return array_map(
            fn (InstalledPlugin $plugin): PluginInfo => PluginBuilder::for($plugin->handle)
                ->packageName(ProtocolValues::matching($plugin->packageName, Patterns::PACKAGE_NAME))
                ->version(ProtocolValues::matching($plugin->version, Patterns::VERSION))
                ->enabled($plugin->enabled)
                ->licenceStatus($plugin->licenseKeyStatus === null ? null : LicenceStatus::tryFrom($plugin->licenseKeyStatus))
                ->build(),
            array_slice($installed, 0, Limits::MAX_LIST_COUNT),
        );
    }

    private function addHealth(ProtocolReport $report): void
    {
        $report->queueTotalJobs(ProtocolValues::count($this->probe('health.queueTotalJobs', $this->health->queueTotalJobs(...))))
            ->queueFailedJobs(ProtocolValues::count($this->probe('health.queueFailedJobs', $this->health->queueFailedJobs(...))))
            ->deprecationWarnings(ProtocolValues::count($this->probe('health.deprecationWarnings', $this->health->deprecationWarnings(...))))
            ->pendingProjectConfigChanges($this->probe('health.pendingProjectConfigChanges', $this->health->pendingProjectConfigChanges(...)))
        ;
    }

    /**
     * @template T
     *
     * @param callable(): T $probe
     * @return T|null
     */
    private function probe(string $name, callable $probe): mixed
    {
        try {
            return $probe();
        } catch (Throwable) {
            $this->logFailure($name);

            return null;
        }
    }

    private function logFailure(string $probe): void
    {
        try {
            $this->log->warning('probe_failed', ['probe' => $probe]);
        } catch (Throwable) {
            // A log that cannot be written must not fail the report.
        }
    }
}
