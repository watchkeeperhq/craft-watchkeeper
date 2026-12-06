<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

class PushResult
{
    /**
     * @param array<string, SettingProblem> $problems
     */
    public function __construct(
        public readonly PushOutcome $outcome,
        public readonly ?int $statusCode = null,
        public readonly array $problems = [],
        public readonly ?int $notDueUntil = null,
        public readonly ?int $clockOffset = null,
        public readonly ?string $report = null,
    ) {
    }

    public function succeeded(): bool
    {
        return $this->outcome === PushOutcome::Sent;
    }

    public function line(): string
    {
        return match ($this->outcome) {
            PushOutcome::Sent => 'Sent.',
            PushOutcome::BadSettings => "Not sent: {$this->describeProblems()}.",
            PushOutcome::ReportFailed => 'Not sent: the report cannot be built.',
            PushOutcome::BodyTooLarge => 'Not sent: the report is over 256 KB.',
            PushOutcome::AttemptNotRecorded => 'Not sent: the push state cannot be saved.',
            PushOutcome::TransportFailed => 'Not delivered: the dashboard could not be reached.',
            PushOutcome::Redirected => "Not delivered: the dashboard answered {$this->statusCode} and redirects are not followed.",
            PushOutcome::Rejected => "Not delivered: the dashboard answered {$this->statusCode}.",
            PushOutcome::ClockSkew => "Not delivered: the dashboard answered {$this->statusCode} and this server's clock is " . abs($this->clockOffset ?? 0) . ' seconds out.',
            PushOutcome::SuccessNotRecorded => 'Delivered, but the push state cannot be saved.',
            PushOutcome::Failed => 'Not sent: the push failed.',
            PushOutcome::NotDue => 'Not sent: not due until ' . gmdate('Y-m-d\TH:i:s\Z', $this->notDueUntil ?? 0) . '.',
            PushOutcome::Busy => 'Not sent: another push is running.',
            PushOutcome::StateUnavailable => 'Not sent: the push state cannot be read.',
            PushOutcome::StateNotRecorded => 'Not delivered, and the push state cannot be saved.',
        };
    }

    public function commandResult(): CommandResult
    {
        return new CommandResult($this->succeeded() || $this->outcome === PushOutcome::NotDue ? 0 : 1, [$this->line()]);
    }

    private function describeProblems(): string
    {
        $descriptions = [];

        foreach ($this->problems as $name => $problem) {
            $descriptions[] = "{$name} is {$problem->value}";
        }

        return implode(', ', $descriptions);
    }
}
