<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

class CommandResult
{
    /**
     * @param list<string> $lines
     */
    public function __construct(
        public readonly int $exitCode,
        public readonly array $lines,
    ) {
    }
}
