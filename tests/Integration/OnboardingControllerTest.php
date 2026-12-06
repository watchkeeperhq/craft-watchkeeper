<?php

declare(strict_types=1);

use craft\services\ProjectConfig;
use craft\services\Updates;
use craft\web\Response;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\CacheSendCooldown;
use watchkeeperhq\watchkeeper\adapters\PushGateStore;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\adapters\SettingsPage;
use watchkeeperhq\watchkeeper\controllers\OnboardingController;
use watchkeeperhq\watchkeeper\tests\Support\CapturedLog;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;
use watchkeeperhq\watchkeeper\tests\Support\OnboardingRequests;
use watchkeeperhq\watchkeeper\tests\Support\RecordingTransport;
use watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\ServerErrorHttpException;

class OnboardingContext
{
    public static ?CapturedLog $log = null;
}

function onboardingLog(): CapturedLog
{
    return OnboardingContext::$log ?? throw new RuntimeException('No captured log.');
}

function onboardingSiteKey(): KeyPair
{
    return KeyPair::fromSeed(str_repeat("\x0d", SODIUM_CRYPTO_SIGN_SEEDBYTES));
}

/**
 * @param array{method?: string, json?: bool, cp?: bool, user?: ?\craft\elements\User, transport?: \watchkeeperhq\watchkeeper\adapters\HttpTransport, whileHoldingKey?: Closure(string): void, keyPair?: Closure(): KeyPair} $options
 * @param array<string, bool|float|int|string|null> $settings
 */
function onboarding(string $action, array $options = [], array $settings = [], ?string $key = null): Response|Throwable
{
    return withEnvironment(
        ['WATCHKEEPER_PRIVATE_KEY' => $key ?? onboardingSiteKey()->secretKeyBase64Url()],
        fn (): Response|Throwable => withPluginSettings($settings, fn (): Response|Throwable => OnboardingRequests::run(loadedPlugin(), $action, $options)),
    );
}

/**
 * @return array<array-key, mixed>
 */
function jsonBody(Response|Throwable $response): array
{
    return $response instanceof Response && is_array($response->data) ? $response->data : throw new RuntimeException('No JSON response.');
}

/**
 * @template T
 *
 * @param Closure(): T $callback
 * @return T
 */
function withAdminChanges(bool $allowed, Closure $callback): mixed
{
    $general = craftApp()->getConfig()->getGeneral();
    $previous = $general->allowAdminChanges;
    $general->allowAdminChanges = $allowed;

    try {
        return $callback();
    } finally {
        $general->allowAdminChanges = $previous;
    }
}

/**
 * The site's files, leaving out the templates Craft compiles the first time the settings page is shown.
 *
 * @return array<string, string>
 */
function siteFilesWithoutCompiledTemplates(): array
{
    return array_filter(siteFilesSnapshot(), fn (string $path): bool => ! str_contains($path, '/runtime/compiled_templates/'), ARRAY_FILTER_USE_KEY);
}

/**
 * Every scalar argument in the trace, as an error page or a log that prints arguments would show them.
 *
 * @return list<string>
 */
function traceArguments(Throwable $thrown): array
{
    $scalars = [];
    $arguments = array_map(fn (array $frame): array => $frame['args'] ?? [], $thrown->getTrace());

    array_walk_recursive($arguments, function(mixed $value) use (&$scalars): void {
        if (is_scalar($value)) {
            $scalars[] = (string) $value;
        }
    });

    return $scalars;
}

/**
 * @return array<string, string>
 */
function connectedSettings(): array
{
    return ['dashboardUrl' => 'https://dashboard.example.com/base'];
}

beforeEach(function() {
    CraftComponents::save(['api', 'cache', 'updates']);
    craftApp()->set('api', new OfflineApi());
    craftApp()->set('cache', new WriteTrackingCache());
    craftApp()->set('updates', new Updates());
    craftCache()->set(craftApp()->getUpdates()->cacheKey, ['cms' => ['status' => 'eligible', 'releases' => []], 'plugins' => []], 86400);
    trackingCache()->writes = [];
    OnboardingContext::$log = new CapturedLog('web', true);
});

afterEach(function() {
    OnboardingContext::$log?->restore();
    OnboardingContext::$log = null;
    CraftComponents::restore();
});

it('generates a key pair and returns it once, in a no-store JSON body (CAP-1, AD-4)', function() {
    $response = onboarding('generate-key');
    $body = jsonBody($response);
    $privateKey = is_string($body['privateKey'] ?? null) ? $body['privateKey'] : '';
    $keyPair = KeyPair::fromSecretKey($privateKey);

    expect($response instanceof Response ? $response->getHeaders()->get('Cache-Control') : null)->toBe('no-store')
        ->and($response instanceof Response ? $response->getHeaders()->get('Pragma') : null)->toBe('no-cache')
        ->and($response instanceof Response ? $response->format : null)->toBe(Response::FORMAT_JSON)
        ->and(array_keys($body))->toBe(['privateKey', 'publicKey', 'fingerprint'])
        ->and($body['publicKey'])->toBe($keyPair->publicKeyBase64Url())
        ->and($body['fingerprint'])->toBe($keyPair->keyId()->value)
        ->and($privateKey)->not->toBe(onboardingSiteKey()->secretKeyBase64Url())
    ;
});

it('generates a different key each time and shows only the key, never a line naming a variable', function() {
    $first = jsonBody(onboarding('generate-key', settings: ['privateKey' => '$SITE_SIGNING_KEY']));
    $second = jsonBody(onboarding('generate-key', settings: ['privateKey' => '$SITE_SIGNING_KEY']));

    expect($first['privateKey'])->not->toBe($second['privateKey'])
        ->and(json_encode($first, JSON_THROW_ON_ERROR))->not->toContain('SITE_SIGNING_KEY')
    ;
});

it('keeps a generated key out of logs, the database, project config, the cache, files and the settings page (CAP-1, AD-4)', function() {
    $database = databaseSnapshot();
    $files = siteFilesWithoutCompiledTemplates();
    $projectConfig = json_encode(craftApp()->getProjectConfig()->get(), JSON_THROW_ON_ERROR);

    $body = jsonBody(onboarding('generate-key'));
    $privateKey = is_string($body['privateKey']) ? $body['privateKey'] : throw new RuntimeException('No key.');
    $page = withEnvironment(['WATCHKEEPER_PRIVATE_KEY' => null], fn (): string => SettingsPage::html(loadedPlugin(), false));

    expect(onboardingLog()->everything())->not->toContain($privateKey)
        ->and(databaseSnapshot())->toBe($database)
        ->and(siteFilesWithoutCompiledTemplates())->toBe($files)
        ->and(json_encode(craftApp()->getProjectConfig()->get(), JSON_THROW_ON_ERROR))->toBe($projectConfig)
        ->and(trackingCache()->writes)->toBe([])
        ->and($page)->not->toContain($privateKey)
        ->and($page)->not->toContain(is_string($body['publicKey']) ? $body['publicKey'] : 'no public key')
    ;
});

it('keeps the key out of the exception, its trace and the log when generating fails while holding it (AD-4)', function(string $failure) {
    $previous = ini_set('zend.exception_ignore_args', '0');
    $held = null;
    $options = $failure === 'generator'
        ? ['keyPair' => fn (): KeyPair => throw new RuntimeException('sodium failed')]
        : ['whileHoldingKey' => function(#[SensitiveParameter] string $key) use (&$held): void {
            $held = $key;

            throw new RuntimeException("Could not encode {$key}");
        }];

    try {
        $thrown = onboarding('generate-key', $options);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }

    $everything = $thrown instanceof Throwable ? (string) $thrown . implode(' ', traceArguments($thrown)) : '';

    expect($thrown)->toBeInstanceOf(ServerErrorHttpException::class)
        ->and($thrown instanceof Throwable ? $thrown->getMessage() : null)->toBe(OnboardingController::KEY_NOT_GENERATED)
        ->and($thrown instanceof Throwable ? $thrown->getPrevious() : 'none')->toBeNull()
        ->and($everything)->not->toContain('sodium failed')
        ->and($everything)->not->toContain('Could not encode')
        ->and(onboardingLog()->everything())->not->toContain('Could not encode')
    ;

    if ($held !== null) {
        expect($everything)->not->toContain($held)
            ->and(onboardingLog()->everything())->not->toContain($held)
        ;
    }
})->with(['generator', 'while holding the key']);

it('refuses a non-admin with 403 and runs nothing (CAP-1, AD-5)', function(string $action) {
    $ran = false;
    $thrown = onboarding($action, [
        'user' => OnboardingRequests::nonAdmin(),
        'keyPair' => function() use (&$ran): KeyPair {
            $ran = true;

            return KeyPair::generate();
        },
        'transport' => new RecordingTransport(),
    ], connectedSettings());

    expect($thrown)->toBeInstanceOf(ForbiddenHttpException::class)
        ->and($ran)->toBeFalse()
        ->and(trackingCache()->writes)->toBe([])
    ;
})->with(['generate-key', 'test-connection', 'send-report']);

it('refuses GET, a request that does not ask for JSON and a request outside the control panel (AD-5)', function(string $action, string $method, bool $json, bool $cp, string $exception) {
    $transport = new RecordingTransport();

    $thrown = onboarding($action, ['method' => $method, 'json' => $json, 'cp' => $cp, 'transport' => $transport], connectedSettings());

    expect($thrown instanceof Throwable ? $thrown::class : null)->toBe($exception)
        ->and($transport->requests)->toBe([])
        ->and(trackingCache()->writes)->toBe([])
    ;
})->with([
    'generate key by GET' => ['generate-key', 'GET', true, true, MethodNotAllowedHttpException::class],
    'test connection by GET' => ['test-connection', 'GET', true, true, MethodNotAllowedHttpException::class],
    'generate key as a form post' => ['generate-key', 'POST', false, true, BadRequestHttpException::class],
    'test connection as a form post' => ['test-connection', 'POST', false, true, BadRequestHttpException::class],
    'generate key on the front end' => ['generate-key', 'POST', true, false, BadRequestHttpException::class],
    'test connection on the front end' => ['test-connection', 'POST', true, false, BadRequestHttpException::class],
    'send report by GET' => ['send-report', 'GET', true, true, MethodNotAllowedHttpException::class],
    'send report as a form post' => ['send-report', 'POST', false, true, BadRequestHttpException::class],
    'send report on the front end' => ['send-report', 'POST', true, false, BadRequestHttpException::class],
]);

it('keeps Generate key and Test connection working for an admin when admin changes are off (AD-5)', function() {
    [$generated, $tested] = withAdminChanges(false, fn (): array => [
        onboarding('generate-key'),
        onboarding('test-connection', ['transport' => new RecordingTransport()], connectedSettings()),
    ]);

    expect(array_keys(jsonBody($generated)))->toBe(['privateKey', 'publicKey', 'fingerprint'])
        ->and(jsonBody($tested))->toBe(['connected' => true, 'message' => 'Connected.'])
    ;
});

it('sends one report now through the push --force path and says Connected on 202 (CAP-1, AD-4)', function() {
    craftCache()->set(PushStateReader::LAST_ATTEMPT_KEY, time() - 60);
    trackingCache()->writes = [];
    $transport = new RecordingTransport();

    $response = onboarding('test-connection', ['transport' => $transport], connectedSettings());

    expect(jsonBody($response))->toBe(['connected' => true, 'message' => 'Connected.'])
        ->and($response instanceof Response ? $response->getHeaders()->get('Cache-Control') : null)->toBe('no-store')
        ->and(array_column($transport->requests, 'url'))->toBe(['https://dashboard.example.com/base/api/v1/reports'])
        ->and(array_column($transport->requests, 'timeout'))->toBe([10])
        ->and(trackingCache()->writes)->toBe([
            'add ' . trackingCache()->buildKey(PushGateStore::LOCK_KEY),
            'set ' . trackingCache()->buildKey(PushStateReader::LAST_ATTEMPT_KEY),
            'set ' . trackingCache()->buildKey(ProjectConfig::CACHE_KEY),
            'set ' . trackingCache()->buildKey(PushStateReader::LAST_SUCCESS_KEY),
            'set ' . trackingCache()->buildKey(PushStateReader::ATTEMPTS_KEY),
            'set ' . trackingCache()->buildKey(PushStateReader::LAST_REPORT_KEY),
            'delete ' . trackingCache()->buildKey(PushGateStore::LOCK_KEY),
        ])
    ;
});

it('shows the reason push --force would print with the fix the Status tab gives, records the failure and can run again at once', function(RecordingTransport $transport, string $message, string $fix, string $reason) {
    $first = onboarding('test-connection', ['transport' => $transport], connectedSettings());
    $failures = craftCache()->get(PushGateStore::FAILURES_KEY);
    $second = onboarding('test-connection', ['transport' => $transport], connectedSettings());

    expect(jsonBody($first))->toBe(['connected' => false, 'message' => $message, 'fix' => $fix])
        ->and(jsonBody($second))->toBe(['connected' => false, 'message' => $message, 'fix' => $fix])
        ->and($transport->requests)->toHaveCount(2)
        ->and($failures)->toBe(1)
        ->and(craftCache()->get(PushGateStore::FAILURES_KEY))->toBe(2)
        ->and(onboardingLog()->agentLines()[0] ?? '')->toContain("reason={$reason}")
    ;
})->with([
    'rejected' => [new RecordingTransport(500), 'Not delivered: the dashboard answered 500.', 'The dashboard had a problem of its own. The next attempt may work; if it keeps failing, check the dashboard.', 'rejected'],
    'unreachable' => [new RecordingTransport(failing: true), 'Not delivered: the dashboard could not be reached.', 'Check that the server allows outbound HTTPS to dashboard.example.com.', 'transport_failed'],
]);

it('sends nothing and says a push is already running while the lock is held, then runs straight away once it is free', function() {
    $transport = new RecordingTransport();
    craftCache()->add(PushGateStore::LOCK_KEY, 'other-run', 60);

    $locked = onboarding('test-connection', ['transport' => $transport], connectedSettings());
    craftCache()->delete(PushGateStore::LOCK_KEY);
    $free = onboarding('test-connection', ['transport' => $transport], connectedSettings());

    expect(jsonBody($locked))->toBe(['connected' => false, 'message' => 'Not sent: another push is running.'])
        ->and(jsonBody($free))->toBe(['connected' => true, 'message' => 'Connected.'])
        ->and($transport->requests)->toHaveCount(1)
    ;
});

it('refuses with bad_settings and never shows or logs a literal private key (CAP-1, AD-4)', function() {
    $literal = onboardingSiteKey()->secretKeyBase64Url();

    $response = onboarding('test-connection', [], [...connectedSettings(), 'privateKey' => $literal]);

    expect(jsonBody($response))->toBe(['connected' => false, 'message' => 'Not sent: privateKey is invalid.'])
        ->and(onboardingLog()->agentLines())->toBe(['warning watchkeeper reason=bad_settings privateKey=invalid'])
        ->and(onboardingLog()->everything())->not->toContain($literal)
    ;
});

it('sends a report now at most once a minute, and says so instead of sending again (CAP-1)', function() {
    $transport = new RecordingTransport();

    $first = onboarding('send-report', ['transport' => $transport], connectedSettings());
    $second = onboarding('send-report', ['transport' => $transport], connectedSettings());
    $test = onboarding('test-connection', ['transport' => $transport], connectedSettings());

    expect(jsonBody($first))->toBe(['connected' => true, 'message' => 'Connected.'])
        ->and(jsonBody($second))->toBe(['connected' => false, 'message' => OnboardingController::COOLING_DOWN])
        ->and(jsonBody($test))->toBe(['connected' => true, 'message' => 'Connected.'])
        ->and($transport->requests)->toHaveCount(2)
        ->and(trackingCache()->writes[0])->toBe('add ' . trackingCache()->buildKey(CacheSendCooldown::KEY))
        ->and((new CacheSendCooldown())->startedAt())->toBeInt()
    ;
});

it('names a skewed server clock in the test result', function() {
    $transport = new RecordingTransport(401, serverTime: time() + 3600);

    $response = onboarding('test-connection', ['transport' => $transport], connectedSettings());

    expect(jsonBody($response)['message'] ?? null)->toStartWith("Not delivered: the dashboard answered 401 and this server's clock is ");
});
