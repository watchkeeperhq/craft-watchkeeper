<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\helpers\App;
use RuntimeException;
use SensitiveParameter;
use watchkeeperhq\watchkeeper\models\Settings;
use watchkeeperhq\watchkeeper\Plugin;

class RuntimeAgentAdapter implements AgentAdapter
{
    public const HANDLE = 'watchkeeper';

    public const UNUSABLE = "\0unusable";

    private const LONE_REFERENCE = '/^\$(?:(\w+)|\{(\w+)\})$/D';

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

        return new ConfiguredSettings(
            dashboardUrl: $this->parse($settings->dashboardUrl),
            privateKey: $this->parse($settings->privateKey),
            pushInterval: $this->parse($settings->pushInterval),
            webTrigger: $this->parse($settings->webTrigger),
            timeout: $this->parse($settings->timeout),
        );
    }

    public function version(): string
    {
        return $this->plugin()->getVersion();
    }

    private function parse(#[SensitiveParameter] bool|float|int|string|null $value): bool|float|int|string|null
    {
        if (! is_string($value)) {
            return $value;
        }

        if (preg_match(self::LONE_REFERENCE, $value, $matches) === 1) {
            return $this->resolve($matches[2] ?? $matches[1]);
        }

        return App::parseEnv($value);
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
