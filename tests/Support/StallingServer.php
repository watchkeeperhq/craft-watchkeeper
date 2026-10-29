<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

class StallingServer
{
    private const HOLD_SECONDS = 20;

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
        $directory = TestServerProcess::directory('stall');
        [$process, $port] = TestServerProcess::start(
            [PHP_BINARY, '-d', 'pcov.enabled=0', __DIR__ . '/stalling-server.php', "{$directory}/port", "{$directory}/accepted.log", (string) self::HOLD_SECONDS],
            $directory,
            "{$directory}/port",
        );

        return new self($port, $directory, $process);
    }

    public function accepted(): int
    {
        $log = "{$this->directory}/accepted.log";

        return is_file($log) ? substr_count((string) file_get_contents($log), "accepted\n") : 0;
    }

    public function stop(): void
    {
        TestServerProcess::stop($this->process, $this->directory);
    }
}
