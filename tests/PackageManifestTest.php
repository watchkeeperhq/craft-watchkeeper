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

it('depends only on Craft, sodium and the protocol package', function() {
    expect(array_keys(manifest()['require']))->toBe([
        'php',
        'craftcms/cms',
        'ext-sodium',
        'watchkeeperhq/watchkeeper-protocol',
    ]);
});
