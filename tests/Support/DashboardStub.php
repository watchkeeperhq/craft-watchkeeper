<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use RuntimeException;

class DashboardStub
{
    private const READY_TIMEOUT_SECONDS = 10;

    /**
     * @param resource $process
     */
    private function __construct(
        public readonly int $port,
        private readonly string $directory,
        private $process,
    ) {
    }

    public static function start(): self
    {
        $port = self::freePort();
        $directory = sys_get_temp_dir() . '/watchkeeper-stub-' . bin2hex(random_bytes(8));

        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Cannot create the stub directory.');
        }

        $process = proc_open(
            [PHP_BINARY, '-d', 'pcov.enabled=0', '-S', "127.0.0.1:{$port}", __DIR__ . '/dashboard-stub-router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [...getenv(), 'WATCHKEEPER_STUB_DIRECTORY' => $directory],
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start the dashboard stub.');
        }

        $stub = new self($port, $directory, $process);
        $stub->respond(202);

        if (! self::waitForPort($port)) {
            $stub->stop();

            throw new RuntimeException('The dashboard stub did not start.');
        }

        return $stub;
    }

    /**
     * @param array<string, string> $headers
     */
    public function respond(int $status, array $headers = [], string $body = '', int $delaySeconds = 0, int $repeat = 1): void
    {
        file_put_contents("{$this->directory}/response.json", json_encode([
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
            'delay' => $delaySeconds,
            'repeat' => $repeat,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array{method: string, uri: string, headers: array<string, string>, body: string}>
     */
    public function requests(): array
    {
        $log = "{$this->directory}/requests.jsonl";

        if (! is_file($log)) {
            return [];
        }

        $requests = [];

        foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            /** @var array{method: string, uri: string, headers: array<string, string>, body: string} $request */
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $requests[] = $request;
        }

        return $requests;
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);

        foreach (glob("{$this->directory}/*") ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');

        if ($socket === false) {
            throw new RuntimeException('Cannot find a free port.');
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public static function waitForPort(int $port): bool
    {
        $deadline = microtime(true) + self::READY_TIMEOUT_SECONDS;

        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1);

            if ($connection !== false) {
                fclose($connection);

                return true;
            }

            usleep(50000);
        }

        return false;
    }
}
