<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\InstalledPlugin;
use watchkeeperhq\watchkeeper\adapters\PluginsAdapter;

class FakePluginsAdapter implements PluginsAdapter
{
    use FailsOnDemand;

    /** @var list<InstalledPlugin> */
    public array $installedPlugins = [];

    public function installedPlugins(): array
    {
        $this->guard(__FUNCTION__);

        return $this->installedPlugins;
    }
}
