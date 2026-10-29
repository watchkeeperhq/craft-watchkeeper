<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\adapters\RuntimeHealthAdapter;
use watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache;

require __DIR__ . '/../bootstrap.php';

$app = Craft::$app;

if (! $app instanceof craft\console\Application) {
    exit(2);
}

$app->set('cache', new WriteTrackingCache());
$health = new RuntimeHealthAdapter();

echo PHP_EOL, json_encode([$health->pendingProjectConfigChanges(), $health->pendingProjectConfigChanges()], JSON_THROW_ON_ERROR), PHP_EOL;
