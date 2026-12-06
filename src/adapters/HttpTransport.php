<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use SensitiveParameter;

interface HttpTransport
{
    /**
     * Returns the response status and Date header only; throws when no response arrives.
     *
     * @param array<string, string> $headers
     */
    public function post(#[SensitiveParameter] string $url, array $headers, string $body, int $timeoutSeconds): TransportResponse;
}
