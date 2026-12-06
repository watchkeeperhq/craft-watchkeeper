<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\OnboardingSources;

class FakeOnboardingSources implements OnboardingSources
{
    /** @var array<string, bool|float|int|string|null> */
    public array $raw = [
        'dashboardUrl' => null,
        'privateKey' => '$WATCHKEEPER_PRIVATE_KEY',
        'pushInterval' => 3600,
        'webTrigger' => true,
        'timeout' => 10,
    ];

    /** @var list<string> */
    public array $overridden = [];

    /** @var array<string, list<string>> */
    public array $errors = [];

    /** @var list<string> */
    public array $environmentNames = ['WATCHKEEPER_PRIVATE_KEY'];

    public ?string $siteName = 'Example site';

    public ?string $siteBaseUrl = 'https://www.example.com/';

    public ?int $sendCooldownStartedAt = null;

    public function rawSettings(): array
    {
        return $this->raw;
    }

    public function overriddenSettings(): array
    {
        return $this->overridden;
    }

    public function errorsFromLastSave(): array
    {
        return $this->errors;
    }

    public function environmentVariableNames(): array
    {
        return $this->environmentNames;
    }

    public function siteName(): ?string
    {
        return $this->siteName;
    }

    public function siteBaseUrl(): ?string
    {
        return $this->siteBaseUrl;
    }

    public function sendCooldownStartedAt(): ?int
    {
        return $this->sendCooldownStartedAt;
    }
}
