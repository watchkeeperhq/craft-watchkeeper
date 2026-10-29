<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Throwable;
use watchkeeperhq\watchkeeper\adapters\AgentAdapter;
use watchkeeperhq\watchkeeper\adapters\AgentLog;

class PushScheduler
{
    public function __construct(
        private readonly AgentAdapter $agent,
        private readonly PushGate $gate,
        private readonly PushClient $client,
        private readonly AgentLog $log,
    ) {
    }

    public function run(bool $force): PushResult
    {
        try {
            $settings = AgentSettings::from($this->agent->settings());
        } catch (Throwable) {
            return $this->fail(new PushResult(PushOutcome::Failed));
        }

        $claim = $this->gate->claim($settings->pushIntervalOrDefault(), $settings->timeoutOrDefault(), $force);

        if ($claim instanceof PushResult) {
            return $claim;
        }

        return $this->gate->finish($claim, $this->client->push());
    }

    public function runQueued(): PushResult
    {
        try {
            $this->gate->clearQueued();
        } catch (Throwable) {
            $this->fail(new PushResult(PushOutcome::StateNotRecorded));
        }

        return $this->run(false);
    }

    private function fail(PushResult $result): PushResult
    {
        try {
            $this->log->warning($result->outcome->value);
        } catch (Throwable) {
            // A log that cannot be written must not turn a reported failure into an escaping exception.
        }

        return $result;
    }
}
