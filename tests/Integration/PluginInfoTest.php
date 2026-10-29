<?php

declare(strict_types=1);

use craft\enums\LicenseKeyStatus;
use craft\helpers\App;
use craft\services\Plugins;
use watchkeeperhq\watchkeeper\adapters\InstalledPlugin;
use watchkeeperhq\watchkeeper\adapters\RuntimePluginsAdapter;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\PluginsWithExtra;
use watchkeeperhq\watchkeeper\tests\Support\ReadCountingCache;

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

it('reads each plugin licence status as Craft does', function(?string $status) {
    $read = fn (): array => [
        array_column((new RuntimePluginsAdapter())->installedPlugins(), 'licenseKeyStatus', 'handle')['watchkeeper'] ?? 'missing',
        is_array($info = craftApp()->getPlugins()->getAllPluginInfo()['watchkeeper'] ?? null) ? $info['licenseKeyStatus'] ?? 'missing' : 'missing',
    ];

    if ($status === null) {
        craftCache()->delete(App::CACHE_KEY_LICENSE_INFO);
        [$ours, $craft] = $read();
        $expected = LicenseKeyStatus::Unknown->value;
    } else {
        withCachedLicenceStatus($status, function() use ($read, &$ours, &$craft) {
            [$ours, $craft] = $read();
        });
        $expected = $status;
    }

    expect($craft)->toBe($expected)
        ->and($ours)->toBe($craft)
    ;
})->with([
    ...array_combine(
        array_map(fn (LicenseKeyStatus $status): string => $status->value, LicenseKeyStatus::cases()),
        array_map(fn (LicenseKeyStatus $status): array => [$status->value], LicenseKeyStatus::cases()),
    ),
    'no cached licence info' => [null],
]);

it('reads the licence info cache once for all installed plugins', function() {
    CraftComponents::save(['cache', 'plugins']);

    try {
        $cache = new ReadCountingCache();
        craftApp()->set('cache', $cache);
        craftApp()->set('plugins', new PluginsWithExtra(
            craftApp()->getPlugins(),
            [
                'aardvark' => ['name' => 'Aardvark', 'packageName' => 'vendor/aardvark', 'version' => '2.1.0'],
                'zebra' => ['name' => 'Zebra', 'packageName' => 'vendor/zebra', 'version' => '3.0.0'],
            ],
            ['aardvark' => ['enabled' => false], 'zebra' => ['enabled' => false]],
        ));
        $cache->set(App::CACHE_KEY_LICENSE_INFO, [
            'plugin-watchkeeper' => ['status' => LicenseKeyStatus::Valid->value],
            'plugin-aardvark' => ['status' => LicenseKeyStatus::Astray->value],
        ], 60);
        $cache->reads = [];

        $plugins = (new RuntimePluginsAdapter())->installedPlugins();
        $reads = $cache->reads;
    } finally {
        CraftComponents::restore();
    }

    expect(array_map(fn (InstalledPlugin $plugin): array => [$plugin->handle, $plugin->version, $plugin->enabled, $plugin->licenseKeyStatus], $plugins))->toBe([
        ['aardvark', '2.1.0', false, LicenseKeyStatus::Astray->value],
        ['watchkeeper', loadedPlugin()->getVersion(), true, LicenseKeyStatus::Valid->value],
        ['zebra', '3.0.0', false, LicenseKeyStatus::Unknown->value],
    ])
        ->and($reads)->toBe([$cache->buildKey(App::CACHE_KEY_LICENSE_INFO) => 1])
    ;
});

/**
 * @return list<array{string, mixed, mixed, bool, mixed}>
 */
function craftInstalledPluginRows(): array
{
    $rows = [];

    foreach (craftApp()->getPlugins()->getAllPluginInfo() as $handle => $info) {
        if (is_array($info) && ($info['isInstalled'] ?? false) === true) {
            $rows[] = [(string) $handle, $info['packageName'] ?? null, $info['version'] ?? null, ($info['isEnabled'] ?? null) === true, $info['licenseKeyStatus'] ?? null];
        }
    }

    return $rows;
}

/**
 * @return list<array{string, ?string, ?string, ?bool, ?string}>
 */
function adapterPluginRows(): array
{
    return array_map(
        fn (InstalledPlugin $plugin): array => [$plugin->handle, $plugin->packageName, $plugin->version, $plugin->enabled, $plugin->licenseKeyStatus],
        (new RuntimePluginsAdapter())->installedPlugins(),
    );
}

it('lists the same installed plugins as Craft\'s plugin info, enabled and with a licence status', function() {
    withCachedLicenceStatus(LicenseKeyStatus::Trial->value, function() use (&$craft, &$ours) {
        $craft = craftInstalledPluginRows();
        $ours = adapterPluginRows();
    });

    expect($craft)->toBe([['watchkeeper', 'watchkeeperhq/craft-watchkeeper', loadedPlugin()->getVersion(), true, 'trial']])
        ->and($ours)->toBe($craft)
    ;
});

it('lists a plugin disabled in general config as Craft does', function() {
    $general = craftApp()->getConfig()->getGeneral();
    $disabled = $general->disabledPlugins;
    CraftComponents::save(['plugins']);
    $instance = Plugin::getInstance();

    try {
        $general->disabledPlugins = ['watchkeeper'];
        craftApp()->set('plugins', new Plugins());
        $craft = craftInstalledPluginRows();
        $ours = adapterPluginRows();
    } finally {
        $general->disabledPlugins = $disabled;
        CraftComponents::restore();
        Plugin::setInstance($instance);
    }

    expect($craft)->toHaveCount(1)
        ->and($craft[0][3] ?? null)->toBeFalse()
        ->and($ours)->toBe($craft)
    ;
});

it('keeps listing plugins with an unknown licence status when Craft has no cache', function() {
    CraftComponents::save(['cache']);

    try {
        craftApp()->set('cache', null);
        $ours = adapterPluginRows();
    } finally {
        CraftComponents::restore();
    }

    expect($ours)->toBe([['watchkeeper', 'watchkeeperhq/craft-watchkeeper', loadedPlugin()->getVersion(), true, LicenseKeyStatus::Unknown->value]]);
});

it('reports no licence status when the cached status is not a string, where Craft passes the raw value on', function(mixed $status) {
    craftCache()->set(App::CACHE_KEY_LICENSE_INFO, ['plugin-watchkeeper' => ['status' => $status]], 60);

    try {
        $craft = craftInstalledPluginRows();
        $ours = adapterPluginRows();
    } finally {
        craftCache()->delete(App::CACHE_KEY_LICENSE_INFO);
    }

    expect(array_column($craft, 4))->toBe([$status])
        ->and(array_column($ours, 0))->toBe(['watchkeeper'])
        ->and(array_column($ours, 4))->toBe([null])
    ;
})->with([[5], [true], [['valid']]]);
