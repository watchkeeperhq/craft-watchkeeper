<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

class RuntimePluginsAdapter implements PluginsAdapter
{
    public function installedPlugins(): array
    {
        $plugins = [];

        foreach (CraftApplication::current()->getPlugins()->getAllPluginInfo() as $handle => $info) {
            if (! is_array($info) || ($info['isInstalled'] ?? false) !== true) {
                continue;
            }

            $plugins[] = new InstalledPlugin(
                handle: (string) $handle,
                packageName: self::string($info['packageName'] ?? null),
                version: self::string($info['version'] ?? null),
                enabled: is_bool($info['isEnabled'] ?? null) ? $info['isEnabled'] : null,
                licenseKeyStatus: self::string($info['licenseKeyStatus'] ?? null),
            );
        }

        return $plugins;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
