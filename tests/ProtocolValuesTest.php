<?php

declare(strict_types=1);

use watchkeeperhq\protocol\schema\Patterns;
use watchkeeperhq\watchkeeper\services\ProtocolValues;

it('rejects a matching value longer than the protocol string limit', function() {
    expect(ProtocolValues::matching('a/' . str_repeat('b', 254), Patterns::PACKAGE_NAME))->toBeNull()
        ->and(ProtocolValues::matching('a/' . str_repeat('b', 253), Patterns::PACKAGE_NAME))->not->toBeNull()
    ;
});
