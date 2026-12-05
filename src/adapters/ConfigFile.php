<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

class ConfigFile
{
    /**
     * @return array<array-key, mixed>
     */
    public static function settings(string $handle): array
    {
        $config = CraftApplication::current()->getConfig()->getConfigFromFile($handle);

        return is_array($config) ? $config : [];
    }

    /**
     * Names of the settings that config files give, which win over saved settings: config/watchkeeper.php and the plugin's
     * entry in config/app.php.
     *
     * @return list<string>
     */
    public static function overriddenNames(string $handle): array
    {
        $plugins = CraftApplication::current()->getPlugins();
        $appConfig = isset($plugins->pluginConfigs[$handle]['settings']) && is_array($plugins->pluginConfigs[$handle]['settings'])
            ? $plugins->pluginConfigs[$handle]['settings']
            : [];

        return array_values(array_unique(array_map(strval(...), [...array_keys(self::settings($handle)), ...array_keys($appConfig)])));
    }
}
