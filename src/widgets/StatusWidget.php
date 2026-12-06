<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\widgets;

use craft\base\Widget;
use watchkeeperhq\watchkeeper\adapters\StatusWidgetPanel;
use watchkeeperhq\watchkeeper\adapters\Translations;

/**
 * Reporting status on Craft's dashboard, for admins only. It reads the status and last report the agent already keeps
 * in Craft's cache and sends no request of its own.
 */
class StatusWidget extends Widget
{
    public static function displayName(): string
    {
        return Translations::t('Watchkeeper');
    }

    public static function isSelectable(): bool
    {
        return StatusWidgetPanel::viewerIsAdmin() && parent::isSelectable();
    }

    public static function icon(): ?string
    {
        return StatusWidgetPanel::ICON;
    }

    protected static function allowMultipleInstances(): bool
    {
        return false;
    }

    public function getBodyHtml(): ?string
    {
        return StatusWidgetPanel::viewerIsAdmin() ? StatusWidgetPanel::html() : null;
    }
}
