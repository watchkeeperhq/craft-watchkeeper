<?php

declare(strict_types=1);

use watchkeeperhq\protocol\Keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\ConfiguredSettings;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\services\AgentSettings;
use watchkeeperhq\watchkeeper\services\SettingProblem;

function configuredSettings(
    bool|float|int|string|null $dashboardUrl = null,
    bool|float|int|string|null $privateKey = null,
    bool|float|int|string|null $pushInterval = null,
    bool|float|int|string|null $webTrigger = null,
    bool|float|int|string|null $timeout = null,
): ConfiguredSettings {
    return new ConfiguredSettings($dashboardUrl, $privateKey, $pushInterval, $webTrigger, $timeout);
}

it('uses the documented defaults and reports the required settings as not configured (CAP-3)', function() {
    $settings = AgentSettings::from(configuredSettings());

    expect($settings->pushInterval)->toBe(3600)
        ->and($settings->webTrigger)->toBeTrue()
        ->and($settings->timeout)->toBe(10)
        ->and($settings->problems())->toBe([
            'dashboardUrl' => SettingProblem::Missing,
            'privateKey' => SettingProblem::Missing,
        ])
    ;
});

it('treats empty strings like unset values', function() {
    $settings = AgentSettings::from(configuredSettings('', '', '', '', ''));

    expect($settings->problems())->toBe([
        'dashboardUrl' => SettingProblem::Missing,
        'privateKey' => SettingProblem::Missing,
    ])
        ->and([$settings->pushInterval, $settings->webTrigger, $settings->timeout])->toBe([3600, true, 10])
    ;
});

it('accepts a complete configuration with no problems', function() {
    $keyPair = KeyPair::fromSeed(str_repeat("\x01", SODIUM_CRYPTO_SIGN_SEEDBYTES));
    $settings = AgentSettings::from(configuredSettings('https://dashboard.example.com/ingest', $keyPair->secretKeyBase64Url(), 900, false, 5));

    expect($settings->problems())->toBe([])
        ->and($settings->dashboardUrl)->toBe('https://dashboard.example.com/ingest')
        ->and($settings->keyPair instanceof KeyPair ? $settings->keyPair->keyId()->value : null)->toBe($keyPair->keyId()->value)
        ->and([$settings->pushInterval, $settings->webTrigger, $settings->timeout])->toBe([900, false, 5])
    ;
});

it('reads numbers and switches given as environment strings', function() {
    $settings = AgentSettings::from(configuredSettings(pushInterval: '7200', webTrigger: 'off', timeout: '30'));

    expect([$settings->pushInterval, $settings->webTrigger, $settings->timeout])->toBe([7200, false, 30]);
});

it('accepts the web trigger as a boolean word or digit', function(bool|int|string $value, bool $expected) {
    expect(AgentSettings::from(configuredSettings(webTrigger: $value))->webTrigger)->toBe($expected);
})->with([
    [true, true],
    [false, false],
    [1, true],
    [0, false],
    ['1', true],
    ['0', false],
    ['yes', true],
    ['no', false],
    ['on', true],
]);

it('accepts the push interval limits of the protocol', function(int $interval) {
    expect(AgentSettings::from(configuredSettings(pushInterval: $interval))->pushInterval)->toBe($interval);
})->with([[60], [86400]]);

it('names a malformed setting as invalid', function(string $name, ConfiguredSettings $configured) {
    expect(AgentSettings::from($configured)->problems())->toHaveKey($name, SettingProblem::Invalid);
})->with([
    'http dashboard url' => ['dashboardUrl', configuredSettings(dashboardUrl: 'http://dashboard.example.com/ingest')],
    'dashboard url without a scheme' => ['dashboardUrl', configuredSettings(dashboardUrl: 'dashboard.example.com')],
    'dashboard url that is not a url' => ['dashboardUrl', configuredSettings(dashboardUrl: 'https://')],
    'dashboard url with a space in the host' => ['dashboardUrl', configuredSettings(dashboardUrl: 'https://exa mple.com/')],
    'dashboard url from an unusable env value' => ['dashboardUrl', configuredSettings(dashboardUrl: RuntimeAgentAdapter::UNUSABLE)],
    'private key from an unusable env value' => ['privateKey', configuredSettings(privateKey: RuntimeAgentAdapter::UNUSABLE)],
    'push interval with a fraction' => ['pushInterval', configuredSettings(pushInterval: 3600.5)],
    'push interval as a whole float' => ['pushInterval', configuredSettings(pushInterval: 3600.0)],
    'push interval from an unusable env value' => ['pushInterval', configuredSettings(pushInterval: RuntimeAgentAdapter::UNUSABLE)],
    'web trigger as a float' => ['webTrigger', configuredSettings(webTrigger: 1.0)],
    'web trigger from an unusable env value' => ['webTrigger', configuredSettings(webTrigger: RuntimeAgentAdapter::UNUSABLE)],
    'timeout as a float from the config file' => ['timeout', configuredSettings(timeout: 1.9)],
    'timeout from an unusable env value' => ['timeout', configuredSettings(timeout: RuntimeAgentAdapter::UNUSABLE)],
    'dashboard url from a boolean env value' => ['dashboardUrl', configuredSettings(dashboardUrl: true)],
    'private key that is not base64url' => ['privateKey', configuredSettings(privateKey: 'not a key!')],
    'private key of the wrong length' => ['privateKey', configuredSettings(privateKey: 'AAAA')],
    'private key that is a public key' => ['privateKey', configuredSettings(privateKey: KeyPair::generate()->publicKeyBase64Url())],
    'private key from a boolean env value' => ['privateKey', configuredSettings(privateKey: false)],
    'private key as a number' => ['privateKey', configuredSettings(privateKey: 12345)],
    'push interval below the protocol minimum' => ['pushInterval', configuredSettings(pushInterval: 59)],
    'push interval above the protocol maximum' => ['pushInterval', configuredSettings(pushInterval: 86401)],
    'push interval that is not a number' => ['pushInterval', configuredSettings(pushInterval: 'hourly')],
    'push interval that is negative' => ['pushInterval', configuredSettings(pushInterval: '-3600')],
    'push interval as a boolean' => ['pushInterval', configuredSettings(pushInterval: true)],
    'web trigger that is not a switch' => ['webTrigger', configuredSettings(webTrigger: 'sometimes')],
    'web trigger as another number' => ['webTrigger', configuredSettings(webTrigger: 2)],
    'zero timeout' => ['timeout', configuredSettings(timeout: 0)],
    'timeout above the maximum' => ['timeout', configuredSettings(timeout: 61)],
    'timeout with a fraction' => ['timeout', configuredSettings(timeout: '2.5')],
]);

it('rejects a private key whose public half was altered', function() {
    $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    $tampered = substr($secret, 0, 32) . str_repeat("\x00", 32);
    $encoded = sodium_bin2base64($tampered, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

    expect(AgentSettings::from(configuredSettings(privateKey: $encoded))->keyPair)->toBe(SettingProblem::Invalid);
});

it('rejects a dashboard URL whose host, port or base path would not sign canonically', function(string $url) {
    expect(AgentSettings::from(configuredSettings(dashboardUrl: $url))->dashboardUrl)->toBe(SettingProblem::Invalid);
})->with([
    'trailing-dot host' => ['https://dashboard.example.com./'],
    'port zero' => ['https://dashboard.example.com:0/'],
    'dot segment' => ['https://dashboard.example.com/base/./watch'],
    'dot-dot segment' => ['https://dashboard.example.com/base/../watch'],
    'trailing dot segment' => ['https://dashboard.example.com/base/..'],
    'encoded dot segment' => ['https://dashboard.example.com/base/%2e%2E/watch'],
    'encoded single dot segment' => ['https://dashboard.example.com/%2E/watch'],
    'reserved character' => ['https://dashboard.example.com/base;v=1'],
    'sub-delimiter' => ['https://dashboard.example.com/a,b'],
    'colon in path' => ['https://dashboard.example.com/a:b'],
    'broken escape' => ['https://dashboard.example.com/a%2'],
    'non-hex escape' => ['https://dashboard.example.com/a%zz'],
    'raw non-ascii' => ["https://dashboard.example.com/caf\u{e9}"],
]);

it('accepts a dashboard URL with unreserved characters, escapes and dots inside segments', function(string $url) {
    expect(AgentSettings::from(configuredSettings(dashboardUrl: $url))->dashboardUrl)->toBe($url);
})->with([
    'no path' => ['https://dashboard.example.com'],
    'root' => ['https://dashboard.example.com/'],
    'unreserved characters' => ['https://dashboard.example.com/a-b_c.d~e/F9'],
    'escapes' => ['https://dashboard.example.com/caf%C3%A9/a%20b'],
    'dots inside a segment' => ['https://dashboard.example.com/.well/v1.2/...'],
    'explicit port' => ['https://dashboard.example.com:8443/base'],
    'empty segments' => ['https://dashboard.example.com//base//'],
    'query and fragment' => ['https://dashboard.example.com/base?token=a;b#frag'],
]);
