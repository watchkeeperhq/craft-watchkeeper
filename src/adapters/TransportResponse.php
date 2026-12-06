<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

/**
 * What the agent reads from the dashboard's answer: the status, and the time in its Date header, which tells a
 * rejected request with a skewed clock apart from an unknown key. The body is never read.
 */
class TransportResponse
{
    public function __construct(
        public readonly int $statusCode,
        public readonly ?int $serverTime = null,
    ) {
    }
}
