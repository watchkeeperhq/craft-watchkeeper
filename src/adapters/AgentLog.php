<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface AgentLog
{
    /**
     * @param array<string, int|string> $identifiers
     */
    public function warning(string $reason, array $identifiers = []): void;

    public function writesWarnings(): bool;
}
