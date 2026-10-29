<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\services\ReportEncoder;

class FixedBodyEncoder extends ReportEncoder
{
    public function __construct(
        private readonly string $body,
    ) {
    }

    public function encode(int $pushInterval, string $agentVersion, int $updateCheckTimeout): string
    {
        return $this->body;
    }
}
