<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\protocol\schema\Environment;
use watchkeeperhq\watchkeeper\adapters\AgentAdapter;
use watchkeeperhq\watchkeeper\adapters\CraftAdapter;
use watchkeeperhq\watchkeeper\adapters\OnboardingSources;

/**
 * Everything the settings page shows, worked out from the effective settings. No key and no environment value leaves it.
 */
class OnboardingPage
{
    public const SETTINGS = ['dashboardUrl', 'privateKey', 'pushInterval', 'webTrigger', 'timeout'];

    public function __construct(
        private readonly OnboardingSources $sources,
        private readonly AgentAdapter $agent,
        private readonly CraftAdapter $craft,
        private readonly StatusReport $status,
        private readonly Preview $preview,
    ) {
    }

    /**
     * @return array{
     *     complete: bool,
     *     fields: array<string, array{value: string, overridden: bool, errors: list<string>, warning: ?string}>,
     *     keyCheck: array{found: bool, message: string, fingerprint: ?string},
     *     envVariable: string,
     *     card: ?array{siteName: string, baseUrl: string, environment: ?string, publicKey: string, fingerprint: string},
     *     environmentNames: list<string>,
     *     status: ?list<string>,
     *     preview: ?string,
     * }
     */
    public function variables(): array
    {
        $raw = $this->sources->rawSettings();
        $configured = $this->agent->settings();
        $settings = AgentSettings::from($configured);
        $complete = $settings->problems() === [];
        $keyPair = $settings->keyPair;

        return [
            'complete' => $complete,
            'fields' => $this->fields($raw, SettingMessages::invalid($configured, $raw['privateKey'] ?? null)),
            'keyCheck' => $this->keyCheck($raw['privateKey'] ?? null, $keyPair),
            'envVariable' => PrivateKeyReference::variableName($raw['privateKey'] ?? null) ?? Keygen::ENV_VARIABLE,
            'card' => $keyPair instanceof KeyPair ? $this->card($keyPair) : null,
            'environmentNames' => array_map(fn (string $name): string => "\${$name}", $this->sources->environmentVariableNames()),
            'status' => $complete ? $this->status->run()->lines : null,
            'preview' => $complete ? $this->preview() : null,
        ];
    }

    /**
     * @param array<string, bool|float|int|string|null> $raw
     * @param array<string, string> $invalid
     * @return array<string, array{value: string, overridden: bool, errors: list<string>, warning: ?string}>
     */
    private function fields(array $raw, array $invalid): array
    {
        $overridden = $this->sources->overriddenSettings();
        $errors = $this->sources->errorsFromLastSave();
        $fields = [];

        foreach (self::SETTINGS as $name) {
            $isOverridden = in_array($name, $overridden, true);
            $fields[$name] = [
                'value' => $isOverridden ? '' : $this->displayValue($name, $raw[$name] ?? null),
                'overridden' => $isOverridden,
                'errors' => $errors[$name] ?? [],
                'warning' => $invalid[$name] ?? null,
            ];
        }

        return $fields;
    }

    // A private key field shows only a variable name, so a refused literal is never sent back to the browser.
    private function displayValue(string $name, bool|float|int|string|null $value): string
    {
        if ($name === 'privateKey') {
            return PrivateKeyReference::isReference($value) ? (string) $value : '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }

    /**
     * @return array{found: bool, message: string, fingerprint: ?string}
     */
    private function keyCheck(bool|float|int|string|null $raw, KeyPair|SettingProblem $keyPair): array
    {
        $name = PrivateKeyReference::variableName($raw);

        if ($keyPair instanceof KeyPair) {
            return ['found' => true, 'message' => "{$name} holds a valid private key.", 'fingerprint' => $keyPair->keyId()->value];
        }

        $message = match (true) {
            $raw === null || $raw === '' => 'No private key variable is set. Enter the name of the environment variable that holds the key.',
            $name === null => SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE,
            $keyPair === SettingProblem::Missing => "{$name} is not set, or is empty, in this environment. Add the line from the previous step to the .env file or the host's environment panel.",
            default => "{$name} is set but does not hold a valid Watchkeeper private key. Generate a key and set {$name} to it.",
        };

        return ['found' => false, 'message' => $message, 'fingerprint' => null];
    }

    /**
     * @return array{siteName: string, baseUrl: string, environment: ?string, publicKey: string, fingerprint: string}
     */
    private function card(KeyPair $keyPair): array
    {
        return [
            'siteName' => (string) $this->sources->siteName(),
            'baseUrl' => (string) $this->sources->siteBaseUrl(),
            'environment' => match (ProtocolValues::environment($this->craft->environment())) {
                Environment::Production => 'Production',
                Environment::Staging => 'Staging',
                Environment::Dev => 'Development',
                default => null,
            },
            'publicKey' => $keyPair->publicKeyBase64Url(),
            'fingerprint' => $keyPair->keyId()->value,
        ];
    }

    private function preview(): string
    {
        $result = $this->preview->run();
        $report = $result->exitCode === 0 ? json_decode($result->lines[0], true) : null;

        return is_array($report) ? (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : implode(PHP_EOL, $result->lines);
    }
}
