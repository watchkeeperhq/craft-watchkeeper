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
            $pushInterval = AgentSettings::from($this->agent->settings())->pushInterval;

            if ($pushInterval instanceof SettingProblem) {
                return new CommandResult(1, ["Cannot build the report: pushInterval is {$pushInterval->value}."]);
            }

            return new CommandResult(0, [$this->encoder->encode($pushInterval, $this->agent->version())]);
        } catch (Throwable) {
            return new CommandResult(1, ['Cannot build the report.']);
        }
    }
}
