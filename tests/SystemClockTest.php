<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use watchkeeperhq\watchkeeper\services\SystemClock;

it('reads the current time as a PSR-20 clock', function() {
    $before = time();
    $now = (new SystemClock())->now()->getTimestamp();

    expect(new SystemClock())->toBeInstanceOf(ClockInterface::class)
        ->and($now)->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual(time())
    ;
});
