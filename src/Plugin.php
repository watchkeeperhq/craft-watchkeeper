<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper;

use craft\base\Plugin as BasePlugin;
use watchkeeperhq\watchkeeper\adapters\ConfigFile;
use watchkeeperhq\watchkeeper\adapters\WebRequests;
use watchkeeperhq\watchkeeper\models\Settings;

class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.0.0';

    public function init(): void
    {
        parent::init();

        WebRequests::fireWebTriggerAfterEach();
    }

    /**
     * Craft also passes settings from project config and config/app.php; only config/watchkeeper.php and env count.
     *
     * @param array<array-key, mixed> $settings
     */
    public function setSettings(array $settings): void
    {
    }

    // Settings are never saved, so no key or URL ever lands in project config.
    public function beforeSaveSettings(): bool
    {
        return false;
    }

    protected function createSettingsModel(): Settings
    {
        $settings = new Settings();
        $settings->setAttributes(ConfigFile::settings($this->handle), false);

        return $settings;
    }
}
