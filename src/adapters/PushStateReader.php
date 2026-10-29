<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface PushStateReader
{
    public const LAST_ATTEMPT_KEY = 'watchkeeper.lastAttempt';

    public const LAST_SUCCESS_KEY = 'watchkeeper.lastSuccess';

    public function lastAttempt(): ?int;

    public function lastSuccess(): ?int;
}
