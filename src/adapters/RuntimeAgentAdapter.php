<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\helpers\App;
use RuntimeException;
use SensitiveParameter;
use watchkeeperhq\watchkeeper\models\Settings;
use watchkeeperhq\protocol\schema\Environment;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\services\AgentSettings;
use watchkeeperhq\watchkeeper\services\PrivateKeyReference;
use watchkeeperhq\watchkeeper\services\ProtocolValues;

class RuntimeAgentAdapter implements AgentAdapter
{
    public const HANDLE = 'watchkeeper';

    public const UNUSABLE = "\0unusable";

    public const LONE_REFERENCE = '/^\$(?:(\w+)|\{(\w+)\})$/D';

    public function __construct(
        private readonly ?Plugin $plugin = null,
    ) {
    }

    public function settings(): ConfiguredSettings
    {
        $settings = $this->plugin()->getSettings();

        if (! $settings instanceof Settings) {
            throw new RuntimeException('The plugin has no settings.');
        }

        return $this->configured($settings);
    }

    public function configured(Settings $settings): ConfiguredSettings
    {
        return new ConfiguredSettings(
            dashboardUrl: $this->dashboardUrl($settings),
            privateKey: $this->privateKey($settings->privateKey),
            pushInterval: $this->parse($settings->pushInterval),
            webTrigger: $this->parse($settings->webTrigger),
            timeout: $this->parse($settings->timeout),
        );
    }

    public function version(): string
    {
        return $this->plugin()->getVersion();
    }

    public static function isProduction(): bool
    {
        return ProtocolValues::environment(CraftApplication::current()->env) === Environment::Production;
    }

    // Watchkeeper Cloud is the default in production only, so a dev or staging copy never reports to it unless told to.
    // A dashboard URL set in a config file, even to an empty variable, still wins.
    private function dashboardUrl(Settings $settings): bool|float|int|string|null
    {
        $value = $settings->dashboardUrl;

        if (($value === null || $value === '') && self::isProduction() && ! in_array('dashboardUrl', $settings->overridden(), true)) {
            return AgentSettings::CLOUD_DASHBOARD_URL;
        }

        return $this->parse($value);
    }

    // Only a lone `$NAME` is accepted, from every source, so a literal key is refused rather than used.
    private function privateKey(#[SensitiveParameter] ?string $value): bool|float|int|string|null
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $name = PrivateKeyReference::variableName($value);

        return $name === null ? self::UNUSABLE : $this->resolve($name);
    }

    // Only a whole value names a variable; Craft's interpolation of references and aliases inside a value is not used, so
    // no setting can copy an environment value into the dashboard URL or the control panel.
    private function parse(#[SensitiveParameter] bool|float|int|string|null $value): bool|float|int|string|null
    {
        if (! is_string($value) || preg_match(self::LONE_REFERENCE, $value, $matches) !== 1) {
            return $value;
        }

        return $this->resolve($matches[2] ?? $matches[1]);
    }

    // App::parseEnv() turns `false`, `null` and empty values into null, which would silently fall back to a default.
    private function resolve(string $name): bool|float|int|string|null
    {
        $value = App::env($name);

        if ($value === null) {
            return $this->isDefined($name) ? self::UNUSABLE : null;
        }

        return is_scalar($value) ? $value : self::UNUSABLE;
    }

    private function isDefined(string $name): bool
    {
        return array_key_exists($name, $_SERVER) || getenv($name) !== false;
    }

    private function plugin(): Plugin
    {
        $plugin = $this->plugin ?? CraftApplication::current()->getPlugins()->getPlugin(self::HANDLE);

        return $plugin instanceof Plugin ? $plugin : throw new RuntimeException('The plugin is not loaded.');
    }
}
