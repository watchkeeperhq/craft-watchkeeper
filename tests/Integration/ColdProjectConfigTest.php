<?php

declare(strict_types=1);

/**
 * @return list<bool>
 */
function pendingProjectConfigInFreshProcess(): array
{
    $process = proc_open(
        [PHP_BINARY, '-d', 'pcov.enabled=0', __DIR__ . '/../Support/cold-pending-config.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start the probe.');
    }

    $lines = explode(PHP_EOL, trim((string) stream_get_contents($pipes[1])));
    proc_close($process);

    /** @var list<bool> */
    return json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);
}

it('gives Craft\'s answer on the first check in a fresh process, with and without pending changes', function() {
    $file = craftApp()->getPath()->getProjectConfigFilePath();
    $original = (string) file_get_contents($file);
    $modified = (int) filemtime($file);

    $clean = pendingProjectConfigInFreshProcess();

    try {
        file_put_contents($file, str_replace('name: \'Watchkeeper test\'', 'name: \'Renamed outside Craft\'', $original, $count));
        expect($count)->toBe(1);
        touch($file, $modified + 10);
        $pending = pendingProjectConfigInFreshProcess();
    } finally {
        file_put_contents($file, $original);
        touch($file, $modified);
    }

    expect($clean)->toBe([false, false])
        ->and($pending)->toBe([true, true])
        ->and(pendingProjectConfigInFreshProcess())->toBe([false, false])
    ;
});
