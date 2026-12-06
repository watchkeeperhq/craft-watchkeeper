<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use RuntimeException;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\TransportResponse;

class RecordingTransport implements HttpTransport
{
    public const FAILURE_MESSAGE = 'cURL error 28 for https://user:secret@dashboard.example.com/base/api/v1/reports?token=query-secret';

    /** @var list<array{url: string, headers: array<string, string>, body: string, timeout: int}> */
    public array $requests = [];

    public function __construct(
        public int $status = 202,
        public bool $failing = false,
        public ?int $serverTime = null,
    ) {
    }

    public function post(string $url, array $headers, string $body, int $timeoutSeconds): TransportResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeoutSeconds];

        if ($this->failing) {
            throw new RuntimeException(self::FAILURE_MESSAGE);
        }

        return new TransportResponse($this->status, $this->serverTime);
    }
}
