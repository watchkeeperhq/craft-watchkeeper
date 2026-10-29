<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\enums\LicenseKeyStatus;
use craft\helpers\App;
use craft\services\Plugins;

class RuntimePluginsAdapter implements PluginsAdapter
{
    private const LICENCE_CACHE_PREFIX = 'plugin-';

    // Craft's getAllPluginInfo() reads the licence info cache once per plugin, so it is read here once for all of them.
    public function installedPlugins(): array
    {
        $app = CraftApplication::current();
        $service = $app->getPlugins();
        $licences = $app->getCache()?->get(App::CACHE_KEY_LICENSE_INFO);
        $installed = $this->installedComposerInfo($service);
        $plugins = [];

        foreach ($installed as $handle => $info) {
            $plugins[] = new InstalledPlugin(
                handle: $handle,
                packageName: self::string($info['packageName'] ?? null),
                version: self::string($info['version'] ?? null),
                enabled: $service->getPlugin($handle) !== null,
                licenseKeyStatus: self::licenceStatus($licences, $handle),
            );
        }

        return $plugins;
    }

    /**
     * @return array<string, array<array-key, mixed>> sorted by name, as getAllPluginInfo() sorts them
     */
    private function installedComposerInfo(Plugins $service): array
    {
        $installed = [];

        foreach ($service->getComposerPluginInfo() ?? [] as $handle => $info) {
            $handle = (string) $handle;

            if (is_array($info) && $service->getStoredPluginInfo($handle) !== null) {
                $installed[$handle] = $info;
            }
        }

        uasort($installed, fn (array $a, array $b): int => strnatcasecmp(self::string($a['name'] ?? null) ?? '', self::string($b['name'] ?? null) ?? ''));

        return $installed;
    }

    private static function licenceStatus(mixed $licences, string $handle): ?string
    {
        $key = str_starts_with($handle, self::LICENCE_CACHE_PREFIX) ? $handle : self::LICENCE_CACHE_PREFIX . $handle;
        $licence = is_array($licences) ? ($licences[$key] ?? null) : null;

        return self::string((is_array($licence) ? $licence['status'] ?? null : null) ?? LicenseKeyStatus::Unknown->value);
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
