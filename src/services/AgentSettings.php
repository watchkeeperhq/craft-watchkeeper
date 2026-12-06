<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use InvalidArgumentException;
use SensitiveParameter;
use watchkeeperhq\protocol\envelope\Endpoint;
use watchkeeperhq\protocol\envelope\InvalidEndpoint;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\protocol\schema\Limits;
use watchkeeperhq\watchkeeper\adapters\ConfiguredSettings;

class AgentSettings
{
    public const CLOUD_DASHBOARD_URL = 'https://app.watchkeeperhq.com';

    public const DEFAULT_PUSH_INTERVAL = 3600;

    public const DEFAULT_WEB_TRIGGER = true;

    public const DEFAULT_TIMEOUT = 10;

    public const MAX_TIMEOUT = 60;

    private function __construct(
        public readonly string|SettingProblem $dashboardUrl,
        public readonly KeyPair|SettingProblem $keyPair,
        public readonly int|SettingProblem $pushInterval,
        public readonly bool|SettingProblem $webTrigger,
        public readonly int|SettingProblem $timeout,
    ) {
    }

    public static function from(ConfiguredSettings $configured): self
    {
        return new self(
            dashboardUrl: self::dashboardUrl($configured->dashboardUrl),
            keyPair: self::keyPair($configured->privateKey),
            pushInterval: self::integer($configured->pushInterval, self::DEFAULT_PUSH_INTERVAL, Limits::MIN_PUSH_INTERVAL, Limits::MAX_PUSH_INTERVAL),
            webTrigger: self::boolean($configured->webTrigger, self::DEFAULT_WEB_TRIGGER),
            timeout: self::integer($configured->timeout, self::DEFAULT_TIMEOUT, 1, self::MAX_TIMEOUT),
        );
    }

    // The web trigger runs on every visitor request, so it reads only these two settings: the private key is never
    // decoded and the dashboard URL never parsed there.
    public static function webTriggerFrom(ConfiguredSettings $configured): bool|SettingProblem
    {
        return self::boolean($configured->webTrigger, self::DEFAULT_WEB_TRIGGER);
    }

    public static function pushIntervalFrom(ConfiguredSettings $configured): int
    {
        $pushInterval = self::integer($configured->pushInterval, self::DEFAULT_PUSH_INTERVAL, Limits::MIN_PUSH_INTERVAL, Limits::MAX_PUSH_INTERVAL);

        return is_int($pushInterval) ? $pushInterval : self::DEFAULT_PUSH_INTERVAL;
    }

    /**
     * @return array<string, SettingProblem>
     */
    public function problems(): array
    {
        $settings = [
            'dashboardUrl' => $this->dashboardUrl,
            'privateKey' => $this->keyPair,
            'pushInterval' => $this->pushInterval,
            'webTrigger' => $this->webTrigger,
            'timeout' => $this->timeout,
        ];
        $problems = [];

        foreach ($settings as $name => $value) {
            if ($value instanceof SettingProblem) {
                $problems[$name] = $value;
            }
        }

        return $problems;
    }

    public function pushIntervalOrDefault(): int
    {
        return is_int($this->pushInterval) ? $this->pushInterval : self::DEFAULT_PUSH_INTERVAL;
    }

    public function timeoutOrDefault(): int
    {
        return is_int($this->timeout) ? $this->timeout : self::DEFAULT_TIMEOUT;
    }

    public static function dashboardUrlRule(#[SensitiveParameter] string $value): ?string
    {
        try {
            Endpoint::fromBaseUrl($value);
        } catch (InvalidEndpoint $invalid) {
            return $invalid->getMessage();
        }

        return null;
    }

    private static function dashboardUrl(#[SensitiveParameter] bool|float|int|string|null $value): string|SettingProblem
    {
        if ($value === null || $value === '') {
            return SettingProblem::Missing;
        }

        if (! is_string($value) || self::dashboardUrlRule($value) !== null) {
            return SettingProblem::Invalid;
        }

        return $value;
    }

    private static function keyPair(#[SensitiveParameter] bool|float|int|string|null $value): KeyPair|SettingProblem
    {
        if ($value === null || $value === '') {
            return SettingProblem::Missing;
        }

        if (! is_string($value)) {
            return SettingProblem::Invalid;
        }

        try {
            return KeyPair::fromSecretKey($value);
        } catch (InvalidArgumentException) {
            return SettingProblem::Invalid;
        }
    }

    private static function integer(bool|float|int|string|null $value, int $default, int $min, int $max): int|SettingProblem
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_string($value) && preg_match('/^[0-9]{1,10}$/D', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < $min || $value > $max) {
            return SettingProblem::Invalid;
        }

        return $value;
    }

    private static function boolean(bool|float|int|string|null $value, bool $default): bool|SettingProblem
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_float($value)) {
            return SettingProblem::Invalid;
        }

        return filter_var((string) $value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? SettingProblem::Invalid;
    }
}
