<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use Craft;
use craft\console\Application as ConsoleApplication;
use craft\web\Application as WebApplication;
use RuntimeException;

class CraftApplication
{
    public static function current(): WebApplication|ConsoleApplication
    {
        $app = Craft::$app;

        if ($app instanceof WebApplication || $app instanceof ConsoleApplication) {
            return $app;
        }

        throw new RuntimeException('Craft is not booted.');
    }
}
