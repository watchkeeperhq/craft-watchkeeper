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

    public const SELF_HOSTED_WITHOUT_URL = 'Enter your dashboard\'s https address, or choose Watchkeeper Cloud.';

    /**
     * What is wrong with each setting that is set but invalid, in words that never repeat its value.
     *
     * @return array<string, string>
     */
    public static function invalid(ConfiguredSettings $configured, #[SensitiveParameter] bool|float|int|string|null $rawPrivateKey): array
    {
        return array_map(strval(...), self::invalidMessages($configured, $rawPrivateKey));
    }

    /**
     * @return array<string, Message>
     */
    public static function invalidMessages(ConfiguredSettings $configured, #[SensitiveParameter] bool|float|int|string|null $rawPrivateKey): array
    {
        $messages = [];

        foreach (AgentSettings::from($configured)->problems() as $name => $problem) {
            if ($problem === SettingProblem::Invalid) {
                $messages[$name] = self::message($name, $configured, $rawPrivateKey);
            }
        }

        return $messages;
    }

    private static function message(string $name, ConfiguredSettings $configured, #[SensitiveParameter] bool|float|int|string|null $rawPrivateKey): Message
    {
        return match ($name) {
            'dashboardUrl' => self::dashboardUrl($configured->dashboardUrl),
            'privateKey' => self::privateKey($rawPrivateKey),
            'pushInterval' => new Message('The push interval must be a whole number of seconds from {min} to {max}.', ['min' => Limits::MIN_PUSH_INTERVAL, 'max' => Limits::MAX_PUSH_INTERVAL]),
            'webTrigger' => new Message('The web trigger must be true or false.'),
            default => new Message('The timeout must be a whole number of seconds from 1 to {max}.', ['max' => AgentSettings::MAX_TIMEOUT]),
        };
    }

    private static function dashboardUrl(#[SensitiveParameter] bool|float|int|string|null $value): Message
    {
        if ($value === RuntimeAgentAdapter::UNUSABLE) {
            return new Message('The environment variable for the dashboard URL does not hold a usable value.');
        }

        return new Message(is_string($value) ? (string) AgentSettings::dashboardUrlRule($value) : 'The dashboard URL must be an https URL.');
    }

    private static function privateKey(#[SensitiveParameter] bool|float|int|string|null $rawPrivateKey): Message
    {
        $name = PrivateKeyReference::variableName($rawPrivateKey);

        return $name === null
            ? new Message(self::PRIVATE_KEY_NOT_A_REFERENCE)
            : new Message('{name} does not hold a valid Watchkeeper private key. Generate a key and set {name} to it.', ['name' => $name]);
    }
}
