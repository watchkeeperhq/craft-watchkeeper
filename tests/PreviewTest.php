<?php

declare(strict_types=1);

use watchkeeperhq\protocol\Keys\KeyPair;
use watchkeeperhq\watchkeeper\services\Preview;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\tests\Support\FakeAgentAdapter;
use watchkeeperhq\watchkeeper\tests\Support\FakeSite;
use watchkeeperhq\watchkeeper\tests\Support\Fixtures;

it('prints exactly the body the encoder produces for the same clock and state (CAP-3)', function() {
    $site = FakeSite::fromFixture('critical-plugin-release');
    $agent = new FakeAgentAdapter();
    $agent->pushInterval = 900;
    $agent->version = '1.2.3';

    $result = (new Preview($agent, new ReportEncoder($site->builder())))->run();

    expect($result->exitCode)->toBe(0)
        ->and($result->lines)->toBe([(new ReportEncoder($site->builder()))->encode(900, '1.2.3', 10)])
        ->and(json_decode($result->lines[0], true, 512, JSON_THROW_ON_ERROR))->toBe([
            ...Fixtures::report('critical-plugin-release'),
            'agentVersion' => '1.2.3',
            'pushInterval' => 900,
        ])
    ;
});

it('needs no private key or dashboard URL', function() {
    $site = FakeSite::fromFixture('healthy');

    $result = (new Preview(new FakeAgentAdapter(), new ReportEncoder($site->builder())))->run();

    $report = json_decode($result->lines[0], true, 512, JSON_THROW_ON_ERROR);

    expect($result->exitCode)->toBe(0)
        ->and(is_array($report) ? $report['pushInterval'] : null)->toBe(3600)
    ;
});

it('never prints the configured key or dashboard URL', function() {
    $site = FakeSite::fromFixture('healthy');
    $agent = new FakeAgentAdapter();
    $agent->privateKey = KeyPair::generate()->secretKeyBase64Url();
    $agent->dashboardUrl = 'https://dashboard.example.com/ingest/site-path?token=query-secret';

    $output = implode("\n", (new Preview($agent, new ReportEncoder($site->builder())))->run()->lines);

    expect($output)->not->toContain($agent->privateKey)
        ->and($output)->not->toContain('dashboard.example.com')
        ->and($output)->not->toContain('site-path')
        ->and($output)->not->toContain('query-secret')
    ;
});

it('fails with one line naming an invalid push interval', function() {
    $agent = new FakeAgentAdapter();
    $agent->pushInterval = 'hourly';

    $result = (new Preview($agent, new ReportEncoder(FakeSite::fromFixture('healthy')->builder())))->run();

    expect($result->exitCode)->toBe(1)
        ->and($result->lines)->toBe(['Cannot build the report: pushInterval is invalid.'])
    ;
});

it('fails with one line and no detail when the report cannot be built', function(?string $throwing, string $version) {
    $agent = new FakeAgentAdapter();
    $agent->version = $version;
    $agent->throwing = $throwing === null ? [] : [$throwing];

    $result = (new Preview($agent, new ReportEncoder(FakeSite::fromFixture('healthy')->builder())))->run();

    expect($result->exitCode)->toBe(1)
        ->and($result->lines)->toBe(['Cannot build the report.'])
    ;
})->with([
    'agent version the protocol rejects' => [null, 'not a version'],
    'settings cannot be read' => ['settings', '1.0.0'],
    'version cannot be read' => ['version', '1.0.0'],
]);

it('bounds Craft\'s update check by the timeout setting, or the default when it is invalid', function(int|string|null $timeout, int $expected) {
    $site = FakeSite::fromFixture('healthy');
    $agent = new FakeAgentAdapter();
    $agent->timeout = $timeout;

    $result = (new Preview($agent, new ReportEncoder($site->builder())))->run();

    expect($result->exitCode)->toBe(0)
        ->and($site->updates->checkTimeouts)->toBe([$expected])
    ;
})->with([
    'configured' => [25, 25],
    'not set' => [null, 10],
    'invalid' => ['soon', 10],
]);
