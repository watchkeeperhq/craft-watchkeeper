<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\services\Message;
use watchkeeperhq\watchkeeper\services\ReportSummary;
use watchkeeperhq\watchkeeper\tests\Support\Fixtures;

/**
 * @param array<mixed> $report
 * @return array{highlights: list<array{string, string, ?string}>, allClear: list<string>}
 */
function summarised(array $report): array
{
    $summary = ReportSummary::fromBody(json_encode($report, JSON_THROW_ON_ERROR)) ?? throw new RuntimeException('The report was not read.');

    return [
        'highlights' => array_map(fn (array $highlight): array => [$highlight['severity'], (string) $highlight['title'], $highlight['detail'] === null ? null : (string) $highlight['detail']], $summary->highlights),
        'allClear' => array_map(fn (Message $message): string => (string) $message, $summary->allClear),
    ];
}

/**
 * @param array<string, mixed> $changes
 * @return array<mixed>
 */
function healthyWith(array $changes): array
{
    $report = Fixtures::report('healthy');

    foreach ($changes as $path => $value) {
        $report = Fixtures::with($report, $path, $value);
    }

    return $report;
}

it('lists only what is clear for a healthy production site', function() {
    expect(summarised(Fixtures::report('healthy')))->toBe([
        'highlights' => [],
        'allClear' => [
            'Dev mode is off',
            'Admin changes are off',
            'Queue: nothing waiting or failed',
            'Project config in sync',
            'No migrations waiting',
            'Everything is up to date',
            'No deprecation warnings',
            'Every plugin is enabled',
        ],
    ]);
});

it('puts a critical release first with the version the site runs', function() {
    $highlights = summarised(Fixtures::report('critical-craft-release'))['highlights'];

    expect($highlights[0][0])->toBe(ReportSummary::CRITICAL)
        ->and($highlights[0][1])->toMatch('/^Craft CMS [0-9.]+ is a critical update$/')
        ->and($highlights[0][2])->toMatch('/^This site runs [0-9.]+\.$/')
    ;
});

it('names each thing that stands out, most severe first, in neutral words', function() {
    $report = healthyWith([
        'config.devMode' => true,
        'config.allowAdminChanges' => true,
        'config.securityKeySet' => false,
        'craft.maintenanceMode' => true,
        'updates.total' => 3,
        'updates.migrationsPending' => true,
        'updates.packages' => [
            ['type' => 'plugin', 'handle' => 'formie', 'packageName' => 'verbb/formie', 'currentVersion' => '3.0.0', 'latestVersion' => null, 'releasesBehind' => 2, 'critical' => true, 'breaking' => false, 'abandoned' => false, 'replacement' => null, 'status' => 'eligible'],
            ['type' => 'plugin', 'handle' => 'old', 'packageName' => 'acme/old', 'currentVersion' => null, 'latestVersion' => '2.0.0', 'releasesBehind' => 1, 'critical' => false, 'breaking' => false, 'abandoned' => true, 'replacement' => 'acme/new', 'status' => 'eligible'],
            ['type' => 'plugin', 'handle' => 'gone', 'packageName' => 'acme/gone', 'currentVersion' => '1.0.0', 'latestVersion' => '1.0.1', 'releasesBehind' => 1, 'critical' => false, 'breaking' => false, 'abandoned' => true, 'replacement' => null, 'status' => 'eligible'],
        ],
        'plugins' => [
            ['handle' => 'seomatic', 'packageName' => 'nystudio107/craft-seomatic', 'version' => '5.1.4', 'enabled' => false, 'licenceStatus' => 'invalid'],
        ],
        'health.queueFailedJobs' => 2,
        'health.queueTotalJobs' => 2,
        'health.deprecationWarnings' => 3,
        'health.pendingProjectConfigChanges' => true,
    ]);

    expect(summarised($report))->toBe([
        'highlights' => [
            ['critical', 'formie has a critical update', 'This site runs 3.0.0.'],
            ['high', 'The seomatic licence is invalid', 'Craft reports it in Settings, Plugins.'],
            ['high', 'Craft has no security key', 'Set CRAFT_SECURITY_KEY in the environment.'],
            ['high', 'Dev mode is on in production', 'Craft shows detailed errors to visitors while it is on.'],
            ['medium', 'Admin changes are on in production', 'Settings changed here are not in project config.'],
            ['medium', 'old is abandoned', 'Its author suggests acme/new.'],
            ['medium', 'gone is abandoned', null],
            ['medium', 'Migrations are waiting to run', null],
            ['medium', 'Project config changes are waiting to be applied', null],
            ['medium', 'Failed queue jobs: 2', null],
            ['medium', 'The site is in maintenance mode', null],
            ['low', 'Updates available: 2', 'None is marked critical.'],
            ['low', 'Deprecation warnings: 3', 'Code that a future Craft version will drop.'],
            ['low', 'Disabled plugins: 1', null],
        ],
        'allClear' => [],
    ]);
});

it('says when the update check did not finish', function() {
    expect(summarised(Fixtures::report('update-check-failed'))['highlights'])->toContain(['low', 'The update check did not finish', 'The next report tries again.']);
});

it('leaves production-only notes out for other environments', function() {
    $summary = summarised(healthyWith(['craft.environment' => 'dev', 'config.devMode' => true, 'config.allowAdminChanges' => true]));

    expect($summary['highlights'])->toBe([])
        ->and($summary['allClear'])->not->toContain('Dev mode is off')
    ;
});

it('reads nothing from a body that is not a report', function(string $body) {
    expect(ReportSummary::fromBody($body))->toBeNull();
})->with(['', 'not json', '{"reportVersion":1}', '[]']);
