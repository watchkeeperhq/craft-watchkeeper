<?php

declare(strict_types=1);

use craft\services\Api;
use craft\services\Updates;
use yii\caching\ArrayCache;

class RecordingCache extends ArrayCache
{
    /** @var list<array{key: string, value: array<array-key, mixed>, duration: int}> */
    public array $writes = [];

    public function set($key, $value, $duration = null, $dependency = null): bool
    {
        if (is_string($key) && is_array($value) && is_int($duration)) {
            $this->writes[] = ['key' => $key, 'value' => $value, 'duration' => $duration];
        }

        return parent::set($key, $value, $duration, $dependency);
    }
}

class OfflineApi extends Api
{
    public int $calls = 0;

    public function getUpdates(array $maxVersions = []): never
    {
        $this->calls++;

        throw new RuntimeException('offline');
    }
}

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

afterEach(function() {
    craftApp()->set('api', new Api());
    craftApp()->set('cache', new yii\caching\FileCache(['cachePath' => '@storage/runtime/cache']));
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
