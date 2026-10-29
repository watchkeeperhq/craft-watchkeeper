<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

class DashboardStub
{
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
        $directory = TestServerProcess::directory('stub');
        file_put_contents("{$directory}/response.json", self::response(202));
        // The built-in server announces the port it bound on stderr.
        [$process, $port] = TestServerProcess::start(
            [PHP_BINARY, '-d', 'pcov.enabled=0', '-S', '127.0.0.1:0', __DIR__ . '/dashboard-stub-router.php'],
            $directory,
            "{$directory}/stderr.log",
            [...getenv(), 'WATCHKEEPER_STUB_DIRECTORY' => $directory],
        );

        return new self($port, $directory, $process);
    }

    /**
     * @param array<string, string> $headers
     */
    public function respond(int $status, array $headers = [], string $body = '', int $delaySeconds = 0, int $repeat = 1): void
    {
        file_put_contents("{$this->directory}/response.json", self::response($status, $headers, $body, $delaySeconds, $repeat));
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
        TestServerProcess::stop($this->process, $this->directory);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function response(int $status, array $headers = [], string $body = '', int $delaySeconds = 0, int $repeat = 1): string
    {
        return json_encode([
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
            'delay' => $delaySeconds,
            'repeat' => $repeat,
        ], JSON_THROW_ON_ERROR);
    }
}
