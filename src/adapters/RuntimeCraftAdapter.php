<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\config\GeneralConfig;

class RuntimeCraftAdapter implements CraftAdapter
{
    public function version(): ?string
    {
        return CraftApplication::current()->getVersion();
    }

    public function editionHandle(): ?string
    {
        return CraftApplication::current()->edition->handle();
    }

    public function environment(): ?string
    {
        return CraftApplication::current()->env;
    }

    public function maintenanceMode(): bool
    {
        return CraftApplication::current()->getIsInMaintenanceMode();
    }

    public function devMode(): bool
    {
        return $this->generalConfig()->devMode;
    }

    public function allowAdminChanges(): bool
    {
        return $this->generalConfig()->allowAdminChanges;
    }

    public function allowUpdates(): bool
    {
        return $this->generalConfig()->allowUpdates;
    }

    public function securityKeySet(): bool
    {
        return $this->generalConfig()->securityKey !== '';
    }

    public function sendPoweredByHeader(): bool
    {
        return $this->generalConfig()->sendPoweredByHeader;
    }

    private function generalConfig(): GeneralConfig
    {
        return CraftApplication::current()->getConfig()->getGeneral();
    }
}
