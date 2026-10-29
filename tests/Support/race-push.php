<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\RuntimePush;
use watchkeeperhq\watchkeeper\jobs\PushJob;
use watchkeeperhq\watchkeeper\models\Settings;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\services\PushResult;
use watchkeeperhq\watchkeeper\tests\Support\LoopbackTransport;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;

require __DIR__ . '/../bootstrap.php';

[$mode, $startAt, $httpsOrigin, $httpOrigin] = array_map(fn (mixed $argument): string => is_string($argument) ? $argument : '', array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1, 4)) + ['', '', '', ''];

$app = Craft::$app;

if (! $app instanceof craft\console\Application) {
    exit(2);
}

$plugin = $app->getPlugins()->getPlugin('watchkeeper');
$settings = $plugin instanceof Plugin ? $plugin->getSettings() : null;

if (! $settings instanceof Settings) {
    exit(2);
}

$app->set('api', new OfflineApi());
$settings->setAttributes(['dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL'], false);
$transport = new LoopbackTransport($httpsOrigin, $httpOrigin);

// Every process boots first, then all start the push at the same moment; a process that boots too late says so.
$onTime = microtime(true) < (float) $startAt;

while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

if ($mode === 'job') {
    $job = new class () extends PushJob {
        public ?HttpTransport $loopback = null;

        public ?PushResult $result = null;

        protected function push(): PushResult
        {
            return $this->result = parent::push();
        }

        protected function transport(): HttpTransport
        {
            return $this->loopback ?? parent::transport();
        }
    };
    $job->loopback = $transport;
    $job->execute($app->getQueue());
    $outcome = $job->result?->outcome->value;
} else {
    $outcome = RuntimePush::scheduler($transport)->run(false)->outcome->value;
}

echo PHP_EOL, json_encode(['onTime' => $onTime, 'outcome' => $outcome], JSON_THROW_ON_ERROR), PHP_EOL;
