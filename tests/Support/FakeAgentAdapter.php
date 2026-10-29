<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\AgentAdapter;
use watchkeeperhq\watchkeeper\adapters\ConfiguredSettings;

class FakeAgentAdapter implements AgentAdapter
{
    use FailsOnDemand;

    public bool|float|int|string|null $dashboardUrl = null;

    public bool|float|int|string|null $privateKey = null;

    public bool|float|int|string|null $pushInterval = null;

    public bool|float|int|string|null $webTrigger = null;

    public bool|float|int|string|null $timeout = null;

    public string $version = '1.0.0';

    public function settings(): ConfiguredSettings
    {
        $this->guard(__FUNCTION__);

        return new ConfiguredSettings($this->dashboardUrl, $this->privateKey, $this->pushInterval, $this->webTrigger, $this->timeout);
    }

    public function version(): string
    {
        $this->guard(__FUNCTION__);

        return $this->version;
    }
}
