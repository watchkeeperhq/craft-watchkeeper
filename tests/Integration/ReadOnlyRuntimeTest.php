<?php

declare(strict_types=1);

use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\CacheSendCooldown;
use watchkeeperhq\watchkeeper\adapters\PushGateStore;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\jobs\PushJob;
use watchkeeperhq\watchkeeper\tests\Support\DashboardStub;

const READ_ONLY_DASHBOARD_HOST = 'dashboard.test';

const READ_ONLY_UPDATE_DATA = [
    'cms' => ['status' => 'eligible', 'packageName' => 'craftcms/cms', 'releases' => []],
    'plugins' => [],
];

const READ_ONLY_PUSH_CACHE_WRITES = [
    'add ' . PushGateStore::LOCK_KEY,
    'delete ' . PushGateStore::LOCK_KEY,
    'set ' . PushStateReader::LAST_ATTEMPT_KEY,
    'set ' . PushStateReader::LAST_SUCCESS_KEY,
    'set ' . PushGateStore::FAILURES_KEY,
    'set ' . PushStateReader::ATTEMPTS_KEY,
    'set ' . PushStateReader::LAST_REPORT_KEY,
    'set project config cache',
    'set update check cache',
];

/*
 * AD-4's complete side-effect list, per path. Craft refreshes its project config and update caches while the report is
 * built; the web trigger's queue push makes Yii cache the queue table's schema. The control panel paths run the
 * plugin's own code: Generate key touches nothing, Test connection is the forced push, Send report now is the forced push behind a one-minute cooldown entry, the settings page is preview
 * and status (Craft compiles its templates under its mutex and publishes the page's script), and Craft's own plugin-settings save only stages the
 * change under Craft's mutex until Craft writes project config at the end of the request.
 */
const READ_ONLY_ALLOWED = [
    'cron-push' => ['cache' => READ_ONLY_PUSH_CACHE_WRITES, 'sql' => ['read', 'mutex'], 'posts' => 1],
    'forced-push' => ['cache' => READ_ONLY_PUSH_CACHE_WRITES, 'sql' => ['read', 'mutex'], 'posts' => 1],
    'queued-job' => ['cache' => [...READ_ONLY_PUSH_CACHE_WRITES, 'delete ' . PushGateStore::QUEUED_KEY], 'sql' => ['read', 'mutex'], 'posts' => 1],
    'web-trigger' => ['cache' => ['add ' . PushGateStore::QUEUED_KEY, 'set schema cache tag', 'set queue table schema'], 'sql' => ['read', 'queue insert'], 'posts' => 0],
    'preview' => ['cache' => ['set project config cache', 'set update check cache'], 'sql' => ['read'], 'posts' => 0],
    'status' => ['cache' => [], 'sql' => ['read'], 'posts' => 0],
    'keygen' => ['cache' => [], 'sql' => ['read'], 'posts' => 0],
    'cp-generate-key' => ['cache' => [], 'sql' => ['read'], 'posts' => 0],
    'cp-test-connection' => ['cache' => READ_ONLY_PUSH_CACHE_WRITES, 'sql' => ['read', 'mutex'], 'posts' => 1],
    'cp-send-report' => ['cache' => ['add ' . CacheSendCooldown::KEY, ...READ_ONLY_PUSH_CACHE_WRITES], 'sql' => ['read', 'mutex'], 'posts' => 1],
    'cp-settings-page' => ['cache' => ['set project config cache', 'set update check cache'], 'sql' => ['read', 'mutex'], 'posts' => 0],
    'cp-save-settings' => ['cache' => [], 'sql' => ['read', 'mutex'], 'posts' => 0],
];

class ReadOnlyContext
{
    public static ?DashboardStub $stub = null;
}

function readOnlyStub(): DashboardStub
{
    return ReadOnlyContext::$stub ?? throw new RuntimeException('The dashboard stub is not running.');
}

function readOnlyOrigin(): string
{
    return 'https://' . READ_ONLY_DASHBOARD_HOST . ':' . readOnlyStub()->port;
}

function readOnlyKey(): KeyPair
{
    return KeyPair::fromSeed(str_repeat("\x09", SODIUM_CRYPTO_SIGN_SEEDBYTES));
}

/**
 * @return array{status: int, stderr: string, result: array<array-key, mixed>}
 */
function runRecorded(string $path): array
{
    [$status, $stdout, $stderr] = runProcess(
        [
            PHP_BINARY, '-d', 'pcov.enabled=0', __DIR__ . '/../Support/read-only-run.php',
            $path, readOnlyOrigin(), 'http://127.0.0.1:' . readOnlyStub()->port, json_encode(READ_ONLY_UPDATE_DATA, JSON_THROW_ON_ERROR),
        ],
        ['WATCHKEEPER_PRIVATE_KEY' => readOnlyKey()->secretKeyBase64Url(), 'WATCHKEEPER_DASHBOARD_URL' => readOnlyOrigin() . '/base'],
    );

    try {
        return ['status' => $status, 'stderr' => $stderr, 'result' => lastJsonLine($stdout)];
    } catch (JsonException) {
        throw new RuntimeException("The {$path} run printed no result: " . substr($stdout, -2000) . $stderr);
    }
}

/**
 * Classifies one logged SQL statement as AD-4 allows it, or as `other`.
 */
function sqlKind(string $statement): string
{
    $sql = strtolower(trim($statement));

    if (preg_match('/^select\s+pg_(try_)?advisory_lock\(|^select\s+pg_advisory_unlock\(/', $sql) === 1) {
        return 'mutex';
    }

    if (preg_match('/^insert\s+into\s+"?queue"?\s/', $sql) === 1) {
        return 'queue insert';
    }

    if (preg_match('/^(select|show)\s/', $sql) === 1 && preg_match('/\bfor\s+(update|share)\b|\bnextval\(|\bsetval\(|\bpg_advisory/', $sql) !== 1) {
        return 'read';
    }

    return 'other';
}

/**
 * @param array<array-key, mixed> $result
 * @return list<string>
 */
function stringList(array $result, string $key): array
{
    $values = $result[$key] ?? null;

    return is_array($values) ? array_values(array_map(fn (mixed $value): string => is_string($value) ? $value : '?', $values)) : ['missing'];
}

beforeEach(function() {
    // A project config change made earlier in this test process would otherwise keep the settings save path from locking.
    releaseProjectConfigLock();
    ReadOnlyContext::$stub = DashboardStub::start();
});

afterEach(function() {
    ReadOnlyContext::$stub?->stop();
    ReadOnlyContext::$stub = null;
    craftApp()->getDb()->createCommand()->delete('{{%queue}}', ['description' => PushJob::DESCRIPTION])->execute();
});

it('touches nothing beyond the one POST and the allowed cache, mutex and queue calls on every agent path (CAP-11, AD-4, AD-5)', function(string $path) {
    $allowed = READ_ONLY_ALLOWED[$path];
    $database = databaseSnapshot();

    $run = runRecorded($path);

    $result = $run['result'];
    $kinds = array_map(sqlKind(...), stringList($result, 'sql'));
    $requests = readOnlyStub()->requests();
    $posted = stringList($result, 'posted');
    $endpointPath = $posted === [] ? null : parse_url($posted[0], PHP_URL_PATH);
    $changedTables = array_keys(array_diff_assoc(databaseSnapshot(), $database));

    expect($run['status'])->toBe(0)
        ->and($run['stderr'])->toBe('')
        ->and($result['exitCode'] ?? null)->toBe(0)
        ->and($posted)->toHaveCount($allowed['posts'])
        ->and(array_map(fn (array $request): string => "{$request['method']} {$request['uri']}", $requests))->toBe($allowed['posts'] === 1 ? ["POST {$endpointPath}"] : [])
        ->and(stringList($result, 'refusedUrls'))->toBe([])
        ->and($result['craftApiCalls'] ?? null)->toBe(0)
        ->and(array_values(array_diff($kinds, $allowed['sql'])))->toBe([])
        ->and(array_count_values($kinds)['queue insert'] ?? 0)->toBe(in_array('queue insert', $allowed['sql'], true) ? 1 : 0)
        ->and(array_values(array_diff(stringList($result, 'cacheWrites'), $allowed['cache'])))->toBe([])
        ->and(array_values(array_filter(stringList($result, 'fileWrites'), fn (string $write): bool => preg_match('#^\w+ cache/#', $write) !== 1)))->toBe([])
        ->and(stringList($result, 'craftPageWrites') === [] || $path === 'cp-settings-page')->toBeTrue()
        ->and($changedTables)->toBe($path === 'web-trigger' ? ['queue'] : [])
    ;

    foreach ($requests as $request) {
        expect(keysOutsideSchema($request['body'], time()))->toBe([]);
    }
})->with(array_keys(READ_ONLY_ALLOWED));

it('records real traffic, so an empty recording proves nothing was done rather than nothing was watched', function() {
    $push = runRecorded('cron-push')['result'];
    $trigger = runRecorded('web-trigger')['result'];

    expect($push['output'] ?? null)->toBe('Sent.' . PHP_EOL)
        ->and(array_map(sqlKind(...), stringList($push, 'sql')))->toContain('read', 'mutex')
        ->and(stringList($push, 'cacheWrites'))->toContain('set ' . PushStateReader::LAST_SUCCESS_KEY)
        ->and(stringList($push, 'fileWrites'))->not->toBe([])
        ->and(array_map(sqlKind(...), stringList($trigger, 'sql')))->toContain('queue insert')
        ->and(stringList($trigger, 'cacheWrites'))->toContain('add ' . PushGateStore::QUEUED_KEY)
    ;
});

it('classifies only reads, Craft\'s advisory mutex and the queue insert as allowed SQL', function(string $statement, string $kind) {
    expect(sqlKind($statement))->toBe($kind);
})->with([
    'select' => ['SELECT * FROM "plugins"', 'read'],
    'show' => ['SHOW server_version', 'read'],
    'mutex lock' => ['SELECT pg_try_advisory_lock(1, 2)', 'mutex'],
    'mutex unlock' => ['SELECT pg_advisory_unlock(1, 2)', 'mutex'],
    'queue insert' => ['INSERT INTO "queue" ("job") VALUES (1)', 'queue insert'],
    'other insert' => ['INSERT INTO "plugins" ("handle") VALUES (1)', 'other'],
    'update' => ['UPDATE "queue" SET "fail" = true', 'other'],
    'delete' => ['DELETE FROM "queue"', 'other'],
    'select for update' => ['SELECT * FROM "queue" FOR UPDATE', 'other'],
    'sequence bump' => ["SELECT nextval('queue_id_seq')", 'other'],
    'transaction lock' => ['SELECT pg_advisory_xact_lock(1)', 'other'],
    'ddl' => ['CREATE TABLE "a" ("b" int)', 'other'],
]);
