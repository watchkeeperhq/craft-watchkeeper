<?php

declare(strict_types=1);

use watchkeeperhq\protocol\Schema\FieldReader;
use watchkeeperhq\protocol\Schema\ReportValidator;
use watchkeeperhq\watchkeeper\services\ProtocolValues;

it('uses the same patterns and limits as the protocol validator', function(ReflectionClassConstant $protocol) {
    expect(constant(ProtocolValues::class . "::{$protocol->getName()}"))->toBe($protocol->getValue());
})->with(fn (): array => [
    ...array_map(
        fn (string $name): array => [new ReflectionClassConstant(ReportValidator::class, $name)],
        ['VERSION', 'HANDLE', 'PACKAGE_NAME', 'REPLACEMENT', 'MEMORY_LIMIT', 'MIN_PUSH_INTERVAL', 'MAX_PUSH_INTERVAL'],
    ),
    ...array_map(
        fn (string $name): array => [new ReflectionClassConstant(FieldReader::class, $name)],
        ['MAX_STRING_LENGTH', 'MAX_LIST_COUNT', 'MAX_COUNT'],
    ),
]);

it('rejects a matching value longer than the protocol string limit', function() {
    expect(ProtocolValues::matching('a/' . str_repeat('b', 254), ProtocolValues::PACKAGE_NAME))->toBeNull()
        ->and(ProtocolValues::matching('a/' . str_repeat('b', 253), ProtocolValues::PACKAGE_NAME))->not->toBeNull()
    ;
});
