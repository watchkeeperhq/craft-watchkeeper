<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\models;

use craft\base\Model;
use watchkeeperhq\watchkeeper\adapters\ConfigFile;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\services\PrivateKeyReference;
use watchkeeperhq\watchkeeper\services\SettingMessages;

class Settings extends Model
{
    public ?string $dashboardUrl = null;

    public ?string $privateKey = PrivateKeyReference::DEFAULT;

    public float|int|string|null $pushInterval = 3600;

    public bool|int|string|null $webTrigger = true;

    public float|int|string|null $timeout = 10;

    /**
     * Values that are not scalars, from a hand-edited project config or a crafted post, are dropped so they cannot break the site.
     *
     * @param array<array-key, mixed> $values
     * @param bool $safeOnly
     */
    public function setAttributes($values, $safeOnly = true): void
    {
        parent::setAttributes(array_filter($values, fn (mixed $value): bool => $value === null || is_scalar($value)), $safeOnly);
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
        return [[$this->attributes(), $this->validateSetting(...)]];
    }

    // A save checks what the admin entered. A variable's value belongs to each environment, so the page reports it instead.
    private function validateSetting(string $attribute): void
    {
        if (in_array($attribute, $this->overridden(), true) || $this->namesVariable($attribute)) {
            return;
        }

        $message = SettingMessages::invalid((new RuntimeAgentAdapter())->configured($this), $this->privateKey)[$attribute] ?? null;

        if ($message !== null) {
            $this->addError($attribute, $message);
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
