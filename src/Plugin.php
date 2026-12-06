<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper;

use craft\base\Plugin as BasePlugin;
use watchkeeperhq\watchkeeper\adapters\SettingsPage;
use watchkeeperhq\watchkeeper\adapters\StatusWidgetPanel;
use watchkeeperhq\watchkeeper\adapters\WebRequests;
use watchkeeperhq\watchkeeper\models\Settings;

class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.0.0';

    public bool $hasCpSettings = true;

    // Keeps the settings page, Generate key and Test connection usable where allowAdminChanges is false.
    public bool $hasReadOnlyCpSettings = true;

    public function init(): void
    {
        parent::init();

        WebRequests::fireWebTriggerAfterEach();
        StatusWidgetPanel::register();
    }

    public function getSettingsResponse(): mixed
    {
        return SettingsPage::response($this, false);
    }

    public function getReadOnlySettingsResponse(): mixed
    {
        return SettingsPage::response($this, true);
    }

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return SettingsPage::html($this, false);
    }
}
