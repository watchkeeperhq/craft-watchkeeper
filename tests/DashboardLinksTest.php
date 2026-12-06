<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\services\DashboardLinks;
use watchkeeperhq\watchkeeper\services\SettingProblem;

it('builds the pre-filled Add site link with the agreed query names from the canonical dashboard address', function() {
    $links = DashboardLinks::for('https://Dashboard.Example.com:8443/base?token=query-secret#fragment') ?? throw new RuntimeException('No links.');

    expect($links->addSite('Yorkshire & Co', 'https://www.example.com/', 'production', 'pk-1_2'))
        ->toBe('https://dashboard.example.com:8443/base/sites/create?name=Yorkshire%20%26%20Co&base_url=https%3A%2F%2Fwww.example.com%2F&environment=production&public_key=pk-1_2')
        ->and($links->sites())->toBe('https://dashboard.example.com:8443/base/sites')
        ->and($links->home())->toBe('https://dashboard.example.com:8443/base/')
    ;
});

it('leaves out the values the site does not have', function() {
    $links = DashboardLinks::for('https://app.watchkeeperhq.com') ?? throw new RuntimeException('No links.');

    expect($links->addSite('', 'https://www.example.com/', null, 'pk'))->toBe('https://app.watchkeeperhq.com/sites/create?base_url=https%3A%2F%2Fwww.example.com%2F&public_key=pk');
});

it('builds no links without a valid dashboard address', function(string|SettingProblem $url) {
    expect(DashboardLinks::for($url))->toBeNull();
})->with([
    'missing' => [SettingProblem::Missing],
    'http' => ['http://dashboard.example.com'],
    'userinfo' => ['https://user:pass@dashboard.example.com'],
]);
