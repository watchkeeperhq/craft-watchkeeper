<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use watchkeeperhq\watchkeeper\services\Attempt;

interface PushStateWriter
{
    public function recordAttempt(int $timestamp): void;

    public function recordSuccess(int $timestamp): void;

    /**
     * Adds the attempt to the short history and, when a report was accepted, keeps its body for the dashboard widget.
     */
    public function recordOutcome(Attempt $attempt, ?string $report): void;
}
