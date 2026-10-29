<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface PluginsAdapter
{
    /**
     * @return list<InstalledPlugin>
     */
    public function installedPlugins(): array;
}
