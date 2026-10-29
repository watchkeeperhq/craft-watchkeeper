<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\models\Update;
use craft\models\UpdateRelease;
use craft\models\Updates as UpdatesModel;
use craft\services\Updates;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use ReflectionClass;
use ReflectionProperty;
use Throwable;
use watchkeeperhq\protocol\Schema\PackageType;

class RuntimeUpdatesAdapter implements UpdatesAdapter
{
    // One cache read gives both the outcome and the packages, so an entry that changes mid-build cannot mix two checks.
    public function updateCheck(int $checkTimeoutSeconds): UpdateCheck
    {
        $entry = $this->cacheEntry();

        if ($entry === false) {
            $this->checkForUpdates($checkTimeoutSeconds);
            $entry = $this->cacheEntry();
        }

        return new UpdateCheck(is_array($entry) && $entry !== [], $this->packages(self::modelFrom($entry)));
    }

    public function migrationsPending(): bool
    {
        return $this->service()->getAreMigrationsPending();
    }

    /**
     * @return list<PackageUpdate>
     */
    private function packages(UpdatesModel $model): array
    {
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
            critical: self::critical($update),
        );
    }

    // Each release's isCritical() fires Craft's EVENT_IS_CRITICAL, so a site's listener can still overrule it.
    private static function critical(Update $update): ?bool
    {
        try {
            return $update->getHasCritical();
        } catch (Throwable) {
            return null;
        }
    }

    // Craft's own update check has only a 15 s connect timeout, so a server that accepts and never answers would hang the report.
    private function checkForUpdates(int $timeoutSeconds): void
    {
        $api = CraftApplication::current()->getApi();
        $client = $api->client;
        $config = $client->getConfig();
        // The site's client is copied, not rebuilt, so a custom handler or middleware from config/app.php still applies.
        $api->client = new Client([
            ...(is_array($config) ? $config : []),
            RequestOptions::CONNECT_TIMEOUT => $timeoutSeconds,
            RequestOptions::TIMEOUT => $timeoutSeconds,
        ]);

        try {
            // Refresh, because a long-running process would otherwise get Craft's memoised model after the entry expired.
            $this->service()->getUpdates(true);
        } finally {
            $api->client = $client;
        }
    }

    // The entry is read on every build, not Craft's memoised model, so a long-running process sees later checks.
    private function cacheEntry(): mixed
    {
        return CraftApplication::current()->getCache()?->get($this->service()->cacheKey) ?? false;
    }

    // Unknown keys, such as one added by a newer Craft, would make Craft's models throw, so only the keys they declare are kept.
    private static function modelFrom(mixed $entry): UpdatesModel
    {
        $entry = is_array($entry) ? $entry : [];
        $plugins = is_array($entry['plugins'] ?? null) ? $entry['plugins'] : [];

        return new UpdatesModel([
            'cms' => self::updateConfig($entry['cms'] ?? []),
            'plugins' => array_map(self::updateConfig(...), $plugins),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function updateConfig(mixed $update): array
    {
        $config = self::declared(Update::class, $update);

        if (is_array($config['releases'] ?? null)) {
            $config['releases'] = array_map(fn (mixed $release): array => self::declared(UpdateRelease::class, $release), $config['releases']);
        }

        return $config;
    }

    /**
     * @param class-string $class
     * @return array<string, mixed>
     */
    private static function declared(string $class, mixed $config): array
    {
        if (! is_array($config)) {
            return [];
        }

        $names = [];

        foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic() && $property->getDeclaringClass()->getName() === $class) {
                $names[$property->getName()] = true;
            }
        }

        $declared = [];

        foreach ($config as $key => $value) {
            if (is_string($key) && isset($names[$key])) {
                $declared[$key] = $value;
            }
        }

        return $declared;
    }

    private function service(): Updates
    {
        return CraftApplication::current()->getUpdates();
    }
}
