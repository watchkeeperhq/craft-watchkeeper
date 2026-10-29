<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\tests\Support\TestServerProcess;

require __DIR__ . '/TestServerProcess.php';

[$portFile, $record, $holdSeconds] = array_map(fn (mixed $argument): string => is_string($argument) ? $argument : '', array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1, 3)) + ['', '', ''];

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

if ($server === false) {
    exit(1);
}

TestServerProcess::writePort($portFile, $server);
$held = [];
$deadline = microtime(true) + (int) $holdSeconds;

// Connections are accepted and never answered; closing them at the deadline turns an unbounded client into a slow failure, not a hang.
while (microtime(true) < $deadline) {
    $connection = @stream_socket_accept($server, 0.2);

    if ($connection !== false) {
        $held[] = $connection;
        file_put_contents($record, "accepted\n", FILE_APPEND);
    }
}
