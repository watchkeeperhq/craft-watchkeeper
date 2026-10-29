<?php

declare(strict_types=1);

use watchkeeperhq\protocol\Envelope\RejectedRequest;
use watchkeeperhq\protocol\Schema\PackageType;
use watchkeeperhq\protocol\Schema\ReportValidator;
use watchkeeperhq\watchkeeper\adapters\InstalledPlugin;
use watchkeeperhq\watchkeeper\adapters\PackageUpdate;
use watchkeeperhq\watchkeeper\tests\Support\FakeSite;
use watchkeeperhq\watchkeeper\tests\Support\Fixtures;

/**
 * @param array<string, mixed> $report
 */
function droppedKeys(array $report, int $now): int
{
    return (new ReportValidator())->validate(json_encode($report, JSON_THROW_ON_ERROR), $now)->droppedKeys;
}

function failProbe(FakeSite $site, string $adapter, string $method): void
{
    $fake = match ($adapter) {
        'craft' => $site->craft,
        'php' => $site->php,
        'updates' => $site->updates,
        'health' => $site->health,
        default => throw new InvalidArgumentException("Unknown adapter {$adapter}."),
    };

    $fake->throwing[] = $method;
}

function pluginUpdate(string $handle, string ...$releases): PackageUpdate
{
    return new PackageUpdate(PackageType::Plugin, $handle, "vendor/{$handle}", array_values($releases), 'eligible', false, null);
}

function installedPlugin(string $handle): InstalledPlugin
{
    return new InstalledPlugin($handle, "vendor/{$handle}", '1.0.0', true, 'valid');
}

it('reproduces each shared fixture exactly (CAP-3)', function(string $name) {
    $site = FakeSite::fromFixture($name);

    $report = $site->build();

    expect($report)->toBe(Fixtures::report($name))
        ->and(droppedKeys($report, $site->clock->now))->toBe(0)
    ;
})->with(fn (): array => Fixtures::names());

it('takes generatedAt from the clock and the push interval and agent version as inputs', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->clock->now = 1800000000;

    $report = $site->builder()->build(900, '2.3.4-beta.1', 10);

    expect($report['generatedAt'])->toBe('2027-01-15T08:00:00Z')
        ->and($report['pushInterval'])->toBe(900)
        ->and($report['agentVersion'])->toBe('2.3.4-beta.1')
    ;
});

it('refuses to return a report the protocol would reject', function(int $pushInterval, string $agentVersion) {
    FakeSite::fromFixture('healthy')->builder()->build($pushInterval, $agentVersion, 10);
})->with([
    'interval too short' => [30, '1.0.0'],
    'interval too long' => [86401, '1.0.0'],
    'bad agent version' => [3600, 'not a version'],
])->throws(RejectedRequest::class);

it('nulls only the field whose probe throws and logs only the reason code (CAP-3, AD-16)', function(string $adapter, string $method, string $path) {
    $site = FakeSite::fromFixture('healthy');
    failProbe($site, $adapter, $method);

    $report = $site->build();

    expect($report)->toBe(Fixtures::with(Fixtures::report('healthy'), $path, null))
        ->and(json_encode($report))->not->toContain('secret')
        ->and($site->log->warnings)->toBe([['probe_failed', ['probe' => $path]]])
    ;
})->with([
    ['craft', 'version', 'craft.version'],
    ['craft', 'editionHandle', 'craft.edition'],
    ['craft', 'environment', 'craft.environment'],
    ['craft', 'maintenanceMode', 'craft.maintenanceMode'],
    ['craft', 'devMode', 'config.devMode'],
    ['craft', 'allowAdminChanges', 'config.allowAdminChanges'],
    ['craft', 'allowUpdates', 'config.allowUpdates'],
    ['craft', 'securityKeySet', 'config.securityKeySet'],
    ['craft', 'sendPoweredByHeader', 'config.sendPoweredByHeader'],
    ['php', 'version', 'php.version'],
    ['php', 'opcacheEnabled', 'php.opcacheEnabled'],
    ['php', 'memoryLimit', 'php.memoryLimit'],
    ['php', 'maxExecutionTime', 'php.maxExecutionTime'],
    ['updates', 'migrationsPending', 'updates.migrationsPending'],
    ['health', 'queueTotalJobs', 'health.queueTotalJobs'],
    ['health', 'queueFailedJobs', 'health.queueFailedJobs'],
    ['health', 'deprecationWarnings', 'health.deprecationWarnings'],
    ['health', 'pendingProjectConfigChanges', 'health.pendingProjectConfigChanges'],
]);

it('logs nothing when every probe answers', function(string $name) {
    $site = FakeSite::fromFixture($name);
    $site->build();

    expect($site->log->warnings)->toBe([]);
})->with(['healthy', 'critical-plugin-release']);

it('still builds the report when a probe failure cannot be logged', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->craft->throwing[] = 'version';
    $site->log->throwing[] = 'warning';

    expect($site->build())->toBe(Fixtures::with(Fixtures::report('healthy'), 'craft.version', null))
        ->and($site->log->warnings)->toBe([['probe_failed', ['probe' => 'craft.version']]])
    ;
});

it('passes the update check timeout to the updates probe', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->updateCheckTimeout = 7;

    $site->build();

    expect($site->updates->checkTimeouts)->toBe([7]);
});

it('nulls a field whose probe returns null', function(string $property, string $path) {
    $site = FakeSite::fromFixture('healthy');
    $site->{$property === 'maxExecutionTime' ? 'php' : 'craft'}->{$property} = null;

    expect($site->build())->toBe(Fixtures::with(Fixtures::report('healthy'), $path, null));
})->with([
    ['version', 'craft.version'],
    ['editionHandle', 'craft.edition'],
    ['environment', 'craft.environment'],
    ['maxExecutionTime', 'php.maxExecutionTime'],
]);

it('reports no plugins when the plugin probe throws', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->plugins->throwing[] = 'installedPlugins';

    expect($site->build())->toBe(Fixtures::with(Fixtures::report('healthy'), 'plugins', []))
        ->and($site->log->warnings)->toBe([['probe_failed', ['probe' => 'plugins']]])
    ;
});

it('reports an unknown check, not an all-clear, when the update probe throws with a cache entry present', function() {
    $site = FakeSite::fromFixture('critical-plugin-release');
    $site->updates->throwing[] = 'availableUpdates';

    $report = $site->build();

    expect($site->updates->hasCachedUpdateInfo)->toBeTrue()
        ->and($site->updates->calls)->toBe(['updateCheck'])
        ->and($report['updates'])->toBe([
            'checkSucceeded' => null,
            'total' => null,
            'criticalAvailable' => null,
            'migrationsPending' => false,
            'packages' => [],
        ])
        ->and($site->log->warnings)->toBe([['probe_failed', ['probe' => 'updates.check']]])
        ->and(droppedKeys($report, $site->clock->now))->toBe(0)
    ;
});

it('asks for the update check once per report', function() {
    $site = FakeSite::fromFixture('critical-plugin-release');

    $site->build();

    expect($site->updates->calls)->toBe(['updateCheck']);
});

it('reports a failed update check with no packages and unknown totals', function() {
    $site = FakeSite::fromFixture('critical-craft-release');
    $site->updates->hasCachedUpdateInfo = false;

    $report = $site->build();

    expect($report['updates'])->toBe([
        'checkSucceeded' => false,
        'total' => null,
        'criticalAvailable' => null,
        'migrationsPending' => false,
        'packages' => [],
    ]);
});

it('marks a package critical when any release is critical', function() {
    $site = FakeSite::fromFixture('critical-craft-release');

    $report = $site->build();

    expect(Fixtures::get($report, 'updates.packages.0.critical'))->toBeTrue()
        ->and(Fixtures::get($report, 'updates.criticalAvailable'))->toBeTrue()
    ;
});

it('reports criticality as unknown when a critical probe throws and none is known critical', function() {
    $site = FakeSite::fromFixture('critical-craft-release');
    $site->updates->throwing[] = 'isCritical';

    $report = $site->build();

    expect(Fixtures::get($report, 'updates.packages.0.critical'))->toBeNull()
        ->and(Fixtures::get($report, 'updates.criticalAvailable'))->toBeNull()
        ->and(droppedKeys($report, $site->clock->now))->toBe(0)
        ->and($site->log->warnings)->toBe([['probe_failed', ['probe' => 'updates.critical']]])
    ;
});

it('still reports a critical update when another package criticality is unknown', function() {
    $site = FakeSite::fromFixture('critical-plugin-release');
    unset($site->updates->critical['plugin:redactor']);

    $report = $site->build();

    expect(Fixtures::get($report, 'updates.packages.1.critical'))->toBeNull()
        ->and(Fixtures::get($report, 'updates.criticalAvailable'))->toBeTrue()
    ;
});

it('maps the environment name case-insensitively', function(?string $name, ?string $expected) {
    $site = FakeSite::fromFixture('healthy');
    $site->craft->environment = $name;

    expect(Fixtures::get($site->build(), 'craft.environment'))->toBe($expected);
})->with([
    ['production', 'production'],
    ['Live', 'production'],
    ['PROD', 'production'],
    ['staging', 'staging'],
    ['Stage', 'staging'],
    ['dev', 'dev'],
    ['Development', 'dev'],
    ['local', 'dev'],
    ['test', 'other'],
    ['uat', 'other'],
    ['', null],
    [null, null],
]);

it('nulls values that fail the protocol pattern or enum', function(string $adapter, string $property, string $value, string $path) {
    $site = FakeSite::fromFixture('healthy');
    $site->{$adapter}->{$property} = $value;

    expect($site->build())->toBe(Fixtures::with(Fixtures::report('healthy'), $path, null));
})->with([
    'craft version with a bad character' => ['craft', 'version', '5.11.5;rm', 'craft.version'],
    'unknown edition' => ['craft', 'editionHandle', 'ultimate', 'craft.edition'],
    'php version with a space' => ['php', 'version', '8.3.12 extra', 'php.version'],
    'unparseable memory limit' => ['php', 'memoryLimit', '512 MB', 'php.memoryLimit'],
]);

it('nulls counts outside the protocol range', function(int $value) {
    $site = FakeSite::fromFixture('healthy');
    $site->php->maxExecutionTime = $value;

    expect(Fixtures::get($site->build(), 'php.maxExecutionTime'))->toBeNull();
})->with([[-1], [2147483648]]);

it('nulls plugin fields that fail the protocol pattern or enum', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->plugins->installedPlugins = [new InstalledPlugin('seomatic', 'Not/A Package', 'v 1', true, 'expired')];

    expect(Fixtures::get($site->build(), 'plugins'))->toBe([[
        'handle' => 'seomatic',
        'packageName' => null,
        'version' => null,
        'enabled' => true,
        'licenceStatus' => null,
    ]]);
});

it('nulls update fields that fail the protocol pattern or enum', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->updates->availableUpdates = [
        new PackageUpdate(PackageType::Plugin, 'seomatic', 'Bad Name', ['5.2.0 beta', '5.1.9'], 'retired', true, '../escape me'),
    ];
    $site->updates->critical['plugin:seomatic'] = false;

    expect(Fixtures::get($site->build(), 'updates.packages'))->toBe([[
        'type' => 'plugin',
        'handle' => 'seomatic',
        'packageName' => null,
        'currentVersion' => '5.1.4',
        'latestVersion' => null,
        'releasesBehind' => 2,
        'critical' => false,
        'breaking' => null,
        'abandoned' => true,
        'replacement' => null,
        'status' => null,
    ]]);
});

it('reports breaking as unknown when the update status is unrecognised', function(string $status, ?bool $breaking, ?string $reported) {
    $site = FakeSite::fromFixture('healthy');
    $site->updates->availableUpdates = [
        new PackageUpdate(PackageType::Plugin, 'seomatic', 'vendor/seomatic', ['5.2.0'], $status, false, null),
    ];
    $site->updates->critical['plugin:seomatic'] = false;

    $report = $site->build();

    expect(Fixtures::get($report, 'updates.packages.0.breaking'))->toBe($breaking)
        ->and(Fixtures::get($report, 'updates.packages.0.status'))->toBe($reported)
        ->and(droppedKeys($report, $site->clock->now))->toBe(0)
    ;
})->with([
    'breakpoint' => ['breakpoint', true, 'breakpoint'],
    'eligible' => ['eligible', false, 'eligible'],
    'expired' => ['expired', false, 'expired'],
    'unrecognised' => ['retired', null, null],
    'wrong case' => ['Breakpoint', null, null],
    'empty' => ['', null, null],
]);

it('reports no current version for an update to a plugin that is not installed', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->updates->availableUpdates = [pluginUpdate('ghost', '2.0.0')];
    $site->updates->critical['plugin:ghost'] = false;

    expect(Fixtures::get($site->build(), 'updates.packages.0.currentVersion'))->toBeNull();
});

it('omits plugins and updates whose handle fails the handle pattern', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->plugins->installedPlugins = [installedPlugin('_private-module'), installedPlugin('good')];
    $site->updates->availableUpdates = [pluginUpdate('9lives', '1.0.1'), pluginUpdate('good', '1.0.1')];
    $site->updates->critical = ['plugin:9lives' => false, 'plugin:good' => false];

    $report = $site->build();

    expect(array_column((array) Fixtures::get($report, 'plugins'), 'handle'))->toBe(['good'])
        ->and(array_column((array) Fixtures::get($report, 'updates.packages'), 'handle'))->toBe(['good'])
        ->and(Fixtures::get($report, 'updates.total'))->toBe(2)
    ;
});

it('caps the plugin and package lists at the protocol limit', function() {
    $site = FakeSite::fromFixture('healthy');
    $handles = array_map(fn (int $index): string => "plugin{$index}", range(1, 501));
    $site->plugins->installedPlugins = array_map(installedPlugin(...), $handles);
    $site->updates->availableUpdates = array_map(fn (string $handle): PackageUpdate => pluginUpdate($handle, '1.0.1'), $handles);
    $site->updates->critical = array_fill_keys(array_map(fn (string $handle): string => "plugin:{$handle}", $handles), false);

    $report = $site->build();

    expect((array) Fixtures::get($report, 'plugins'))->toHaveCount(500)
        ->and((array) Fixtures::get($report, 'updates.packages'))->toHaveCount(500)
        ->and(Fixtures::get($report, 'updates.total'))->toBe(501)
        ->and(droppedKeys($report, $site->clock->now))->toBe(0)
    ;
});

it('counts a critical update towards criticalAvailable even when its handle cannot be reported', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->updates->availableUpdates = [pluginUpdate('_private', '2.0.0')];
    $site->updates->critical = ['plugin:_private' => true];

    expect($site->build())
        ->toHaveKey('updates.total', 1)
        ->toHaveKey('updates.criticalAvailable', true)
        ->toHaveKey('updates.packages', [])
    ;
});

it('accepts replacement names by the replacement pattern, not the package name pattern', function(string $replacement) {
    $site = FakeSite::fromFixture('healthy');
    $site->updates->availableUpdates = [
        new PackageUpdate(PackageType::Plugin, 'seomatic', 'vendor/seomatic', ['5.2.0'], 'eligible', true, $replacement),
    ];
    $site->updates->critical['plugin:seomatic'] = false;

    expect(Fixtures::get($site->build(), 'updates.packages.0.replacement'))->toBe($replacement);
})->with(['Foo', 'some/Package', 'vendor/package']);

it('accepts an unlimited memory limit', function() {
    $site = FakeSite::fromFixture('healthy');
    $site->php->memoryLimit = '-1';

    expect(Fixtures::get($site->build(), 'php.memoryLimit'))->toBe('-1');
});
