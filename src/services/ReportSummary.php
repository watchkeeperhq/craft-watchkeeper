<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Throwable;
use watchkeeperhq\protocol\schema\Environment;
use watchkeeperhq\protocol\schema\LicenceStatus;
use watchkeeperhq\protocol\schema\PackageType;
use watchkeeperhq\protocol\schema\PluginInfo;
use watchkeeperhq\protocol\schema\ReportValidator;
use watchkeeperhq\protocol\schema\UpdatePackage;
use watchkeeperhq\protocol\schema\ValidatedReport;

/**
 * What stands out in a report, in neutral words. The dashboard decides the findings and who is told; this only points
 * at the values a person would look at first, with the same severity marks.
 */
class ReportSummary
{
    public const CRITICAL = 'critical';

    public const HIGH = 'high';

    public const MEDIUM = 'medium';

    public const LOW = 'low';

    private const LICENCE_PROBLEMS = [LicenceStatus::Invalid, LicenceStatus::Mismatched, LicenceStatus::Astray];

    /**
     * @param list<array{severity: string, title: Message, detail: ?Message}> $highlights
     * @param list<Message> $allClear
     */
    private function __construct(
        public readonly array $highlights,
        public readonly array $allClear,
    ) {
    }

    // The body is the agent's own report, built here or kept after the dashboard accepted it, so it is read back with
    // the protocol's rules but without the signed-timestamp window.
    public static function fromBody(string $body): ?self
    {
        try {
            return self::from((new ReportValidator())->rehydrate($body));
        } catch (Throwable) {
            return null;
        }
    }

    public static function from(ValidatedReport $report): self
    {
        $highlights = [];
        $allClear = [];
        $production = $report->craft->environment === Environment::Production;

        foreach ($report->updates->packages as $package) {
            if ($package->critical === true) {
                $highlights[] = self::highlight(self::CRITICAL, self::criticalTitle($package), self::runs($package));
            }
        }

        foreach ($report->plugins as $plugin) {
            if (in_array($plugin->licenceStatus, self::LICENCE_PROBLEMS, true)) {
                $highlights[] = self::highlight(self::HIGH, new Message('The {handle} licence is {status}', ['handle' => $plugin->handle, 'status' => $plugin->licenceStatus->value]), new Message('Craft reports it in Settings, Plugins.'));
            }
        }

        if ($report->config->securityKeySet === false) {
            $highlights[] = self::highlight(self::HIGH, new Message('Craft has no security key'), new Message('Set CRAFT_SECURITY_KEY in the environment.'));
        }

        if ($production && $report->config->devMode === true) {
            $highlights[] = self::highlight(self::HIGH, new Message('Dev mode is on in production'), new Message('Craft shows detailed errors to visitors while it is on.'));
        }

        if ($production && $report->config->allowAdminChanges === true) {
            $highlights[] = self::highlight(self::MEDIUM, new Message('Admin changes are on in production'), new Message('Settings changed here are not in project config.'));
        }

        foreach ($report->updates->packages as $package) {
            if ($package->abandoned === true) {
                $highlights[] = self::highlight(self::MEDIUM, new Message('{name} is abandoned', ['name' => self::packageName($package)]), $package->replacement === null ? null : new Message('Its author suggests {replacement}.', ['replacement' => $package->replacement]));
            }
        }

        if ($report->updates->migrationsPending === true) {
            $highlights[] = self::highlight(self::MEDIUM, new Message('Migrations are waiting to run'), null);
        }

        if ($report->health->pendingProjectConfigChanges === true) {
            $highlights[] = self::highlight(self::MEDIUM, new Message('Project config changes are waiting to be applied'), null);
        }

        if (($report->health->queueFailedJobs ?? 0) > 0) {
            $highlights[] = self::highlight(self::MEDIUM, new Message('Failed queue jobs: {count}', ['count' => (int) $report->health->queueFailedJobs]), null);
        }

        if ($report->craft->maintenanceMode === true) {
            $highlights[] = self::highlight(self::MEDIUM, new Message('The site is in maintenance mode'), null);
        }

        $otherUpdates = ($report->updates->total ?? 0) - count(array_filter($report->updates->packages, fn (UpdatePackage $package): bool => $package->critical === true));

        if ($otherUpdates > 0) {
            $highlights[] = self::highlight(self::LOW, new Message('Updates available: {count}', ['count' => $otherUpdates]), new Message('None is marked critical.'));
        }

        if ($report->updates->checkSucceeded === false) {
            $highlights[] = self::highlight(self::LOW, new Message('The update check did not finish'), new Message('The next report tries again.'));
        }

        if (($report->health->deprecationWarnings ?? 0) > 0) {
            $highlights[] = self::highlight(self::LOW, new Message('Deprecation warnings: {count}', ['count' => (int) $report->health->deprecationWarnings]), new Message('Code that a future Craft version will drop.'));
        }

        $disabled = count(array_filter($report->plugins, fn (PluginInfo $plugin): bool => $plugin->enabled === false));

        if ($disabled > 0) {
            $highlights[] = self::highlight(self::LOW, new Message('Disabled plugins: {count}', ['count' => $disabled]), null);
        }

        if ($production && $report->config->devMode === false) {
            $allClear[] = new Message('Dev mode is off');
        }

        if ($production && $report->config->allowAdminChanges === false) {
            $allClear[] = new Message('Admin changes are off');
        }

        if ($report->health->queueTotalJobs === 0 && $report->health->queueFailedJobs === 0) {
            $allClear[] = new Message('Queue: nothing waiting or failed');
        }

        if ($report->health->pendingProjectConfigChanges === false) {
            $allClear[] = new Message('Project config in sync');
        }

        if ($report->updates->migrationsPending === false) {
            $allClear[] = new Message('No migrations waiting');
        }

        if ($report->updates->checkSucceeded === true && $report->updates->total === 0) {
            $allClear[] = new Message('Everything is up to date');
        }

        if ($report->health->deprecationWarnings === 0) {
            $allClear[] = new Message('No deprecation warnings');
        }

        if ($report->plugins !== [] && $disabled === 0) {
            $allClear[] = new Message('Every plugin is enabled');
        }

        return new self($highlights, $allClear);
    }

    /**
     * @return array{severity: string, title: Message, detail: ?Message}
     */
    private static function highlight(string $severity, Message $title, ?Message $detail): array
    {
        return ['severity' => $severity, 'title' => $title, 'detail' => $detail];
    }

    private static function packageName(UpdatePackage $package): string
    {
        return $package->type === PackageType::Cms ? 'Craft CMS' : $package->handle;
    }

    private static function criticalTitle(UpdatePackage $package): Message
    {
        if ($package->latestVersion === null) {
            return new Message('{name} has a critical update', ['name' => self::packageName($package)]);
        }

        return new Message('{name} {version} is a critical update', ['name' => self::packageName($package), 'version' => $package->latestVersion]);
    }

    private static function runs(UpdatePackage $package): ?Message
    {
        return $package->currentVersion === null ? null : new Message('This site runs {version}.', ['version' => $package->currentVersion]);
    }
}
