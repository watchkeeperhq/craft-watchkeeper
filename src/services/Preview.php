<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Throwable;
use watchkeeperhq\watchkeeper\adapters\AgentAdapter;

class Preview
{
    public function __construct(
        private readonly AgentAdapter $agent,
        private readonly ReportEncoder $encoder,
    ) {
    }

    public function run(): CommandResult
    {
        try {
            $settings = AgentSettings::from($this->agent->settings());
            $pushInterval = $settings->pushInterval;

            if ($pushInterval instanceof SettingProblem) {
                return new CommandResult(1, ["Cannot build the report: pushInterval is {$pushInterval->value}."]);
            }

            return new CommandResult(0, [$this->encoder->encode($pushInterval, $this->agent->version(), $this->updateCheckTimeout($settings))]);
        } catch (Throwable) {
            return new CommandResult(1, ['Cannot build the report.']);
        }
    }

    // Preview needs no working timeout setting, but Craft's update check must still be bounded.
    private function updateCheckTimeout(AgentSettings $settings): int
    {
        return $settings->timeout instanceof SettingProblem ? AgentSettings::DEFAULT_TIMEOUT : $settings->timeout;
    }
}
