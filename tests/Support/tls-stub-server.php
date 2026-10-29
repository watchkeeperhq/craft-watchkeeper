<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\tests\Support\TestServerProcess;

require __DIR__ . '/TestServerProcess.php';

[$portFile, $certificate, $record] = array_map(fn (mixed $argument): string => is_string($argument) ? $argument : '', array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1, 3)) + ['', '', ''];

$server = stream_socket_server(
    'ssl://127.0.0.1:0',
    $errorCode,
    $errorMessage,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $certificate, 'verify_peer' => false]]),
);

if ($server === false) {
    exit(1);
}

TestServerProcess::writePort($portFile, $server);

for ($accepted = 0; $accepted < 1000; $accepted++) {
    $connection = @stream_socket_accept($server, 60);

    if ($connection === false) {
        continue;
    }

    stream_set_timeout($connection, 5);
    $request = '';

    while (! str_contains($request, "\r\n\r\n")) {
        $chunk = fread($connection, 8192);

        if ($chunk === false || $chunk === '') {
            break;
        }

        $request .= $chunk;
    }

    if ($request !== '') {
        file_put_contents($record, strtok($request, "\r\n") . "\n", FILE_APPEND);
        fwrite($connection, "HTTP/1.1 202 Accepted\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    }

    fclose($connection);
}
