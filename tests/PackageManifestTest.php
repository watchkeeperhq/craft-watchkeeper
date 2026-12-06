<?php

declare(strict_types=1);

it('is a Craft plugin with the watchkeeper handle', function() {
    expect(manifest()['type'])->toBe('craft-plugin')
        ->and(manifest()['extra']['handle'])->toBe('watchkeeper')
    ;
});

it('targets Craft 5.10 and later Craft 5 releases, the oldest CI proves', function() {
    expect(manifest()['require']['craftcms/cms'])->toBe('^5.10');
});

it('is MIT licensed, as the Plugin Store requires of a free plugin', function() {
    $licence = (string) file_get_contents(__DIR__ . '/../LICENSE');

    expect(manifest()['license'])->toBe('MIT')
        ->and($licence)->toStartWith("MIT License\n\nCopyright (c) 2026 Mike Stephens\n")
    ;
});

it('ships the plugin icon and its mask in one colour, Ink on white, never the teal accent', function() {
    $icon = (string) file_get_contents(__DIR__ . '/../src/icon.svg');
    $mask = (string) file_get_contents(__DIR__ . '/../src/icon-mask.svg');
    preg_match_all('/#[0-9A-Fa-f]{6}\b/', $icon, $colours);

    expect(array_values(array_unique(array_map(strtoupper(...), $colours[0]))))->toBe(['#FFFFFF', '#141A21'])
        ->and($mask)->toStartWith('<svg')
        ->and(strtoupper($icon . $mask))->not->toContain('#1D6670')
    ;
});
