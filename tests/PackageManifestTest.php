<?php

declare(strict_types=1);

it('is a Craft plugin with the watchkeeper handle', function() {
    expect(manifest()['type'])->toBe('craft-plugin')
        ->and(manifest()['extra']['handle'])->toBe('watchkeeper')
    ;
});

it('targets Craft 5 only', function() {
    expect(manifest()['require']['craftcms/cms'])->toBe('^5.0');
});

it('is MIT licensed, as the Plugin Store requires of a free plugin', function() {
    $licence = (string) file_get_contents(__DIR__ . '/../LICENSE');

    expect(manifest()['license'])->toBe('MIT')
        ->and($licence)->toStartWith("MIT License\n\nCopyright (c) 2026 Mike Stephens\n")
    ;
});
