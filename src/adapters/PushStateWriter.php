<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface PushStateWriter
{
    public function recordAttempt(int $timestamp): void;

    public function recordSuccess(int $timestamp): void;
}
