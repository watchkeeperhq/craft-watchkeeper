<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use SensitiveParameter;
use Throwable;
use watchkeeperhq\watchkeeper\adapters\AgentAdapter;
use watchkeeperhq\watchkeeper\adapters\AgentLog;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;

class StatusReport
{
    public const TRANSPORT = 'push';

    public function __construct(
        private readonly AgentAdapter $agent,
        private readonly PushStateReader $pushState,
        private readonly AgentLog $log,
    ) {
    }

    public function run(): CommandResult
    {
        try {
            return new CommandResult(0, $this->lines(AgentSettings::from($this->agent->settings())));
        } catch (Throwable) {
            return new CommandResult(1, ['Cannot read the status.']);
        }
    }

    /**
     * @return list<string>
     */
    private function lines(AgentSettings $settings): array
    {
        return [
            'Transport: ' . self::TRANSPORT,
            'Dashboard host: ' . $this->dashboardHost($settings->dashboardUrl),
            'Key fingerprint: ' . $this->fingerprint($settings),
            'Push interval: ' . $this->seconds($settings->pushInterval, 'pushInterval'),
            'Web trigger: ' . $this->webTrigger($settings->webTrigger),
            'Timeout: ' . $this->seconds($settings->timeout, 'timeout'),
            'Warnings: ' . ($this->log->writesWarnings() ? 'logged' : 'not logged'),
            'Last attempt: ' . $this->time($this->pushState->lastAttempt()),
            'Last success: ' . $this->time($this->pushState->lastSuccess()),
        ];
    }

    private function dashboardHost(#[SensitiveParameter] string|SettingProblem $url): string
    {
        if ($url instanceof SettingProblem) {
            return $this->problem($url, 'dashboardUrl');
        }

        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    private function fingerprint(AgentSettings $settings): string
    {
        $keyPair = $settings->keyPair;

        return $keyPair instanceof SettingProblem ? $this->problem($keyPair, 'privateKey') : $keyPair->keyId()->value;
    }

    private function seconds(int|SettingProblem $value, string $name): string
    {
        return $value instanceof SettingProblem ? $this->problem($value, $name) : "{$value} seconds";
    }

    private function webTrigger(bool|SettingProblem $value): string
    {
        if ($value instanceof SettingProblem) {
            return $this->problem($value, 'webTrigger');
        }

        return $value ? 'on' : 'off';
    }

    private function time(?int $timestamp): string
    {
        return $timestamp === null ? 'never' : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    private function problem(SettingProblem $problem, string $name): string
    {
        return "{$problem->value} ({$name})";
    }
}
