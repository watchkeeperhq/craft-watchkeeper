<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\GuzzleHttpTransport;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\TransportResponse;

/**
 * Routes the https dashboard URL the agent builds to the plain http stub, so the real Guzzle transport is exercised
 * while the https rule stays enforced by the agent.
 */
class LoopbackTransport implements HttpTransport
{
    /** @var list<string> */
    public array $urls = [];

    public function __construct(
        private readonly string $httpsOrigin,
        private readonly string $httpOrigin,
        private readonly HttpTransport $inner = new GuzzleHttpTransport(),
    ) {
    }

    public function post(string $url, array $headers, string $body, int $timeoutSeconds): TransportResponse
    {
        $this->urls[] = $url;
        $routed = str_starts_with($url, $this->httpsOrigin) ? $this->httpOrigin . substr($url, strlen($this->httpsOrigin)) : $url;

        return $this->inner->post($routed, $headers, $body, $timeoutSeconds);
    }
}
