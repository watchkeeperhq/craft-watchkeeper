<?php

declare(strict_types=1);

use craft\console\Application;

require __DIR__ . '/../vendor/autoload.php';

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '5432';
$database = getenv('DB_DATABASE') ?: 'watchkeeper_agent_test';

foreach ([
    'CRAFT_BASE_PATH' => __DIR__ . '/_craft',
    'CRAFT_VENDOR_PATH' => dirname(__DIR__) . '/vendor',
    'CRAFT_ENVIRONMENT' => 'test',
    'CRAFT_APP_ID' => 'CraftCMS--watchkeeper-agent-test',
    'CRAFT_LICENSE_KEY' => str_repeat('0', 250),
    'DB_HOST' => $host,
    'DB_PORT' => $port,
    'DB_DATABASE' => $database,
] as $name => $value) {
    putenv("$name=$value");
    $_SERVER[$name] = $_ENV[$name] = $value;
}

if (preg_match('/^[a-z0-9_]{1,58}_test$/', $database) !== 1) {
    fwrite(STDERR, "Refusing DB_DATABASE=$database: use lowercase letters, digits and underscores, ending in _test.\n");

    exit(1);
}

try {
    $server = new PDO("pgsql:host=$host;port=$port;dbname=postgres", 'watchkeeper', 'watchkeeper', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (PDOException $exception) {
    fwrite(STDERR, "Cannot reach Postgres at DB_HOST=$host:$port: {$exception->getMessage()}\n");

    exit(1);
}

$exists = $server->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
$exists->execute([$database]);

if ($exists->fetchColumn() === false) {
    try {
        $server->exec("CREATE DATABASE \"$database\"");
    } catch (PDOException $exception) {
        if ($exception->getCode() !== '42P04') {
            throw $exception;
        }
    }
}

$appType = 'console';

/** @var Application $app */
$app = require dirname(__DIR__) . '/vendor/craftcms/cms/bootstrap/console.php';

if (! $app->getIsInstalled(true)) {
    $projectConfig = __DIR__ . '/_craft/config/project';

    foreach (glob("$projectConfig/*") ?: [] as $file) {
        unlink($file);
    }

    $exitCode = $app->runAction('install/craft', [
        'email' => 'test@example.com',
        'username' => 'admin',
        'password' => 'watchkeeper-test-password',
        'siteName' => 'Watchkeeper test',
        'siteUrl' => 'https://watchkeeper.test',
        'language' => 'en-US',
        'interactive' => false,
    ]);

    if ($exitCode !== 0) {
        fwrite(STDERR, "Craft install failed. Drop the $database database and run again.\n");

        exit(1);
    }
}

if (! $app->getPlugins()->isPluginInstalled('watchkeeper')) {
    $app->getPlugins()->installPlugin('watchkeeper');

    // Craft saves project config changes at the end of a request, which a test run never reaches.
    $app->getProjectConfig()->flush();
}
