<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use watchkeeperhq\watchkeeper\adapters\GuzzleHttpTransport;

it('reads the dashboard time from an HTTP Date header, and nothing from a missing or malformed one', function(?string $date, ?int $expected) {
    $response = new Response(401, $date === null ? [] : ['Date' => $date]);

    expect(GuzzleHttpTransport::serverTime($response))->toBe($expected);
})->with([
    'GMT date' => ['Sun, 06 Dec 2026 12:00:00 GMT', 1796558400],
    'no header' => [null, null],
    'another format' => ['2026-12-06T12:00:00Z', null],
    'garbage' => ['soon', null],
]);
