<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface AgentAdapter
{
    public function settings(): ConfiguredSettings;

    public function version(): string;
}
