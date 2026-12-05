<?php

declare(strict_types=1);

use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\ConfiguredSettings;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\services\PrivateKeyReference;
use watchkeeperhq\watchkeeper\services\SettingMessages;

it('says what is wrong with each invalid setting in words that never repeat its value (CAP-1)', function() {
    $key = KeyPair::generate()->secretKeyBase64Url();
    $configured = new ConfiguredSettings('http://dashboard.example.com/secret-path', RuntimeAgentAdapter::UNUSABLE, 60, 'maybe', 600);

    $messages = SettingMessages::invalid($configured, $key);

    expect($messages)->toBe([
        'dashboardUrl' => 'Dashboard base URL is not canonical: scheme must be https.',
        'privateKey' => SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE,
        'pushInterval' => 'The push interval must be a whole number of seconds from 900 to 86400.',
        'webTrigger' => 'The web trigger must be true or false.',
        'timeout' => 'The timeout must be a whole number of seconds from 1 to 60.',
    ])
        ->and(implode(' ', $messages))->not->toContain($key)
        ->and(implode(' ', $messages))->not->toContain('secret-path')
    ;
});

it('names the variable whose value is not a valid key', function() {
    expect(SettingMessages::invalid(new ConfiguredSettings(null, 'not-a-key', null, null, null), '$WK_KEY'))->toBe([
        'privateKey' => 'WK_KEY does not hold a valid Watchkeeper private key. Generate a key and set WK_KEY to it.',
    ]);
});

it('reports a dashboard URL that is not text', function() {
    expect(SettingMessages::invalid(new ConfiguredSettings(5, null, null, null, null), null))->toBe([
        'dashboardUrl' => 'The dashboard URL must be an https URL.',
    ]);
});

it('says when the dashboard URL variable holds no usable value', function() {
    expect(SettingMessages::invalid(new ConfiguredSettings(RuntimeAgentAdapter::UNUSABLE, null, null, null, null), null))->toBe([
        'dashboardUrl' => 'The environment variable for the dashboard URL does not hold a usable value.',
    ]);
});

it('leaves settings that are missing or valid alone', function() {
    expect(SettingMessages::invalid(new ConfiguredSettings(null, null, null, null, null), null))->toBe([]);
});

it('accepts only a lone $NAME as a private key reference (AD-4)', function(bool|float|int|string|null $value, ?string $name) {
    expect(PrivateKeyReference::isReference($value))->toBe($name !== null)
        ->and(PrivateKeyReference::variableName($value))->toBe($name)
    ;
})->with([
    'plain' => ['$WATCHKEEPER_PRIVATE_KEY', 'WATCHKEEPER_PRIVATE_KEY'],
    'leading underscore' => ['$_KEY', '_KEY'],
    'lower case' => ['$wk_key2', 'wk_key2'],
    'braced' => ['${WATCHKEEPER_PRIVATE_KEY}', null],
    'literal key' => [KeyPair::fromSeed(str_repeat("\x0c", SODIUM_CRYPTO_SIGN_SEEDBYTES))->secretKeyBase64Url(), null],
    'leading digit' => ['$1KEY', null],
    'alias' => ['@webroot', null],
    'embedded' => ['prefix$KEY', null],
    'trailing newline' => ["\$KEY\n", null],
    'dollar alone' => ['$', null],
    'dollar and a key that fits a name' => ['$' . keyShapedLikeAVariableName(), null],
    'number' => [5, null],
    'null' => [null, null],
]);
