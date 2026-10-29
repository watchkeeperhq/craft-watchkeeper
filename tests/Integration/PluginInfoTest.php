<?php

declare(strict_types=1);

use craft\enums\LicenseKeyStatus;
use craft\helpers\App;

function withCachedLicenceStatus(string $status, Closure $callback): void
{
    craftCache()->set(App::CACHE_KEY_LICENSE_INFO, ['plugin-watchkeeper' => ['status' => $status]], 60);

    try {
        $callback();
    } finally {
        craftCache()->delete(App::CACHE_KEY_LICENSE_INFO);
    }
}

it('lists the plugin with the fields the report builder reads', function() {
    craftCache()->delete(App::CACHE_KEY_LICENSE_INFO);

    $info = craftApp()->getPlugins()->getAllPluginInfo()['watchkeeper'] ?? [];

    expect($info)->toHaveKeys(['name', 'version'])
        ->toHaveKey('isInstalled', true)
        ->toHaveKey('isEnabled', true)
        ->toHaveKey('licenseKeyStatus', LicenseKeyStatus::Unknown->value)
    ;
});

it('maps the cached licence status to the enum value in the plugin info', function(string $status) {
    withCachedLicenceStatus($status, function() use ($status) {
        expect(craftApp()->getPlugins()->getAllPluginInfo()['watchkeeper'] ?? [])
            ->toHaveKey('licenseKeyStatus', $status)
        ;
    });
})->with(array_map(fn (LicenseKeyStatus $status): array => [$status->value], LicenseKeyStatus::cases()));

it('reads the stored licence status separately from the cached licence info', function() {
    withCachedLicenceStatus(LicenseKeyStatus::Valid->value, function() {
        expect(craftApp()->getPlugins()->getPluginLicenseKeyStatus('watchkeeper'))->toBe(LicenseKeyStatus::Unknown);
    });
});
