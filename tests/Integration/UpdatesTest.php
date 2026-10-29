<?php

declare(strict_types=1);

use craft\services\Updates;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;
use watchkeeperhq\watchkeeper\tests\Support\RecordingCache;

/**
 * @return array{Updates, OfflineApi, RecordingCache}
 */
function offlineUpdates(): array
{
    $api = new OfflineApi();
    $cache = new RecordingCache();

    craftApp()->set('api', $api);
    craftApp()->set('cache', $cache);

    return [new Updates(), $api, $cache];
}

beforeEach(function() {
    CraftComponents::save(['api', 'cache']);
});

afterEach(function() {
    CraftComponents::restore();
});

it('boots a Craft console application with the plugin installed', function() {
    expect(craftApp())->toBeInstanceOf(craft\console\Application::class)
        ->and(craftApp()->getIsInstalled())->toBeTrue()
        ->and(craftApp()->getPlugins()->isPluginInstalled('watchkeeper'))->toBeTrue()
    ;
});

it('reports no available updates while nothing is cached', function() {
    [$updates] = offlineUpdates();

    expect($updates->getTotalAvailableUpdates())->toBe(0);
});

it('caches an empty array for five minutes when the update check fails', function() {
    [$updates, $api, $cache] = offlineUpdates();

    $model = $updates->getUpdates();

    expect($model->getTotal())->toBe(0)
        ->and($api->calls)->toBe(1)
        ->and($cache->writes)->toHaveCount(1)
        ->and($cache->writes[0]['key'])->toBe($updates->cacheKey)
        ->and($cache->writes[0]['value'])->toBe([])
        ->and($cache->writes[0]['duration'])->toBe(300)
    ;
});

it('derives a failed check from the raw cache entry and reads it without calling the API', function() {
    [$updates, $api, $cache] = offlineUpdates();
    $cache->set($updates->cacheKey, [], 300);

    $raw = $cache->get($updates->cacheKey);

    expect($raw)->toBe([])
        ->and($updates->getUpdates()->getTotal())->toBe(0)
        ->and($api->calls)->toBe(0)
    ;
});
