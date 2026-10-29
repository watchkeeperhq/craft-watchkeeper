<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\console\controllers\KeygenController;
use watchkeeperhq\watchkeeper\services\Keygen;

class CapturingKeygenController extends KeygenController
{
    public string $output = '';

    public function stdout($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }
}

/**
 * @return array{int, string}
 */
function runKeygen(?string $serverValue, bool $force = false, ?string $processValue = null): array
{
    $variable = Keygen::ENV_VARIABLE;
    $previousServer = $_SERVER[$variable] ?? null;
    $previousProcess = getenv($variable);

    unset($_SERVER[$variable]);
    putenv($variable);

    if ($serverValue !== null) {
        $_SERVER[$variable] = $serverValue;
    }

    if ($processValue !== null) {
        putenv("$variable=$processValue");
    }

    try {
        $controller = new CapturingKeygenController('keygen', craftApp());
        $controller->force = $force;
        $exitCode = $controller->actionIndex();
    } finally {
        unset($_SERVER[$variable]);
        putenv($variable);

        if ($previousServer !== null) {
            $_SERVER[$variable] = $previousServer;
        }

        if ($previousProcess !== false) {
            putenv("$variable=$previousProcess");
        }
    }

    return [$exitCode, $controller->output];
}

it('prints the env line, public key and fingerprint on the first run', function() {
    [$exitCode, $output] = runKeygen(null);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain(Keygen::ENV_VARIABLE . '=')
        ->and($output)->toContain('Fingerprint:')
    ;
});

it('refuses without printing key material when a key is set', function() {
    [$exitCode, $output] = runKeygen('existing-secret');

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('--force')
        ->and($output)->not->toContain('existing-secret')
        ->and($output)->not->toContain(Keygen::ENV_VARIABLE . '=')
    ;
});

it('generates a new key when forced and says the old one is unchanged', function() {
    [$exitCode, $output] = runKeygen('existing-secret', true);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain(Keygen::ENV_VARIABLE . '=')
        ->and($output)->toContain('is unchanged')
        ->and($output)->not->toContain('existing-secret')
    ;
});

it('reads the key from the process environment when the server array lacks it', function() {
    [$exitCode, $output] = runKeygen(null, false, 'from-getenv');

    expect($exitCode)->toBe(1)
        ->and($output)->not->toContain('from-getenv')
    ;
});

it('exposes the force option', function() {
    expect((new KeygenController('keygen', craftApp()))->options('index'))->toContain('force');
});
