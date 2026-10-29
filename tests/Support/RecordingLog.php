<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\AgentLog;

class RecordingLog implements AgentLog
{
    use FailsOnDemand;

    /** @var list<array{string, array<string, int|string>}> */
    public array $warnings = [];

    public bool $writing = true;

    public function warning(string $reason, array $identifiers = []): void
    {
        $this->warnings[] = [$reason, $identifiers];
        $this->guard(__FUNCTION__);
    }

    public function writesWarnings(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->writing;
    }
}
