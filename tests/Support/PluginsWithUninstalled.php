<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use craft\services\Plugins;

class PluginsWithUninstalled extends Plugins
{
    public function __construct(
        private readonly Plugins $installed,
    ) {
        parent::__construct();
    }

    /**
     * @return array<mixed>
     */
    public function getAllPluginInfo(): array
    {
        return [
            ...$this->installed->getAllPluginInfo(),
            'uninstalled' => ['packageName' => 'vendor/uninstalled', 'version' => '1.0.0', 'isInstalled' => false, 'isEnabled' => false],
        ];
    }
}
