<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use SensitiveParameter;
use watchkeeperhq\protocol\schema\Limits;
use watchkeeperhq\watchkeeper\adapters\ConfiguredSettings;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;

class SettingMessages
{
    public const PRIVATE_KEY_NOT_A_REFERENCE = 'The private key must be an environment variable reference, such as $WATCHKEEPER_PRIVATE_KEY. Never enter the key itself.';

    /**
     * What is wrong with each setting that is set but invalid, in words that never repeat its value.
     *
     * @return array<string, string>
     */
    public static function invalid(ConfiguredSettings $configured, #[SensitiveParameter] bool|float|int|string|null $rawPrivateKey): array
    {
        $messages = [];

        foreach (AgentSettings::from($configured)->problems() as $name => $problem) {
            if ($problem === SettingProblem::Invalid) {
                $messages[$name] = self::message($name, $configured, $rawPrivateKey);
            }
        }

        return $messages;
    }

    private static function message(string $name, ConfiguredSettings $configured, #[SensitiveParameter] bool|float|int|string|null $rawPrivateKey): string
    {
        return match ($name) {
            'dashboardUrl' => self::dashboardUrl($configured->dashboardUrl),
            'privateKey' => self::privateKey($rawPrivateKey),
            'pushInterval' => sprintf('The push interval must be a whole number of seconds from %d to %d.', Limits::MIN_PUSH_INTERVAL, Limits::MAX_PUSH_INTERVAL),
            'webTrigger' => 'The web trigger must be true or false.',
            default => sprintf('The timeout must be a whole number of seconds from 1 to %d.', AgentSettings::MAX_TIMEOUT),
        };
    }

    private static function dashboardUrl(#[SensitiveParameter] bool|float|int|string|null $value): string
    {
        if ($value === RuntimeAgentAdapter::UNUSABLE) {
            return 'The environment variable for the dashboard URL does not hold a usable value.';
        }

        return is_string($value) ? (string) AgentSettings::dashboardUrlRule($value) : 'The dashboard URL must be an https URL.';
    }

    private static function privateKey(#[SensitiveParameter] bool|float|int|string|null $rawPrivateKey): string
    {
        $name = PrivateKeyReference::variableName($rawPrivateKey);

        return $name === null
            ? self::PRIVATE_KEY_NOT_A_REFERENCE
            : "{$name} does not hold a valid Watchkeeper private key. Generate a key and set {$name} to it.";
    }
}
