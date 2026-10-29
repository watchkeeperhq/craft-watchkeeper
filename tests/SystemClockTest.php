<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\services\SystemClock;

it('reads the current Unix time', function() {
    $before = time();
    $now = (new SystemClock())->now();

    expect($now)->toBeGreaterThanOrEqual($before)
        ->toBeLessThanOrEqual(time())
    ;
});
