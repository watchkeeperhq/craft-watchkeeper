<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

class RuntimePhpAdapter implements PhpAdapter
{
    public function version(): string
    {
        return PHP_VERSION;
    }

    public function opcacheEnabled(): bool
    {
        return extension_loaded('Zend OPcache') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL);
    }

    public function memoryLimit(): string
    {
        return ini_get('memory_limit');
    }

    public function maxExecutionTime(): ?int
    {
        $seconds = filter_var(ini_get('max_execution_time'), FILTER_VALIDATE_INT);

        return $seconds === false ? null : $seconds;
    }
}
