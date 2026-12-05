<?php

declare(strict_types=1);

use craft\console\Application;

require __DIR__ . '/../vendor/autoload.php';

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '5432';
$database = getenv('DB_DATABASE') ?: 'watchkeeper_agent_test';

if (preg_match('/^[a-z0-9_]{1,58}_test$/', $database) !== 1) {
    fwrite(STDERR, "Refusing DB_DATABASE=$database: use lowercase letters, digits and underscores, ending in _test.\n");

    exit(1);
}

foreach ([
    'CRAFT_BASE_PATH' => __DIR__ . '/_craft',
    'CRAFT_VENDOR_PATH' => dirname(__DIR__) . '/vendor',
    'CRAFT_STORAGE_PATH' => __DIR__ . "/_craft/storage/$database",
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

$site = new PDO("pgsql:host=$host;port=$port;dbname=$database", 'watchkeeper', 'watchkeeper', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$infoTable = $site->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'info'");
$installed = $infoTable !== false && (int) $infoTable->fetchColumn() === 1;

if ($installed) {
    $infoRow = $site->query('SELECT COUNT(*) FROM public.info WHERE id = 1');
    $installed = $infoRow !== false && (int) $infoRow->fetchColumn() === 1;
}

$site = null;

// Project config and storage left by an earlier database of the same name must not leak into a fresh install.
if (! $installed) {
    craft\helpers\FileHelper::removeDirectory(__DIR__ . "/_craft/config/project/$database");
    craft\helpers\FileHelper::removeDirectory(__DIR__ . "/_craft/storage/$database");
}

// A cold web-request test boots Craft's web application instead; the console run has installed everything by then.
if (getenv('WATCHKEEPER_TEST_WEB_APPLICATION') === '1') {
    return require dirname(__DIR__) . '/vendor/craftcms/cms/bootstrap/web.php';
}

$appType = 'console';

/** @var Application $app */
$app = require dirname(__DIR__) . '/vendor/craftcms/cms/bootstrap/console.php';

if (! $app->getIsInstalled(true)) {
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

// A database installed under an older Craft answers every web request with 503 until Craft's migrations run.
if ($app->getUpdates()->getIsCraftUpdatePending() && $app->runAction('up', ['interactive' => false]) !== 0) {
    fwrite(STDERR, "Craft migrations failed. Drop the $database database and run again.\n");

    exit(1);
}

// The installer leaves a field version without Craft's current prefix, so a site's first request writes a new one to
// the info table. Settle it here, so the read-only proofs measure the agent and not Craft's one-time setup.
if ($app->getFields()->getFieldVersion() === null) {
    $app->getFields()->updateFieldVersion();
}

// Craft picks its mutex backend when the component is first built, and before installation that is a NullMutex that
// never blocks. Rebuild it now that Craft is installed, as on a real site, so the claim tests use database locks.
$app->set('mutex', $app->getComponents()['mutex']);

// Yii writes a table's structure to the schema cache the first time a process reads it, and Craft 5.12's queries read
// more tables. Whether that lands inside a measured step depended on test order, so read every table once up front.
$app->getDb()->getSchema()->getTableSchemas();

// Craft creates its compiled templates folder on a site's first page render. Create it here too, so whichever proof
// renders first does not see that one-time folder.
$app->getPath()->getCompiledTemplatesPath();

if (! $app->getPlugins()->isPluginInstalled('watchkeeper')) {
    $app->getPlugins()->installPlugin('watchkeeper');

    // Craft saves project config changes at the end of a request, which a test run never reaches.
    $app->getProjectConfig()->flush();
}
