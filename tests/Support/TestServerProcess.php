<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use RuntimeException;

// Each test server binds port 0 and reports the port the system gave it, so no two servers can race for one port.
class TestServerProcess
{
    private const READY_TIMEOUT_SECONDS = 10;

    private const PORT_PATTERN = '#127\.0\.0\.1:(\d+)#';

    /**
     * @param list<string> $command
     * @param array<string, string>|null $environment
     * @return array{resource, int}
     */
    public static function start(array $command, string $directory, string $portFile, ?array $environment = null): array
    {
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', "{$directory}/stdout.log", 'a'], 2 => ['file', "{$directory}/stderr.log", 'a']],
            $pipes,
            null,
            $environment,
        );

        if (! is_resource($process)) {
            self::removeDirectory($directory);

            throw new RuntimeException('Cannot start the test server.');
        }

        try {
            return [$process, self::reportedPort($portFile)];
        } catch (RuntimeException $exception) {
            self::stop($process, $directory);

            throw $exception;
        }
    }

    /**
     * @param resource $process
     */
    public static function stop($process, string $directory): void
    {
        proc_terminate($process);
        proc_close($process);
        self::removeDirectory($directory);
    }

    public static function directory(string $prefix): string
    {
        $directory = sys_get_temp_dir() . "/watchkeeper-{$prefix}-" . bin2hex(random_bytes(8));

        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Cannot create the test server directory.');
        }

        return $directory;
    }

    /**
     * @param resource $server
     */
    public static function writePort(string $portFile, $server): void
    {
        file_put_contents("{$portFile}.tmp", (string) stream_socket_get_name($server, false));
        rename("{$portFile}.tmp", $portFile);
    }

    private static function reportedPort(string $portFile): int
    {
        $deadline = microtime(true) + self::READY_TIMEOUT_SECONDS;

        while (microtime(true) < $deadline) {
            if (is_file($portFile) && preg_match(self::PORT_PATTERN, (string) file_get_contents($portFile), $matches) === 1) {
                return (int) $matches[1];
            }

            usleep(20000);
        }

        throw new RuntimeException('The test server did not report its port.');
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (glob("{$directory}/*") ?: [] as $file) {
            unlink($file);
        }

        rmdir($directory);
    }
}
