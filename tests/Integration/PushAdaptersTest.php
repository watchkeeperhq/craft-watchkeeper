<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\adapters\CachePushStateReader;
use watchkeeperhq\watchkeeper\adapters\CachePushStateWriter;
use watchkeeperhq\watchkeeper\adapters\CraftAgentLog;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\MemoryLogTarget;
use yii\caching\ArrayCache;

class DurationRecordingCache extends ArrayCache
{
    /** @var array<string, int> */
    public array $durations = [];

    public bool $refusing = false;

    protected function setValue($key, $value, $duration): bool
    {
        $this->durations[$key] = $duration;

        return ! $this->refusing && parent::setValue($key, $value, $duration);
    }
}

function durationCache(): DurationRecordingCache
{
    $cache = craftApp()->getCache();

    return $cache instanceof DurationRecordingCache ? $cache : throw new RuntimeException('The cache is not recording durations.');
}

beforeEach(function() {
    CraftComponents::save(['cache']);
    craftApp()->set('cache', new DurationRecordingCache());
});

afterEach(function() {
    CraftComponents::restore();
});

it('writes the last attempt and last success as plain integers that status reads back, without expiry', function() {
    $writer = new CachePushStateWriter();
    $reader = new CachePushStateReader();

    $writer->recordAttempt(1800000000);
    $writer->recordSuccess(1799996400);

    expect($reader->lastAttempt())->toBe(1800000000)
        ->and($reader->lastSuccess())->toBe(1799996400)
        ->and(craftCache()->get(PushStateReader::LAST_ATTEMPT_KEY))->toBe(1800000000)
        ->and(craftCache()->get(PushStateReader::LAST_SUCCESS_KEY))->toBe(1799996400)
        ->and(durationCache()->durations)->toBe([
            durationCache()->buildKey(PushStateReader::LAST_ATTEMPT_KEY) => 0,
            durationCache()->buildKey(PushStateReader::LAST_SUCCESS_KEY) => 0,
        ])
    ;
});

it('overwrites an earlier attempt and leaves the last success alone', function() {
    $writer = new CachePushStateWriter();
    $writer->recordSuccess(1700000000);
    $writer->recordAttempt(1700000000);

    $writer->recordAttempt(1800000000);

    expect((new CachePushStateReader())->lastAttempt())->toBe(1800000000)
        ->and((new CachePushStateReader())->lastSuccess())->toBe(1700000000)
    ;
});

it('throws when the cache refuses the write', function(string $method) {
    durationCache()->refusing = true;

    expect(fn () => (new CachePushStateWriter())->{$method}(1800000000))->toThrow(RuntimeException::class, 'The push state was not saved.');
})->with(['recordAttempt', 'recordSuccess']);

it('throws when Craft has no cache', function() {
    craftApp()->set('cache', null);

    expect(fn () => (new CachePushStateWriter())->recordAttempt(1800000000))->toThrow(RuntimeException::class, 'Craft has no cache component.');
});

it('logs one warning line with the reason code and identifiers under the plugin category', function() {
    Craft::getLogger()->flush(true);
    $targets = craftApp()->getLog()->targets;
    $target = new MemoryLogTarget();
    craftApp()->getLog()->targets = ['memory' => $target];

    try {
        (new CraftAgentLog())->warning('rejected', ['keyId' => 'LlSGXeF_TbwKbCPnIfyKhg', 'status' => 401]);
        (new CraftAgentLog())->warning('push_failed');
        Craft::getLogger()->flush(true);
    } finally {
        craftApp()->getLog()->targets = $targets;
    }

    expect($target->lines)->toBe([
        ['level' => 'warning', 'category' => 'watchkeeper', 'text' => 'reason=rejected keyId=LlSGXeF_TbwKbCPnIfyKhg status=401'],
        ['level' => 'warning', 'category' => 'watchkeeper', 'text' => 'reason=push_failed'],
    ]);
});
