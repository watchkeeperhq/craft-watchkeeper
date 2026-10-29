<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\tests\Support\FakeSite;
use watchkeeperhq\watchkeeper\tests\Support\Fixtures;

/**
 * @param array<mixed> $report
 */
function reportBody(array $report): string
{
    return json_encode($report, JSON_THROW_ON_ERROR);
}

it('builds reports with no key outside the protocol schema (CAP-11, CAP-3)', function(string $name) {
    $site = FakeSite::fromFixture($name);

    expect(keysOutsideSchema(reportBody($site->build()), $site->clock->now))->toBe([]);
})->with(fn (): array => Fixtures::names());

it('fails on a key outside the protocol schema at any level (CAP-11)', function(string $path) {
    $site = FakeSite::fromFixture('critical-plugin-release');
    $report = Fixtures::with($site->build(), $path, 'extra');

    expect(keysOutsideSchema(reportBody($report), $site->clock->now))->toBe([$path]);
})->with([
    'top level' => ['siteUrl'],
    'craft' => ['craft.licenseKey'],
    'php' => ['php.extensions'],
    'config' => ['config.securityKey'],
    'updates' => ['updates.notes'],
    'update package' => ['updates.packages.0.notes'],
    'plugin' => ['plugins.0.licenseKey'],
    'health' => ['health.logs'],
]);
