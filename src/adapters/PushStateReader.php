<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use watchkeeperhq\watchkeeper\services\Attempt;

interface PushStateReader
{
    public const LAST_ATTEMPT_KEY = 'watchkeeper.lastAttempt';

    public const LAST_SUCCESS_KEY = 'watchkeeper.lastSuccess';

    public const ATTEMPTS_KEY = 'watchkeeper.attempts';

    public const LAST_REPORT_KEY = 'watchkeeper.lastReport';

    public function lastAttempt(): ?int;

    public function lastSuccess(): ?int;

    public function failures(): int;

    /**
     * The latest attempts, newest first.
     *
     * @return list<Attempt>
     */
    public function recentAttempts(): array;

    /**
     * The body of the last report the dashboard accepted.
     */
    public function lastReport(): ?string;
}
