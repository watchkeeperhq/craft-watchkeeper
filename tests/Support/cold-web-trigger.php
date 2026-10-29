<?php

declare(strict_types=1);

use craft\web\Application;
use watchkeeperhq\watchkeeper\tests\Support\OrderRecordingQueue;
use watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache;
use yii\web\Response;

$_SERVER = [
    ...$_SERVER,
    'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => '/actions/app/health-check',
    'SCRIPT_NAME' => '/index.php',
    'SCRIPT_FILENAME' => __DIR__ . '/../_craft/web/index.php',
    'PHP_SELF' => '/index.php',
    'HTTP_HOST' => 'watchkeeper.test',
    'SERVER_NAME' => 'watchkeeper.test',
    'SERVER_PORT' => '443',
    'HTTPS' => 'on',
];
putenv('WATCHKEEPER_TEST_WEB_APPLICATION=1');

$app = require __DIR__ . '/../bootstrap.php';

if (! $app instanceof Application) {
    exit(2);
}

$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$writes = new WriteTrackingCache();
$schema = $app->getDb()->getSchema();
$schemaKey = $writes->buildKey((fn (string $name): mixed => $this->getCacheKey($name))->call($schema, $schema->getRawTableName('{{%queue}}')));
$schemaTagKey = $writes->buildKey([yii\caching\TagDependency::class, (fn (): string => $this->getCacheTag())->call($schema)]);
$queuedKey = $writes->buildKey('watchkeeper.queued');
$jobs = fn (): int => (int) (new craft\db\Query())->from('{{%queue}}')->count();
$before = $jobs();
$queue = new OrderRecordingQueue();
$app->set('queue', $queue);
$app->set('cache', $writes);

if (($arguments[1] ?? '') === 'not-due') {
    $writes->set('watchkeeper.lastAttempt', time() - 60);
}

$writes->writes = [];
$events = [];
$app->getResponse()->on(Response::EVENT_AFTER_PREPARE, function() use ($app, &$events, $jobs, $before): void {
    $app->getResponse()->content = OrderRecordingQueue::PAGE;
    $events[] = 'prepared, jobs queued: ' . ($jobs() - $before);
});

ob_start();
$exitStatus = $app->run();
$page = (string) ob_get_clean();

echo PHP_EOL, json_encode([
    'console' => $app->getRequest()->getIsConsoleRequest(),
    'status' => $app->getResponse()->getStatusCode(),
    'exitStatus' => $exitStatus,
    'page' => $page,
    'events' => $events,
    'pageWrittenAtPush' => $queue->pageWrittenAtPush,
    'queued' => $jobs() - $before,
    'writes' => str_replace([$queuedKey, $schemaKey, $schemaTagKey], ['watchkeeper.queued', 'queue table schema', 'schema cache tag'], $writes->writes),
], JSON_THROW_ON_ERROR), PHP_EOL;
