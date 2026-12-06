<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\protocol\schema\Environment;
use watchkeeperhq\watchkeeper\adapters\AgentAdapter;
use watchkeeperhq\watchkeeper\adapters\CraftAdapter;
use watchkeeperhq\watchkeeper\adapters\OnboardingSources;

/**
 * Everything the settings page shows, worked out from the effective settings. No key and no environment value leaves
 * it, except the dashboard's canonical address in the links into the dashboard.
 */
class OnboardingPage
{
    public const SETTINGS = ['dashboardUrl', 'privateKey', 'pushInterval', 'webTrigger', 'timeout'];

    public const WIZARD = 'wizard';

    public const TABS = 'tabs';

    public const REPLACE_KEY = 'replace-key';

    public const INTERVALS = [900, 1800, 3600, 21600, 43200, 86400];

    public function __construct(
        private readonly OnboardingSources $sources,
        private readonly AgentAdapter $agent,
        private readonly CraftAdapter $craft,
        private readonly StatusOverview $status,
        private readonly Preview $preview,
    ) {
    }

    /**
     * @return array{
     *     mode: string,
     *     step: int,
     *     tab: string,
     *     view: ?string,
     *     complete: bool,
     *     production: bool,
     *     fields: array<string, array{value: string, overridden: bool, errors: list<string>, warning: ?Message}>,
     *     dashboard: array{choice: string, host: ?string, cloudUrl: string, isCloudDefault: bool},
     *     links: ?array{home: string, sites: string, addSite: ?string},
     *     keyCheck: array{found: bool, message: Message, fingerprint: ?string},
     *     envVariable: string,
     *     keyOptions: list<string>,
     *     card: ?array{siteName: string, baseUrl: string, environment: ?string, publicKey: string, fingerprint: string},
     *     environmentNames: list<string>,
     *     status: array<string, mixed>,
     *     preview: ?array{json: string, bytes: int, summary: ?ReportSummary, failure: ?string},
     *     intervals: list<array{value: string, label: Message}>,
     *     webTriggerOn: bool,
     *     cooldownUntil: ?int,
     * }
     */
    public function variables(PageRequest $request): array
    {
        $raw = $this->sources->rawSettings();
        $configured = $this->agent->settings();
        $settings = AgentSettings::from($configured);
        $complete = $settings->problems() === [];
        $keyPair = $settings->keyPair;
        $status = $this->status->run();
        $mode = $this->mode($request, $complete, $status['lastSuccess']);
        $card = $keyPair instanceof KeyPair ? $this->card($keyPair) : null;
        $cooldownStartedAt = $this->sources->sendCooldownStartedAt();

        return [
            'mode' => $mode,
            'step' => $request->step ?? ($mode === self::WIZARD ? self::firstIncompleteStep($settings) : 1),
            'tab' => $request->view === PageRequest::SENT ? PageRequest::PREVIEW : ($request->tab ?? PageRequest::STATUS),
            'view' => $request->view,
            'complete' => $complete,
            'production' => $this->isProduction(),
            'fields' => $this->fields($raw, SettingMessages::invalidMessages($configured, $raw['privateKey'] ?? null)),
            'dashboard' => $this->dashboard($raw['dashboardUrl'] ?? null, $settings),
            'links' => $this->links($settings, $card),
            'keyCheck' => $this->keyCheck($raw['privateKey'] ?? null, $keyPair),
            'envVariable' => PrivateKeyReference::variableName($raw['privateKey'] ?? null) ?? Keygen::ENV_VARIABLE,
            'keyOptions' => $this->keyOptions($raw['privateKey'] ?? null),
            'card' => $card,
            'environmentNames' => array_map(fn (string $name): string => "\${$name}", $this->sources->environmentVariableNames()),
            'status' => $status,
            'preview' => $mode === self::TABS ? $this->preview() : null,
            'intervals' => self::intervals($raw['pushInterval'] ?? null),
            'webTriggerOn' => $settings->webTrigger !== false,
            'cooldownUntil' => $cooldownStartedAt === null ? null : $cooldownStartedAt + 60,
        ];
    }

    // The tabs appear once the site is set up, or once it has reported, so a key that later goes missing is shown as a
    // problem on Status instead of sending the person back to the start.
    private function mode(PageRequest $request, bool $complete, ?int $lastSuccess): string
    {
        if ($request->view === PageRequest::REPLACE_KEY) {
            return self::REPLACE_KEY;
        }

        if ($request->step !== null || (! $complete && $lastSuccess === null)) {
            return self::WIZARD;
        }

        return self::TABS;
    }

    private static function firstIncompleteStep(AgentSettings $settings): int
    {
        $problems = $settings->problems();

        return match (true) {
            isset($problems['dashboardUrl']) => 1,
            isset($problems['privateKey']) => 2,
            default => 3,
        };
    }

    private function isProduction(): bool
    {
        return ProtocolValues::environment($this->craft->environment()) === Environment::Production;
    }

    /**
     * @param array<string, bool|float|int|string|null> $raw
     * @param array<string, Message> $invalid
     * @return array<string, array{value: string, overridden: bool, errors: list<string>, warning: ?Message}>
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
     * @return array{choice: string, host: ?string, cloudUrl: string, isCloudDefault: bool}
     */
    private function dashboard(bool|float|int|string|null $raw, AgentSettings $settings): array
    {
        $isEmpty = $raw === null || $raw === '';
        $hasError = isset($this->sources->errorsFromLastSave()['dashboardUrl']);
        $cloud = ($isEmpty && ! $hasError) || $raw === AgentSettings::CLOUD_DASHBOARD_URL;

        return [
            'choice' => $cloud ? 'cloud' : 'self-hosted',
            'host' => is_string($settings->dashboardUrl) ? strtolower((string) parse_url($settings->dashboardUrl, PHP_URL_HOST)) : null,
            'cloudUrl' => AgentSettings::CLOUD_DASHBOARD_URL,
            'isCloudDefault' => $isEmpty && $settings->dashboardUrl === AgentSettings::CLOUD_DASHBOARD_URL,
        ];
    }

    /**
     * @param ?array{siteName: string, baseUrl: string, environment: ?string, publicKey: string, fingerprint: string} $card
     * @return ?array{home: string, sites: string, addSite: ?string}
     */
    private function links(AgentSettings $settings, ?array $card): ?array
    {
        $links = DashboardLinks::for($settings->dashboardUrl);

        if ($links === null) {
            return null;
        }

        $environment = ProtocolValues::environment($this->craft->environment());

        return [
            'home' => $links->home(),
            'sites' => $links->sites(),
            'addSite' => $card === null ? null : $links->addSite($card['siteName'], $card['baseUrl'], self::dashboardEnvironment($environment), $card['publicKey']),
        ];
    }

    // The dashboard's Add site form names development "development"; the protocol's report value is "dev".
    private static function dashboardEnvironment(?Environment $environment): ?string
    {
        return match ($environment) {
            Environment::Production => 'production',
            Environment::Staging => 'staging',
            Environment::Dev => 'development',
            default => null,
        };
    }

    /**
     * @return array{found: bool, message: Message, fingerprint: ?string}
     */
    private function keyCheck(bool|float|int|string|null $raw, KeyPair|SettingProblem $keyPair): array
    {
        $name = PrivateKeyReference::variableName($raw);

        if ($keyPair instanceof KeyPair) {
            return ['found' => true, 'message' => new Message('{name} holds a valid private key.', ['name' => (string) $name]), 'fingerprint' => $keyPair->keyId()->value];
        }

        $message = match (true) {
            $raw === null || $raw === '' => new Message('No private key variable is chosen. Choose the environment variable that holds the key.'),
            $name === null => new Message(SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE),
            $keyPair === SettingProblem::Missing => new Message('{name} is not set in this environment yet. Add the key to .env or the host\'s environment settings as {name}, then check again.', ['name' => $name]),
            default => new Message('{name} is set but does not hold a valid Watchkeeper private key. Generate a key and set {name} to it.', ['name' => $name]),
        };

        return ['found' => false, 'message' => $message, 'fingerprint' => null];
    }

    /**
     * Variable names only, never free text, so a key can never be pasted into this setting. The suggested name comes
     * first even before it is set, and a saved name stays listed when this environment does not define it.
     *
     * @return list<string>
     */
    private function keyOptions(bool|float|int|string|null $raw): array
    {
        $options = [PrivateKeyReference::DEFAULT];

        if (PrivateKeyReference::isReference($raw)) {
            $options[] = (string) $raw;
        }

        foreach ($this->sources->environmentVariableNames() as $name) {
            $options[] = "\${$name}";
        }

        return array_values(array_filter(array_unique($options), fn (string $option): bool => PrivateKeyReference::isReference($option)));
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

    /**
     * @return array{json: string, bytes: int, summary: ?ReportSummary, failure: ?string}
     */
    private function preview(): array
    {
        $result = $this->preview->run();
        $body = $result->exitCode === 0 ? $result->lines[0] : null;
        $report = $body === null ? null : json_decode($body, true);

        if ($body === null || ! is_array($report)) {
            return ['json' => '', 'bytes' => 0, 'summary' => null, 'failure' => implode(PHP_EOL, $result->lines)];
        }

        return [
            'json' => (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'bytes' => strlen($body),
            'summary' => ReportSummary::fromBody($body),
            'failure' => null,
        ];
    }

    /**
     * @return list<array{value: string, label: Message}>
     */
    private static function intervals(bool|float|int|string|null $current): array
    {
        $values = array_map(strval(...), self::INTERVALS);
        $current = $current === null || $current === '' ? (string) AgentSettings::DEFAULT_PUSH_INTERVAL : (string) $current;

        if (! in_array($current, $values, true)) {
            $values[] = $current;
        }

        return array_map(fn (string $value): array => [
            'value' => $value,
            'label' => ctype_digit($value)
                ? StatusOverview::intervalLabel((int) $value)
                : new Message('{reference} (from the environment or another value)', ['reference' => $value]),
        ], $values);
    }
}
