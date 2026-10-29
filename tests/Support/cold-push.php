<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\console\controllers\PushController;
use watchkeeperhq\watchkeeper\jobs\PushJob;
use watchkeeperhq\watchkeeper\models\Settings;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\tests\Support\LoopbackTransport;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;
use watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache;

require __DIR__ . '/../bootstrap.php';

[$httpsOrigin, $httpOrigin, $updateData, $mode] = array_map(fn (mixed $argument): string => is_string($argument) ? $argument : '', array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1, 4)) + ['', '', '', ''];

$app = Craft::$app;

if (! $app instanceof craft\console\Application) {
    exit(2);
}

$plugin = $app->getPlugins()->getPlugin('watchkeeper');
$settings = $plugin instanceof Plugin ? $plugin->getSettings() : null;

if (! $plugin instanceof Plugin || ! $settings instanceof Settings) {
    exit(2);
}

$cache = new WriteTrackingCache();
$app->set('api', new OfflineApi());
$app->set('cache', $cache);
$cache->set($app->getUpdates()->cacheKey, json_decode($updateData, true, 512, JSON_THROW_ON_ERROR), 86400);
$cache->writes = [];
$settings->setAttributes(['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL'], false);

$controller = new class ('push', $plugin) extends PushController {
    public string $output = '';

    public ?HttpTransport $loopback = null;

    public function stdout($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }

    public function stderr($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }

    protected function transport(): HttpTransport
    {
        return $this->loopback ?? parent::transport();
    }
};
$job = new class () extends PushJob {
    public ?HttpTransport $loopback = null;

    protected function transport(): HttpTransport
    {
        return $this->loopback ?? parent::transport();
    }
};
$controller->loopback = $job->loopback = new LoopbackTransport($httpsOrigin, $httpOrigin);

if ($mode === 'job') {
    $cache->set('watchkeeper.queued', true, 3600);
    $cache->writes = [];
    $job->execute($app->getQueue());
    $exitCode = 0;
} else {
    $exitCode = $controller->actionIndex();
}

echo PHP_EOL, json_encode([
    'exitCode' => $exitCode,
    'output' => $controller->output,
    'writes' => $cache->writes,
], JSON_THROW_ON_ERROR), PHP_EOL;
