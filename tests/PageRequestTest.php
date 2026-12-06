<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\services\PageRequest;

it('reads a known step, tab and view from the query string and ignores anything else', function(mixed $step, mixed $tab, mixed $view, ?int $expectedStep, ?string $expectedTab, ?string $expectedView) {
    $request = PageRequest::fromQuery($step, $tab, $view);

    expect([$request->step, $request->tab, $request->view])->toBe([$expectedStep, $expectedTab, $expectedView]);
})->with([
    'step, tab and view' => ['2', 'schedule', 'sent', 2, 'schedule', 'sent'],
    'last step and replace key' => ['4', 'preview', 'replace-key', 4, 'preview', 'replace-key'],
    'nothing' => [null, null, null, null, null, null],
    'step past the last' => ['5', 'other', 'other', null, null, null],
    'step zero' => ['0', null, null, null, null, null],
    'step with text' => ['2a', null, null, null, null, null],
    'step as a list' => [['2'], ['status'], ['sent'], null, null, null],
]);
