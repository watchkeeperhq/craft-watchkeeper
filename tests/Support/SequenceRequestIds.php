<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\protocol\Contracts\RequestIdGenerator;

class SequenceRequestIds implements RequestIdGenerator
{
    private int $next = 0;

    public function __construct(
        private readonly int $length = self::LENGTH,
    ) {
    }

    public function generate(): string
    {
        $this->next++;

        return str_pad((string) $this->next, $this->length, "\0", STR_PAD_LEFT);
    }
}
