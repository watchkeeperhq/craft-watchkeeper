<?php

declare(strict_types=1);

use craft\elements\User;
use craft\web\Application;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\tests\Support\RecordingTransport;
use watchkeeperhq\watchkeeper\tests\Support\TestOnboardingController;

/*
 * Sends one real web request through Craft's own routing, sign-in, CSRF and error handling. The page goes to standard
 * output as Craft sends it, then one last line of JSON describes the response. Argument: a JSON object with method,
 * uri, user (admin, editor or none), csrf, json and failWhileHoldingKey. Database changes are rolled back.
 */

// Craft's test environment ends a request by exception instead of exit, so the result can still be printed.
define('YII_ENV', 'test');

$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
/** @var array{method: string, uri: string, user: string, csrf: bool, json: bool, failWhileHoldingKey?: bool} $request */
$request = json_decode(is_string($arguments[1] ?? null) ? $arguments[1] : '{}', true, 512, JSON_THROW_ON_ERROR);

$_SERVER = [
    ...$_SERVER,
    'REQUEST_METHOD' => $request['method'],
    'REQUEST_URI' => $request['uri'],
    'SCRIPT_NAME' => '/index.php',
    'SCRIPT_FILENAME' => __DIR__ . '/../_craft/web/index.php',
    'PHP_SELF' => '/index.php',
    'HTTP_HOST' => 'watchkeeper.test',
    'SERVER_NAME' => 'watchkeeper.test',
    'SERVER_PORT' => '443',
    'HTTPS' => 'on',
];
$_SERVER['QUERY_STRING'] = (string) parse_url($request['uri'], PHP_URL_QUERY);
parse_str($_SERVER['QUERY_STRING'], $_GET);
putenv('WATCHKEEPER_TEST_WEB_APPLICATION=1');

$app = require __DIR__ . '/../bootstrap.php';

if (! $app instanceof Application) {
    exit(2);
}

$transaction = $app->getDb()->beginTransaction();
$identity = null;

if ($request['user'] === 'admin') {
    $identity = User::find()->admin()->one();
}

// Craft Solo allows one user account, so the signed-in non-admin exists only in memory.
if ($request['user'] === 'editor') {
    $identity = new User(['id' => 999999, 'username' => 'cp-request-editor', 'email' => 'cp-request-editor@example.com', 'admin' => false]);
}

if ($identity instanceof User) {
    $app->getUser()->setIdentity($identity);
}

$webRequest = $app->getRequest();

if ($request['json']) {
    $webRequest->getHeaders()->set('Accept', 'application/json');
}

if ($request['csrf']) {
    $webRequest->getHeaders()->set($webRequest->csrfHeader, $webRequest->getCsrfToken());
}

$heldKey = null;
$plugin = $app->getPlugins()->getPlugin('watchkeeper');

if ($plugin instanceof Plugin) {
    $plugin->controllerMap['onboarding'] = [
        'class' => TestOnboardingController::class,
        'transportUnderTest' => new RecordingTransport(),
        'whileHoldingKey' => ($request['failWhileHoldingKey'] ?? false) ? function(#[SensitiveParameter] string $key) use (&$heldKey): void {
            $heldKey = $key;

            throw new RuntimeException("Could not encode {$key}");
        } : null,
    ];
}

$logs = glob($app->getPath()->getLogPath() . '/*.log') ?: [];
$logSizes = array_combine($logs, array_map(fn (string $log): int => (int) filesize($log), $logs));

$escaped = null;

try {
    $app->run();
} catch (Throwable $thrown) {
    $escaped = $thrown::class;
    $app->getErrorHandler()->handleException($thrown);
}

Yii::getLogger()->flush(true);
$transaction->rollBack();

$newLogText = '';

foreach (glob($app->getPath()->getLogPath() . '/*.log') ?: [] as $log) {
    clearstatcache(true, $log);
    $newLogText .= (string) file_get_contents($log, false, null, $logSizes[$log] ?? 0);
}

$response = $app->getResponse();
$headers = $response->getHeaders();

echo PHP_EOL, json_encode([
    'status' => $response->getStatusCode(),
    'location' => $headers->get('Location'),
    'cacheControl' => $headers->get('Cache-Control'),
    'pragma' => $headers->get('Pragma'),
    'heldKey' => $heldKey,
    'escaped' => $escaped,
    'newLogText' => $newLogText,
    'sessionStarted' => session_status() === PHP_SESSION_ACTIVE,
    'flashes' => $app->getSession()->getIsActive() ? $app->getSession()->getAllFlashes() : [],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
