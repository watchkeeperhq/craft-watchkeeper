<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface PhpAdapter
{
    public function version(): string;

    public function opcacheEnabled(): bool;

    public function memoryLimit(): string;

    public function maxExecutionTime(): ?int;
}
