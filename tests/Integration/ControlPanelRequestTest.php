<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\controllers\OnboardingController;

const CP_GENERATE_KEY = '/admin/actions/watchkeeper/onboarding/generate-key';

const CP_TEST_CONNECTION = '/admin/actions/watchkeeper/onboarding/test-connection';
const CP_SEND_REPORT = '/admin/actions/watchkeeper/onboarding/send-report';

const CP_SETTINGS = '/admin/settings/plugins/watchkeeper';

const ADMIN_CHANGES = ['admin changes allowed' => [true], 'admin changes off' => [false]];

/**
 * One real request through Craft's web application in a fresh process.
 *
 * @param array<string, string> $environment
 * @return array{status: int, location: ?string, cacheControl: ?string, pragma: ?string, body: string, heldKey: ?string, newLogText: string, sessionStarted: bool, flashes: array<array-key, mixed>}
 */
function cpRequest(string $method, string $uri, string $user, bool $csrf = true, bool $json = true, array $environment = [], bool $failWhileHoldingKey = false): array
{
    $request = json_encode(compact('method', 'uri', 'user', 'csrf', 'json', 'failWhileHoldingKey'), JSON_THROW_ON_ERROR);
    [$exitCode, $stdout, $stderr] = runProcess(
        [PHP_BINARY, '-d', 'pcov.enabled=0', '-d', 'zend.exception_ignore_args=0', __DIR__ . '/../Support/cp-request.php', $request],
        ['WATCHKEEPER_PRIVATE_KEY' => '', ...$environment],
    );
    $lines = explode(PHP_EOL, rtrim($stdout));
    $result = json_decode((string) array_pop($lines), true, 512, JSON_THROW_ON_ERROR);

    if ($exitCode !== 0 || ! is_array($result)) {
        throw new RuntimeException("The request did not complete: {$stderr}");
    }

    /** @var array{status: int, location: ?string, cacheControl: ?string, pragma: ?string, heldKey: ?string, newLogText: string, sessionStarted: bool, flashes: array<array-key, mixed>} $result */
    return [...$result, 'body' => implode(PHP_EOL, $lines)];
}

/**
 * @return array<string, string>
 */
function adminChanges(bool $allowed): array
{
    return ['CRAFT_ALLOW_ADMIN_CHANGES' => $allowed ? 'true' : 'false'];
}

it('sends an anonymous visitor to the login page and runs nothing (CAP-1, AD-5)', function(string $uri, bool $allowed) {
    $page = cpRequest('GET', $uri, 'none', csrf: false, json: false, environment: adminChanges($allowed));
    $json = cpRequest('POST', $uri, 'none', environment: adminChanges($allowed));

    expect($page['status'])->toBe(302)
        ->and($page['location'])->toContain('admin/login')
        ->and($json['status'])->toBe(403)
        ->and($json['body'])->not->toContain('privateKey')
    ;
})->with([CP_GENERATE_KEY, CP_TEST_CONNECTION, CP_SEND_REPORT])->with(ADMIN_CHANGES);

it('refuses a signed-in user who is not an admin with 403 (CAP-1, AD-5)', function(string $uri, string $method, bool $allowed) {
    $response = cpRequest($method, $uri, 'editor', json: $method === 'POST', environment: adminChanges($allowed));

    expect($response['status'])->toBe(403)
        ->and($response['body'])->not->toContain('privateKey')
        ->and($response['body'])->not->toContain('Connect to your dashboard')
    ;
})->with([
    'generate key' => [CP_GENERATE_KEY, 'POST'],
    'test connection' => [CP_TEST_CONNECTION, 'POST'],
    'send report' => [CP_SEND_REPORT, 'POST'],
    'settings page' => [CP_SETTINGS, 'GET'],
])->with(ADMIN_CHANGES);

it('refuses GET, a missing CSRF token and the front-end action URL for an admin (CAP-1, AD-5)', function(string $action, bool $allowed) {
    $environment = adminChanges($allowed);

    $get = cpRequest('GET', "/admin/actions/watchkeeper/onboarding/{$action}", 'admin', csrf: false, environment: $environment);
    $noCsrf = cpRequest('POST', "/admin/actions/watchkeeper/onboarding/{$action}", 'admin', csrf: false, environment: $environment);
    $frontEnd = cpRequest('POST', "/actions/watchkeeper/onboarding/{$action}", 'admin', environment: $environment);

    expect([$get['status'], $noCsrf['status'], $frontEnd['status']])->toBe([405, 400, 400])
        ->and($get['body'] . $noCsrf['body'] . $frontEnd['body'])->not->toContain('privateKey')
        ->and($get['body'] . $noCsrf['body'] . $frontEnd['body'])->not->toContain('connected')
    ;
})->with(['generate-key', 'test-connection', 'send-report'])->with(ADMIN_CHANGES);

it('generates a key for an admin with a CSRF token, whatever allowAdminChanges says, and keeps it out of logs, session and flashes (CAP-1, AD-4)', function(bool $allowed) {
    $response = cpRequest('POST', CP_GENERATE_KEY, 'admin', environment: adminChanges($allowed));
    $body = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
    $key = is_array($body) && is_string($body['privateKey'] ?? null) ? $body['privateKey'] : throw new RuntimeException('No key.');

    expect($response['status'])->toBe(200)
        ->and($response['cacheControl'])->toBe('no-store')
        ->and($response['pragma'])->toBe('no-cache')
        ->and($response['location'])->toBeNull()
        ->and($response['sessionStarted'])->toBeFalse()
        ->and($response['flashes'])->toBe([])
        ->and($response['newLogText'])->not->toContain($key)
    ;
})->with(ADMIN_CHANGES);

it('runs Test connection for an admin whatever allowAdminChanges says', function(bool $allowed) {
    $response = cpRequest('POST', CP_TEST_CONNECTION, 'admin', environment: adminChanges($allowed));

    expect($response['status'])->toBe(200)
        ->and($response['cacheControl'])->toBe('no-store')
        ->and(json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR))->toBe(['connected' => false, 'message' => 'Not sent: dashboardUrl is not configured, privateKey is not configured.'])
    ;
})->with(ADMIN_CHANGES);

it('opens the settings page for an admin, read-only with guidance when admin changes are off (CAP-1, AD-4)', function() {
    $editable = cpRequest('GET', CP_SETTINGS, 'admin', csrf: false, json: false, environment: adminChanges(true));
    $readOnly = cpRequest('GET', CP_SETTINGS, 'admin', csrf: false, json: false, environment: adminChanges(false));

    expect($editable['status'])->toBe(200)
        ->and($editable['body'])->toContain('Connect to your dashboard')
        ->and($editable['body'])->toContain('aria-current="step"')
        ->and($editable['body'])->toContain('class="btn submit formsubmit" data-redirect="')
        ->and($editable['body'])->toContain('name="action" value="plugins/save-plugin-settings"')
        ->and($editable['body'])->not->toContain('Admin changes are off in this environment')
        ->and($readOnly['status'])->toBe(200)
        ->and($readOnly['body'])->toContain('Admin changes are off in this environment')
        ->and($readOnly['body'])->not->toContain('name="action" value="plugins/save-plugin-settings"')
        ->and($readOnly['body'])->toContain('To use your own dashboard')
        ->and($editable['body'])->toMatch('#<script src="[^"]+/onboarding\.js#')
        ->and($readOnly['body'])->toMatch('#<script src="[^"]+/onboarding\.js#')
        ->and($editable['body'])->toMatch('#<link href="[^"]+/onboarding\.css#')
        ->and($readOnly['body'])->not->toContain('formsubmit')
    ;
});

it('opens each set-up step from the query string and ignores values it does not know', function(string $query, string $heading) {
    $response = cpRequest('GET', CP_SETTINGS . $query, 'admin', csrf: false, json: false, environment: adminChanges(true));

    expect($response['status'])->toBe(200)
        ->and($response['body'])->toContain($heading)
    ;
})->with([
    'site key' => ['?step=2', 'Give this site its own key'],
    'add to dashboard' => ['?step=3', 'Add this site to your dashboard'],
    'test' => ['?step=4', 'Send a test report'],
    'unknown step' => ['?step=9', 'Connect to your dashboard'],
    'replace key' => ['?view=replace-key', 'Replace the site key'],
]);

it('keeps Generate key and Check again working on the key step when admin changes are off (AD-5)', function() {
    $response = cpRequest('GET', CP_SETTINGS . '?step=2', 'admin', csrf: false, json: false, environment: adminChanges(false));

    expect($response['status'])->toBe(200)
        ->and($response['body'])->toContain('data-watchkeeper-action="watchkeeper/onboarding/generate-key"')
        ->and($response['body'])->toContain('Add it to the host&#039;s environment')
        ->and($response['body'])->toMatch('#<a class="btn" href="[^"]+step=2">Check again</a>#')
        ->and($response['body'])->not->toContain('name="settings[privateKey]"')
    ;
});

it('keeps a key held during a failure out of the devMode error page and the logs (AD-4)', function() {
    $response = cpRequest('POST', CP_GENERATE_KEY, 'admin', environment: ['CRAFT_DEV_MODE' => 'true'], failWhileHoldingKey: true);
    $key = $response['heldKey'] ?? throw new RuntimeException('The key was never held.');

    expect($response['status'])->toBe(500)
        ->and($response['body'])->toContain(OnboardingController::KEY_NOT_GENERATED)
        ->and($response['body'])->not->toContain($key)
        ->and($response['newLogText'])->not->toContain($key)
        ->and($response['body'] . $response['newLogText'])->not->toContain('Could not encode')
    ;
});
