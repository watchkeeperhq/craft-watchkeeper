<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use RuntimeException;
use watchkeeperhq\protocol\Schema\PackageType;
use watchkeeperhq\watchkeeper\adapters\InstalledPlugin;
use watchkeeperhq\watchkeeper\adapters\PackageUpdate;
use watchkeeperhq\watchkeeper\services\ReportBuilder;

class FakeSite
{
    public FakeCraftAdapter $craft;

    public FakePhpAdapter $php;

    public FakeUpdatesAdapter $updates;

    public FakePluginsAdapter $plugins;

    public FakeHealthAdapter $health;

    public FixedClock $clock;

    public RecordingLog $log;

    public int $updateCheckTimeout = 10;

    /** @var array<mixed> */
    private array $report;

    /**
     * @param array<mixed> $report
     */
    private function __construct(array $report)
    {
        $this->report = $report;
        $this->craft = new FakeCraftAdapter();
        $this->php = new FakePhpAdapter();
        $this->updates = new FakeUpdatesAdapter();
        $this->plugins = new FakePluginsAdapter();
        $this->health = new FakeHealthAdapter();
        $this->log = new RecordingLog();
        $this->clock = new FixedClock(strtotime($this->string('generatedAt')) ?: throw new RuntimeException('Bad generatedAt.'));
    }

    public static function fromFixture(string $name): self
    {
        $site = new self(Fixtures::report($name));
        $site->seedCraft();
        $site->seedPhp();
        $site->seedUpdates();
        $site->seedPlugins();
        $site->seedHealth();

        return $site;
    }

    public function builder(): ReportBuilder
    {
        return new ReportBuilder($this->craft, $this->php, $this->updates, $this->plugins, $this->health, $this->clock, $this->log);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        return $this->builder()->build($this->int('pushInterval') ?? 3600, $this->string('agentVersion'), $this->updateCheckTimeout);
    }

    private function seedCraft(): void
    {
        $craft = $this->craft;
        $craft->version = $this->seed($craft, 'version', 'craft.version', $this->nullableString(...)) ?? $craft->version;
        $craft->editionHandle = $this->seed($craft, 'editionHandle', 'craft.edition', $this->nullableString(...)) ?? $craft->editionHandle;
        $craft->environment = $this->seed($craft, 'environment', 'craft.environment', $this->nullableString(...)) ?? $craft->environment;
        $craft->maintenanceMode = $this->seed($craft, 'maintenanceMode', 'craft.maintenanceMode', $this->bool(...)) ?? false;
        $craft->devMode = $this->seed($craft, 'devMode', 'config.devMode', $this->bool(...)) ?? false;
        $craft->allowAdminChanges = $this->seed($craft, 'allowAdminChanges', 'config.allowAdminChanges', $this->bool(...)) ?? false;
        $craft->allowUpdates = $this->seed($craft, 'allowUpdates', 'config.allowUpdates', $this->bool(...)) ?? false;
        $craft->securityKeySet = $this->seed($craft, 'securityKeySet', 'config.securityKeySet', $this->bool(...)) ?? false;
        $craft->sendPoweredByHeader = $this->seed($craft, 'sendPoweredByHeader', 'config.sendPoweredByHeader', $this->bool(...)) ?? false;
    }

    private function seedPhp(): void
    {
        $php = $this->php;
        $php->version = $this->seed($php, 'version', 'php.version', $this->nullableString(...)) ?? $php->version;
        $php->opcacheEnabled = $this->seed($php, 'opcacheEnabled', 'php.opcacheEnabled', $this->bool(...)) ?? false;
        $php->memoryLimit = $this->seed($php, 'memoryLimit', 'php.memoryLimit', $this->nullableString(...)) ?? $php->memoryLimit;
        $php->maxExecutionTime = $this->seed($php, 'maxExecutionTime', 'php.maxExecutionTime', $this->int(...));
    }

    private function seedUpdates(): void
    {
        $updates = $this->updates;
        $updates->hasCachedUpdateInfo = $this->seed($updates, 'hasCachedUpdateInfo', 'updates.checkSucceeded', $this->bool(...)) ?? false;
        $updates->migrationsPending = $this->seed($updates, 'migrationsPending', 'updates.migrationsPending', $this->bool(...)) ?? false;

        foreach ($this->list('updates.packages') as $index => $package) {
            $path = "updates.packages.{$index}";
            $type = PackageType::from($this->string("{$path}.type"));
            $handle = $this->string("{$path}.handle");
            $latest = $this->string("{$path}.latestVersion");
            $behind = $this->int("{$path}.releasesBehind") ?? 0;

            $updates->availableUpdates[] = new PackageUpdate(
                type: $type,
                handle: $handle,
                packageName: $this->nullableString("{$path}.packageName"),
                releaseVersions: [$latest, ...array_map(fn (int $older): string => "0.0.{$older}", $behind > 1 ? range(1, $behind - 1) : [])],
                status: $this->string("{$path}.status"),
                abandoned: $this->bool("{$path}.abandoned") ?? false,
                replacementName: $this->nullableString("{$path}.replacement"),
            );
            $updates->critical["{$type->value}:{$handle}"] = $this->bool("{$path}.critical") ?? false;
        }
    }

    private function seedPlugins(): void
    {
        foreach ($this->list('plugins') as $index => $plugin) {
            $path = "plugins.{$index}";

            $this->plugins->installedPlugins[] = new InstalledPlugin(
                handle: $this->string("{$path}.handle"),
                packageName: $this->nullableString("{$path}.packageName"),
                version: $this->nullableString("{$path}.version"),
                enabled: $this->bool("{$path}.enabled"),
                licenseKeyStatus: $this->nullableString("{$path}.licenceStatus"),
            );
        }
    }

    private function seedHealth(): void
    {
        $health = $this->health;
        $health->queueTotalJobs = $this->seed($health, 'queueTotalJobs', 'health.queueTotalJobs', $this->int(...)) ?? 0;
        $health->queueFailedJobs = $this->seed($health, 'queueFailedJobs', 'health.queueFailedJobs', $this->int(...)) ?? 0;
        $health->deprecationWarnings = $this->seed($health, 'deprecationWarnings', 'health.deprecationWarnings', $this->int(...)) ?? 0;
        $health->pendingProjectConfigChanges = $this->seed($health, 'pendingProjectConfigChanges', 'health.pendingProjectConfigChanges', $this->bool(...)) ?? false;
    }

    /**
     * A null fixture value is reproduced by making the probe throw.
     *
     * @template T
     *
     * @param FakeCraftAdapter|FakePhpAdapter|FakeUpdatesAdapter|FakeHealthAdapter $fake
     * @param callable(string): (T|null) $read
     * @return T|null
     */
    private function seed(object $fake, string $method, string $path, callable $read): mixed
    {
        $value = $read($path);

        if ($value === null) {
            $fake->throwing[] = $method;
        }

        return $value;
    }

    /**
     * @return array<int, mixed>
     */
    private function list(string $path): array
    {
        $value = Fixtures::get($this->report, $path);

        return is_array($value) && array_is_list($value) ? $value : throw new RuntimeException("{$path} is not a list.");
    }

    private function string(string $path): string
    {
        return $this->nullableString($path) ?? throw new RuntimeException("{$path} is not a string.");
    }

    private function nullableString(string $path): ?string
    {
        $value = Fixtures::get($this->report, $path);

        return is_string($value) ? $value : null;
    }

    private function bool(string $path): ?bool
    {
        $value = Fixtures::get($this->report, $path);

        return is_bool($value) ? $value : null;
    }

    private function int(string $path): ?int
    {
        $value = Fixtures::get($this->report, $path);

        return is_int($value) ? $value : null;
    }
}
