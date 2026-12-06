<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\models;

use craft\base\Model;
use watchkeeperhq\watchkeeper\adapters\ConfigFile;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\adapters\Translations;
use watchkeeperhq\watchkeeper\services\AgentSettings;
use watchkeeperhq\watchkeeper\services\Message;
use watchkeeperhq\watchkeeper\services\PrivateKeyReference;
use watchkeeperhq\watchkeeper\services\SettingMessages;

class Settings extends Model
{
    // Form-only inputs of the settings page, turned into settings here and never saved under their own names.
    public const DASHBOARD_CHOICE = 'dashboardType';

    public const WEB_TRIGGER_SWITCH = 'webTriggerSwitch';

    public const CLOUD = 'cloud';

    public const SELF_HOSTED = 'self-hosted';

    public ?string $dashboardUrl = null;

    public ?string $privateKey = PrivateKeyReference::DEFAULT;

    public float|int|string|null $pushInterval = 3600;

    public bool|int|string|null $webTrigger = true;

    public float|int|string|null $timeout = 10;

    private bool $selfHostedChosen = false;

    /**
     * Values that are not scalars, from a hand-edited project config or a crafted post, are dropped so they cannot break the site.
     *
     * @param array<array-key, mixed> $values
     * @param bool $safeOnly
     */
    public function setAttributes($values, $safeOnly = true): void
    {
        $values = array_filter($values, fn (mixed $value): bool => $value === null || is_scalar($value));
        $choice = $values[self::DASHBOARD_CHOICE] ?? null;
        $this->selfHostedChosen = $choice === self::SELF_HOSTED;

        if ($choice === self::CLOUD) {
            $values['dashboardUrl'] = AgentSettings::CLOUD_DASHBOARD_URL;
        }

        // Craft's lightswitch posts an empty value when off, which the setting would read as its default, on.
        if (array_key_exists(self::WEB_TRIGGER_SWITCH, $values)) {
            $values['webTrigger'] = $values[self::WEB_TRIGGER_SWITCH] === '1';
        }

        unset($values[self::DASHBOARD_CHOICE], $values[self::WEB_TRIGGER_SWITCH]);

        parent::setAttributes($values, $safeOnly);
    }

    /**
     * Craft saves only these into project config, so a value set in config/watchkeeper.php is never copied there.
     *
     * @return array<array-key, mixed>
     */
    public function fields(): array
    {
        return array_diff_key(parent::fields(), array_flip($this->overridden()));
    }

    /**
     * Craft saves only the posted names to project config, replacing what was there. Each settings page step posts only
     * its own fields, so every setting that is not overridden is saved each time.
     *
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $expand
     * @param bool $recursive
     * @return array<array-key, mixed>
     */
    public function toArray(array $fields = [], array $expand = [], $recursive = true): array
    {
        return parent::toArray([], $expand, $recursive);
    }

    /**
     * @return list<string>
     */
    public function overridden(): array
    {
        return array_values(array_intersect($this->attributes(), ConfigFile::overriddenNames(RuntimeAgentAdapter::HANDLE)));
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function defineRules(): array
    {
        return [[$this->attributes(), $this->validateSetting(...), 'skipOnEmpty' => false]];
    }

    // A save checks what the admin entered. A variable's value belongs to each environment, so the page reports it instead.
    private function validateSetting(string $attribute): void
    {
        if (in_array($attribute, $this->overridden(), true)) {
            return;
        }

        if ($attribute === 'dashboardUrl' && $this->selfHostedChosen && ($this->dashboardUrl === null || $this->dashboardUrl === '')) {
            $this->addError($attribute, Translations::t(SettingMessages::SELF_HOSTED_WITHOUT_URL));

            return;
        }

        if ($this->namesVariable($attribute)) {
            return;
        }

        $message = SettingMessages::invalidMessages((new RuntimeAgentAdapter())->configured($this), $this->privateKey)[$attribute] ?? null;

        if ($message instanceof Message) {
            $this->addError($attribute, Translations::message($message));
        }
    }

    private function namesVariable(string $attribute): bool
    {
        $value = match ($attribute) {
            'dashboardUrl' => $this->dashboardUrl,
            'privateKey' => $this->privateKey,
            'pushInterval' => $this->pushInterval,
            'webTrigger' => $this->webTrigger,
            default => $this->timeout,
        };

        if ($attribute === 'privateKey') {
            return PrivateKeyReference::isReference($value);
        }

        return is_string($value) && preg_match(RuntimeAgentAdapter::LONE_REFERENCE, $value) === 1;
    }
}
