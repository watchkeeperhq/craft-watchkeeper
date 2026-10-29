<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface CraftAdapter
{
    public function version(): ?string;

    public function editionHandle(): ?string;

    public function environment(): ?string;

    public function maintenanceMode(): bool;

    public function devMode(): bool;

    public function allowAdminChanges(): bool;

    public function allowUpdates(): bool;

    public function securityKeySet(): bool;

    public function sendPoweredByHeader(): bool;
}
