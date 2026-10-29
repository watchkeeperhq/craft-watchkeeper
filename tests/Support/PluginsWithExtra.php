<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use craft\base\PluginInterface;
use craft\services\Plugins;

class PluginsWithExtra extends Plugins
{
    /**
     * @param array<string, array<string, mixed>> $composerInfo extra Composer-installed plugins by handle
     * @param array<string, array<string, mixed>> $storedInfo extra installed plugins by handle
     */
    public function __construct(
        private readonly Plugins $real,
        private readonly array $composerInfo,
        private readonly array $storedInfo = [],
    ) {
        parent::__construct();
    }

    /**
     * @return array<mixed>|null
     */
    public function getComposerPluginInfo(?string $handle = null): ?array
    {
        $all = [...($this->real->getComposerPluginInfo() ?? []), ...$this->composerInfo];

        if ($handle === null) {
            return $all;
        }

        return is_array($all[$handle] ?? null) ? $all[$handle] : null;
    }

    /**
     * @return array<mixed>|null
     */
    public function getStoredPluginInfo(string $handle): ?array
    {
        return $this->storedInfo[$handle] ?? $this->real->getStoredPluginInfo($handle);
    }

    // Loading plugins here would construct second plugin instances and replace each plugin's static instance.
    public function loadPlugins(): void
    {
        $this->real->loadPlugins();
    }

    /**
     * @return array<PluginInterface>
     */
    public function getAllPlugins(): array
    {
        return $this->real->getAllPlugins();
    }

    public function getPlugin(string $handle): ?PluginInterface
    {
        return $this->real->getPlugin($handle);
    }
}
