<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

/**
 * Stands in for PHP's URL stream wrappers: any request through them is recorded and refused.
 */
class RefusingUrlWrapper
{
    public const PROTOCOLS = ['http', 'https', 'ftp', 'ftps'];

    /** @var list<string> */
    public static array $requests = [];

    /** @var resource|null */
    public $context;

    public static function install(): void
    {
        foreach (self::PROTOCOLS as $protocol) {
            stream_wrapper_unregister($protocol);
            stream_wrapper_register($protocol, self::class);
        }
    }

    public static function uninstall(): void
    {
        foreach (self::PROTOCOLS as $protocol) {
            stream_wrapper_restore($protocol);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$requests[] = $path;

        return false;
    }

    public function url_stat(string $path, int $flags): false
    {
        self::$requests[] = $path;

        return false;
    }
}
