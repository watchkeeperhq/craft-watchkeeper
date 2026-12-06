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
        return (string) $this->message();
    }

    public function message(): Message
    {
        return match ($this->outcome) {
            PushOutcome::Sent => new Message('Sent.'),
            PushOutcome::BadSettings => new Message('Not sent: {problems}.', ['problems' => $this->describeProblems()]),
            PushOutcome::ReportFailed => new Message('Not sent: the report cannot be built.'),
            PushOutcome::BodyTooLarge => new Message('Not sent: the report is over 256 KB.'),
            PushOutcome::AttemptNotRecorded => new Message('Not sent: the push state cannot be saved.'),
            PushOutcome::TransportFailed => new Message('Not delivered: the dashboard could not be reached.'),
            PushOutcome::Redirected => new Message('Not delivered: the dashboard answered {status} and redirects are not followed.', ['status' => (int) $this->statusCode]),
            PushOutcome::Rejected => new Message('Not delivered: the dashboard answered {status}.', ['status' => (int) $this->statusCode]),
            PushOutcome::ClockSkew => new Message('Not delivered: the dashboard answered {status} and this server\'s clock is {seconds} seconds out.', ['status' => (int) $this->statusCode, 'seconds' => abs($this->clockOffset ?? 0)]),
            PushOutcome::SuccessNotRecorded => new Message('Delivered, but the push state cannot be saved.'),
            PushOutcome::Failed => new Message('Not sent: the push failed.'),
            PushOutcome::NotDue => new Message('Not sent: not due until {time}.', ['time' => gmdate('Y-m-d\\TH:i:s\\Z', $this->notDueUntil ?? 0)]),
            PushOutcome::Busy => new Message('Not sent: another push is running.'),
            PushOutcome::StateUnavailable => new Message('Not sent: the push state cannot be read.'),
            PushOutcome::StateNotRecorded => new Message('Not delivered, and the push state cannot be saved.'),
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
