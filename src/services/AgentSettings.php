<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use InvalidArgumentException;
use SensitiveParameter;
use watchkeeperhq\protocol\Keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\ConfiguredSettings;

class AgentSettings
{
    public const DEFAULT_PUSH_INTERVAL = 3600;

    public const DEFAULT_WEB_TRIGGER = true;

    public const DEFAULT_TIMEOUT = 10;

    public const MAX_TIMEOUT = 60;

    private const CANONICAL_PATH = '#^(?:/(?:[A-Za-z0-9._~-]|%[0-9A-Fa-f]{2})*)*$#D';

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
            pushInterval: self::integer($configured->pushInterval, self::DEFAULT_PUSH_INTERVAL, ProtocolValues::MIN_PUSH_INTERVAL, ProtocolValues::MAX_PUSH_INTERVAL),
            webTrigger: self::boolean($configured->webTrigger, self::DEFAULT_WEB_TRIGGER),
            timeout: self::integer($configured->timeout, self::DEFAULT_TIMEOUT, 1, self::MAX_TIMEOUT),
        );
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

    private static function dashboardUrl(#[SensitiveParameter] bool|float|int|string|null $value): string|SettingProblem
    {
        if ($value === null || $value === '') {
            return SettingProblem::Missing;
        }

        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return SettingProblem::Invalid;
        }

        $parts = parse_url($value) ?: [];

        if (strtolower($parts['scheme'] ?? '') !== 'https' || ! self::isCanonicalHost($parts) || ! self::isCanonicalPath($parts['path'] ?? '')) {
            return SettingProblem::Invalid;
        }

        return $value;
    }

    /**
     * @param array{host?: string, port?: int} $parts
     */
    private static function isCanonicalHost(array $parts): bool
    {
        return ! str_ends_with($parts['host'] ?? '', '.') && ($parts['port'] ?? null) !== 0;
    }

    // The signed path must be the bytes the dashboard sees, so nothing a client or server might re-encode or resolve is allowed.
    private static function isCanonicalPath(string $path): bool
    {
        if (preg_match(self::CANONICAL_PATH, $path) !== 1) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if (in_array(rawurldecode($segment), ['.', '..'], true)) {
                return false;
            }
        }

        return true;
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
