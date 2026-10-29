<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\CraftAdapter;

class FakeCraftAdapter implements CraftAdapter
{
    use FailsOnDemand;

    public ?string $version = '5.11.5.1';

    public ?string $editionHandle = 'pro';

    public ?string $environment = 'production';

    public bool $maintenanceMode = false;

    public bool $devMode = false;

    public bool $allowAdminChanges = false;

    public bool $allowUpdates = false;

    public bool $securityKeySet = true;

    public bool $sendPoweredByHeader = false;

    public function version(): ?string
    {
        $this->guard(__FUNCTION__);

        return $this->version;
    }

    public function editionHandle(): ?string
    {
        $this->guard(__FUNCTION__);

        return $this->editionHandle;
    }

    public function environment(): ?string
    {
        $this->guard(__FUNCTION__);

        return $this->environment;
    }

    public function maintenanceMode(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->maintenanceMode;
    }

    public function devMode(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->devMode;
    }

    public function allowAdminChanges(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->allowAdminChanges;
    }

    public function allowUpdates(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->allowUpdates;
    }

    public function securityKeySet(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->securityKeySet;
    }

    public function sendPoweredByHeader(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->sendPoweredByHeader;
    }
}
