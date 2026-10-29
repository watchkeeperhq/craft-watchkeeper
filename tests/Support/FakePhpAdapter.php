<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\watchkeeper\adapters\PhpAdapter;

class FakePhpAdapter implements PhpAdapter
{
    use FailsOnDemand;

    public string $version = '8.3.12';

    public bool $opcacheEnabled = true;

    public string $memoryLimit = '512M';

    public ?int $maxExecutionTime = 120;

    public function version(): string
    {
        $this->guard(__FUNCTION__);

        return $this->version;
    }

    public function opcacheEnabled(): bool
    {
        $this->guard(__FUNCTION__);

        return $this->opcacheEnabled;
    }

    public function memoryLimit(): string
    {
        $this->guard(__FUNCTION__);

        return $this->memoryLimit;
    }

    public function maxExecutionTime(): ?int
    {
        $this->guard(__FUNCTION__);

        return $this->maxExecutionTime;
    }
}
