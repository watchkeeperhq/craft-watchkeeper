<?php

declare(strict_types=1);

use watchkeeperhq\protocol\schema\ReportValidator;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\tests\Support\FakeSite;
use watchkeeperhq\watchkeeper\tests\Support\Fixtures;

it('encodes the builder output with fixed flags (CAP-3)', function(string $name) {
    $site = FakeSite::fromFixture($name);
    $report = $site->build();
    $pushInterval = is_int($report['pushInterval']) ? $report['pushInterval'] : 0;
    $agentVersion = is_string($report['agentVersion']) ? $report['agentVersion'] : '';

    $body = (new ReportEncoder($site->builder()))->encode($pushInterval, $agentVersion, 10);

    expect($body)->toBe(json_encode(Fixtures::report($name), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
        ->and(json_decode($body, true, 512, JSON_THROW_ON_ERROR))->toBe($report)
        ->and((new ReportValidator())->validate($body, $site->clock->now)->droppedKeys)->toBe(0)
    ;
})->with(fn (): array => Fixtures::names());

it('leaves slashes in package names unescaped', function() {
    $site = FakeSite::fromFixture('critical-craft-release');

    $body = (new ReportEncoder($site->builder()))->encode(3600, '1.0.0', 10);

    expect($body)->toContain('"craftcms/cms"')
        ->and($body)->not->toContain('\\/')
        ->and(ReportEncoder::FLAGS)->toBe(JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    ;
});
