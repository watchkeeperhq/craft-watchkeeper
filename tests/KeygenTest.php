<?php

declare(strict_types=1);

use watchkeeperhq\protocol\keys\KeyId;
use watchkeeperhq\watchkeeper\services\Keygen;
use watchkeeperhq\watchkeeper\services\CommandResult;

const ENV_PREFIX = 'WATCHKEEPER_PRIVATE_KEY=';

$lineAfter = function(CommandResult $result, string $label): string {
    $index = array_search($label, $result->lines, true);

    return $result->lines[$index + 1];
};

$privateKey = fn (CommandResult $result): string => substr(
    array_values(array_filter($result->lines, fn (string $line): bool => str_starts_with($line, ENV_PREFIX)))[0],
    strlen(ENV_PREFIX),
);

it('prints the env line, public key and fingerprint when no key is configured', function(?string $configured) use ($privateKey, $lineAfter) {
    $result = (new Keygen())->run($configured, false);

    expect($result->exitCode)->toBe(0)
        ->and($privateKey($result))->not->toBe('')
        ->and($lineAfter($result, 'Paste this public key into the dashboard:'))->not->toBe('')
        ->and($lineAfter($result, 'Fingerprint:'))->not->toBe('')
        ->and($result->lines)->toHaveCount(6)
    ;
})->with([[null], ['']]);

it('refuses without force when a key exists and prints no key material', function() use ($privateKey) {
    $existing = $privateKey((new Keygen())->run(null, false));

    $result = (new Keygen())->run($existing, false);
    $output = implode("\n", $result->lines);

    expect($result->exitCode)->toBe(1)
        ->and($output)->toContain('WATCHKEEPER_PRIVATE_KEY')
        ->and($output)->toContain('--force')
        ->and($output)->not->toContain($existing)
        ->and($output)->not->toContain('=')
    ;
});

it('treats any non-empty value as a configured key', function(string $configured) {
    expect((new Keygen())->run($configured, false)->exitCode)->toBe(1);
})->with(['0', 'false', 'null', '12345']);

it('generates a new key with force and says the existing one is unchanged', function() use ($privateKey, $lineAfter) {
    $existing = $privateKey((new Keygen())->run(null, false));

    $result = (new Keygen())->run($existing, true);
    $output = implode("\n", $result->lines);

    expect($result->exitCode)->toBe(0)
        ->and($privateKey($result))->not->toBe($existing)
        ->and($output)->not->toContain($existing)
        ->and($output)->toContain('WATCHKEEPER_PRIVATE_KEY is unchanged')
        ->and($lineAfter($result, 'Fingerprint:'))->not->toBe('')
        ->and(substr_count($output, $privateKey($result)))->toBe(1)
    ;
});

it('prints a private key that belongs to the public key and fingerprint', function() use ($privateKey, $lineAfter) {
    $result = (new Keygen())->run(null, false);
    $secret = sodium_base642bin($privateKey($result), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    $public = sodium_base642bin($lineAfter($result, 'Paste this public key into the dashboard:'), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

    assert($secret !== '');

    expect(sodium_crypto_sign_publickey_from_secretkey($secret))->toBe($public)
        ->and($lineAfter($result, 'Fingerprint:'))->toBe(KeyId::fromPublicKey($public)->value)
    ;
});

it('prints the private key only on the env line', function() use ($privateKey) {
    $result = (new Keygen())->run(null, false);
    $secret = $privateKey($result);
    $others = array_filter($result->lines, fn (string $line): bool => ! str_starts_with($line, ENV_PREFIX));

    expect(substr_count(implode("\n", $result->lines), $secret))->toBe(1);

    foreach ($others as $line) {
        expect($line)->not->toContain($secret);
    }
});
