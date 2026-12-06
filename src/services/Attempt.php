<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

/**
 * One push attempt as the status page lists it: when, the reason code and the dashboard's status, if it answered.
 */
class Attempt
{
    public const KEPT = 10;

    public function __construct(
        public readonly int $at,
        public readonly PushOutcome $outcome,
        public readonly ?int $statusCode = null,
    ) {
    }

    public static function from(int $at, PushResult $result): self
    {
        return new self($at, $result->outcome, $result->statusCode);
    }

    public function succeeded(): bool
    {
        return $this->outcome === PushOutcome::Sent || $this->outcome === PushOutcome::SuccessNotRecorded;
    }
}
