<?php

declare(strict_types=1);

use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\services\StatusReport;
use watchkeeperhq\watchkeeper\tests\Support\FakeAgentAdapter;
use watchkeeperhq\watchkeeper\tests\Support\FakePushState;
use watchkeeperhq\watchkeeper\tests\Support\RecordingLog;

const STATUS_DASHBOARD_URL = 'https://Dashboard.Example.com:8443/ingest/site-path?token=query-secret#fragment';

const STATUS_USERINFO_URL = 'https://watch-user:watch-password@Dashboard.Example.com:8443/ingest/site-path?token=query-secret#fragment';

function configuredAgent(): FakeAgentAdapter
{
    $agent = new FakeAgentAdapter();
    $agent->dashboardUrl = STATUS_DASHBOARD_URL;
    $agent->privateKey = KeyPair::fromSeed(str_repeat("\x02", SODIUM_CRYPTO_SIGN_SEEDBYTES))->secretKeyBase64Url();

    return $agent;
}

it('shows the transport, host, fingerprint, interval and push times of a configured site (CAP-3)', function() {
    $keyId = KeyPair::fromSeed(str_repeat("\x02", SODIUM_CRYPTO_SIGN_SEEDBYTES))->keyId()->value;

    $result = (new StatusReport(configuredAgent(), new FakePushState(1800000000, 1799996400), new RecordingLog()))->run();

    expect($result->exitCode)->toBe(0)
        ->and($result->lines)->toBe([
            'Transport: push',
            'Dashboard host: dashboard.example.com',
            "Key fingerprint: {$keyId}",
            'Push interval: 3600 seconds',
            'Web trigger: on',
            'Timeout: 10 seconds',
            'Warnings: logged',
            'Last attempt: 2027-01-15T08:00:00Z',
            'Last success: 2027-01-15T07:00:00Z',
        ])
    ;
});

it('says never when no push has been attempted or succeeded', function() {
    $lines = (new StatusReport(configuredAgent(), new FakePushState(1800000000, null), new RecordingLog()))->run()->lines;

    expect(array_slice($lines, -2))->toBe(['Last attempt: 2027-01-15T08:00:00Z', 'Last success: never']);
});

it('says not configured for the dashboard and key of an unconfigured site', function() {
    $result = (new StatusReport(new FakeAgentAdapter(), new FakePushState(), new RecordingLog()))->run();

    expect($result->exitCode)->toBe(0)
        ->and($result->lines)->toBe([
            'Transport: push',
            'Dashboard host: not configured (dashboardUrl)',
            'Key fingerprint: not configured (privateKey)',
            'Push interval: 3600 seconds',
            'Web trigger: on',
            'Timeout: 10 seconds',
            'Warnings: logged',
            'Last attempt: never',
            'Last success: never',
        ])
    ;
});

it('says invalid and names each malformed setting without echoing its value', function() {
    $agent = new FakeAgentAdapter();
    $agent->dashboardUrl = 'http://plain.example.com/ingest-path';
    $agent->privateKey = 'not-a-valid-private-key';
    $agent->pushInterval = '17';
    $agent->webTrigger = 'sometimes';
    $agent->timeout = 'forever';

    $result = (new StatusReport($agent, new FakePushState(), new RecordingLog()))->run();
    $output = implode("\n", $result->lines);

    expect($result->exitCode)->toBe(0)
        ->and(array_slice($result->lines, 1, 5))->toBe([
            'Dashboard host: invalid (dashboardUrl)',
            'Key fingerprint: invalid (privateKey)',
            'Push interval: invalid (pushInterval)',
            'Web trigger: invalid (webTrigger)',
            'Timeout: invalid (timeout)',
        ])
    ;

    foreach (['plain.example.com', 'ingest-path', 'not-a-valid-private-key', '17', 'sometimes', 'forever'] as $value) {
        expect(str_contains($output, $value))->toBeFalse();
    }
});

it('shows a switched off web trigger and the configured interval and timeout', function() {
    $agent = configuredAgent();
    $agent->pushInterval = 900;
    $agent->webTrigger = false;
    $agent->timeout = 5;

    expect(array_slice((new StatusReport($agent, new FakePushState(), new RecordingLog()))->run()->lines, 3, 3))->toBe([
        'Push interval: 900 seconds',
        'Web trigger: off',
        'Timeout: 5 seconds',
    ]);
});

it('never prints the private key or the dashboard URL path, query or fragment', function() {
    $agent = configuredAgent();

    $output = implode("\n", (new StatusReport($agent, new FakePushState(1, 1), new RecordingLog()))->run()->lines);

    foreach ([(string) $agent->privateKey, STATUS_DASHBOARD_URL, 'user', 'secret', '/ingest', 'site-path', 'token', 'query-secret', 'fragment', '8443'] as $secret) {
        expect(str_contains($output, $secret))->toBeFalse();
    }
});

it('says invalid for a dashboard URL with a user name and password without printing any part of it', function() {
    $agent = configuredAgent();
    $agent->dashboardUrl = STATUS_USERINFO_URL;

    $output = implode("\n", (new StatusReport($agent, new FakePushState(1, 1), new RecordingLog()))->run()->lines);

    expect($output)->toContain('Dashboard host: invalid (dashboardUrl)');

    foreach ([STATUS_USERINFO_URL, 'watch-user', 'watch-password', 'example.com', '8443', '/ingest', 'site-path', 'token', 'query-secret', 'fragment'] as $part) {
        expect(str_contains($output, $part))->toBeFalse();
    }
});

it('prints one line and exits non-zero when the status cannot be read', function(string $failing) {
    $agent = configuredAgent();
    $pushState = new FakePushState();

    if ($failing === 'settings') {
        $agent->throwing = ['settings'];
    } else {
        $pushState->throwing = [$failing];
    }

    $result = (new StatusReport($agent, $pushState, new RecordingLog()))->run();

    expect($result->exitCode)->toBe(1)
        ->and($result->lines)->toBe(['Cannot read the status.'])
    ;
})->with(['settings', 'lastAttempt', 'lastSuccess']);

it('says warnings are not logged when the site has replaced Craft\'s default log targets', function() {
    $log = new RecordingLog();
    $log->writing = false;

    $lines = (new StatusReport(configuredAgent(), new FakePushState(), $log))->run()->lines;

    expect($lines)->toContain('Warnings: not logged');
});

it('cannot read the status when the log cannot say whether it writes', function() {
    $log = new RecordingLog();
    $log->throwing = ['writesWarnings'];

    expect((new StatusReport(configuredAgent(), new FakePushState(), $log))->run()->lines)->toBe(['Cannot read the status.']);
});
