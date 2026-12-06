<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\helpers\App;
use RuntimeException;
use watchkeeperhq\watchkeeper\models\Settings;
use watchkeeperhq\watchkeeper\Plugin;

class RuntimeOnboardingSources implements OnboardingSources
{
    private const REQUEST_VARIABLE = '/^(HTTP_|REQUEST_|QUERY_|SCRIPT_|SERVER_|REMOTE_|DOCUMENT_|CONTENT_|PATH_INFO|PATH_TRANSLATED|PHP_SELF|PHP_AUTH_|GATEWAY_INTERFACE|REDIRECT_|ORIG_|FCGI_|HTTPS$|AUTH_TYPE|CONTEXT_|argv$|argc$)/';

    public function __construct(
        private readonly Plugin $plugin,
    ) {
    }

    public function rawSettings(): array
    {
        $settings = $this->settings();

        return [
            'dashboardUrl' => $settings->dashboardUrl,
            'privateKey' => $settings->privateKey,
            'pushInterval' => $settings->pushInterval,
            'webTrigger' => $settings->webTrigger,
            'timeout' => $settings->timeout,
        ];
    }

    public function overriddenSettings(): array
    {
        return $this->settings()->overridden();
    }

    public function errorsFromLastSave(): array
    {
        $errors = [];

        foreach ($this->settings()->getErrors() as $name => $messages) {
            $errors[(string) $name] = array_values(array_map(strval(...), $messages));
        }

        return $errors;
    }

    // Names only, as Craft's own autosuggest would otherwise print each variable's value as a hint. Values the web server
    // fills in from the request are left out, because a visitor controls them.
    public function environmentVariableNames(): array
    {
        $names = [];

        foreach (array_keys($_SERVER) as $name) {
            if (is_string($name) && preg_match(self::REQUEST_VARIABLE, $name) !== 1 && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1 && is_scalar(App::env($name))) {
                $names[] = $name;
            }
        }

        sort($names);

        return $names;
    }

    public function siteName(): ?string
    {
        return CraftApplication::current()->getSites()->getPrimarySite()->getName();
    }

    public function siteBaseUrl(): ?string
    {
        return CraftApplication::current()->getSites()->getPrimarySite()->getBaseUrl();
    }

    public function sendCooldownStartedAt(): ?int
    {
        return (new CacheSendCooldown())->startedAt();
    }

    private function settings(): Settings
    {
        $settings = $this->plugin->getSettings();

        return $settings instanceof Settings ? $settings : throw new RuntimeException('The plugin has no settings.');
    }
}
