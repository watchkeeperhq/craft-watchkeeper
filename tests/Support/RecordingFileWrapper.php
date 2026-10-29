<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use Closure;

/**
 * Replaces PHP's file:// wrapper for the whole process: every operation is passed to the real filesystem, and every
 * write (a write-mode open, truncate, unlink, rename, mkdir, rmdir, touch, chmod, chown, chgrp) is recorded with its path.
 */
class RecordingFileWrapper
{
    private const WRITE_MODE_CHARACTERS = 'waxc+';

    private const METADATA_OPERATIONS = [
        STREAM_META_TOUCH => 'touch',
        STREAM_META_OWNER_NAME => 'chown',
        STREAM_META_OWNER => 'chown',
        STREAM_META_GROUP_NAME => 'chgrp',
        STREAM_META_GROUP => 'chgrp',
        STREAM_META_ACCESS => 'chmod',
    ];

    /** @var list<string> */
    public static array $writes = [];

    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private $handle;

    private string $path = '';

    /** @var resource|null */
    private $directory;

    public static function install(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
    }

    public static function uninstall(): void
    {
        stream_wrapper_restore('file');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (strpbrk($mode, self::WRITE_MODE_CHARACTERS) !== false) {
            self::record('open', $path);
        }

        $this->path = $path;
        $usePath = ($options & STREAM_USE_PATH) !== 0;
        $handle = self::native(fn (): mixed => is_resource($this->context) ? @fopen($path, $mode, $usePath, $this->context) : @fopen($path, $mode, $usePath));
        $this->handle = is_resource($handle) ? $handle : null;

        return $this->handle !== null;
    }

    public function stream_read(int $count): string|false
    {
        return $this->handle === null || $count < 1 ? false : fread($this->handle, $count);
    }

    public function stream_write(string $data): int
    {
        return $this->handle === null ? 0 : (int) fwrite($this->handle, $data);
    }

    public function stream_truncate(int $size): bool
    {
        self::record('truncate', $this->path);

        return $this->handle !== null && $size >= 0 && ftruncate($this->handle, $size);
    }

    public function stream_close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
        }
    }

    public function stream_eof(): bool
    {
        return $this->handle === null || feof($this->handle);
    }

    public function stream_flush(): bool
    {
        return $this->handle !== null && fflush($this->handle);
    }

    public function stream_lock(int $operation): bool
    {
        if ($operation === 0) {
            return $this->handle !== null;
        }

        return $this->handle !== null && $operation > 0 && $operation <= 7 && flock($this->handle, $operation);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return $this->handle !== null && fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return $this->handle === null ? 0 : (int) ftell($this->handle);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return $this->handle === null ? false : fstat($this->handle);
    }

    public function stream_set_option(int $option, int $first, ?int $second): bool
    {
        if ($this->handle === null) {
            return false;
        }

        return match ($option) {
            STREAM_OPTION_BLOCKING => stream_set_blocking($this->handle, $first !== 0),
            STREAM_OPTION_READ_TIMEOUT => stream_set_timeout($this->handle, $first, (int) $second),
            STREAM_OPTION_WRITE_BUFFER => stream_set_write_buffer($this->handle, (int) $second) === 0,
            default => false,
        };
    }

    /**
     * @return resource|false
     */
    public function stream_cast(int $castAs)
    {
        return $this->handle ?? false;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        self::record(self::METADATA_OPERATIONS[$option] ?? 'metadata', $path);

        return (bool) self::native(fn (): bool => match (true) {
            $option === STREAM_META_TOUCH => is_array($value) && isset($value[0], $value[1]) && is_int($value[0]) && is_int($value[1]) ? touch($path, $value[0], $value[1]) : touch($path),
            $option === STREAM_META_ACCESS && is_int($value) => chmod($path, $value),
            ($option === STREAM_META_OWNER_NAME || $option === STREAM_META_OWNER) && (is_string($value) || is_int($value)) => chown($path, $value),
            ($option === STREAM_META_GROUP_NAME || $option === STREAM_META_GROUP) && (is_string($value) || is_int($value)) => chgrp($path, $value),
            default => false,
        });
    }

    public function unlink(string $path): bool
    {
        self::record('unlink', $path);

        return (bool) self::native(fn (): bool => unlink($path));
    }

    public function rename(string $from, string $to): bool
    {
        self::record('rename', "{$from} -> {$to}");

        return (bool) self::native(fn (): bool => rename($from, $to));
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        self::record('mkdir', $path);

        return (bool) self::native(fn (): bool => @mkdir($path, $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0));
    }

    public function rmdir(string $path, int $options): bool
    {
        self::record('rmdir', $path);

        return (bool) self::native(fn (): bool => rmdir($path));
    }

    /**
     * @return array<mixed>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        $stat = self::native(fn (): mixed => ($flags & STREAM_URL_STAT_LINK) !== 0 ? @lstat($path) : @stat($path));

        return is_array($stat) ? $stat : false;
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $directory = self::native(fn (): mixed => @opendir($path));
        $this->directory = is_resource($directory) ? $directory : null;

        return $this->directory !== null;
    }

    public function dir_readdir(): string|false
    {
        return $this->directory === null ? false : readdir($this->directory);
    }

    public function dir_rewinddir(): bool
    {
        if ($this->directory !== null) {
            rewinddir($this->directory);
        }

        return $this->directory !== null;
    }

    public function dir_closedir(): bool
    {
        if ($this->directory !== null) {
            closedir($this->directory);
        }

        return true;
    }

    private static function record(string $operation, string $path): void
    {
        self::$writes[] = "{$operation} {$path}";
    }

    private static function native(Closure $operation): mixed
    {
        stream_wrapper_restore('file');

        try {
            return $operation();
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }
}
