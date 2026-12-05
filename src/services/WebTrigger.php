<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Throwable;
use watchkeeperhq\watchkeeper\adapters\AgentAdapter;
use watchkeeperhq\watchkeeper\adapters\AgentLog;
use watchkeeperhq\watchkeeper\adapters\PushQueue;

class WebTrigger
{
    public const FAILED = 'web_trigger_failed';

    public function __construct(
        private readonly AgentAdapter $agent,
        private readonly PushGate $gate,
        private readonly PushQueue $queue,
        private readonly AgentLog $log,
    ) {
    }

    public function fire(): void
    {
        try {
            $this->queueWhenDue();
        } catch (Throwable) {
            $this->logFailure();
        }
    }

    private function queueWhenDue(): void
    {
        $configured = $this->agent->settings();

        if (AgentSettings::webTriggerFrom($configured) !== true) {
            return;
        }

        if (! $this->gate->mayQueue(AgentSettings::pushIntervalFrom($configured))) {
            return;
        }

        // The queued marker stays when queueing fails, so a broken queue is retried and logged once per interval.
        if ($this->queue->hasWaitingJob()) {
            return;
        }

        $this->queue->push();
    }

    private function logFailure(): void
    {
        try {
            $this->log->warning(self::FAILED);
        } catch (Throwable) {
            // Nothing may reach the visitor's request, not even a log that cannot be written.
        }
    }
}
