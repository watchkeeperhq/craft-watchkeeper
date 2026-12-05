<?php

declare(strict_types=1);

use watchkeeperhq\protocol\Keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\services\OnboardingPage;
use watchkeeperhq\watchkeeper\services\Preview;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\services\SettingMessages;
use watchkeeperhq\watchkeeper\services\StatusReport;
use watchkeeperhq\watchkeeper\tests\Support\FakeAgentAdapter;
use watchkeeperhq\watchkeeper\tests\Support\FakeCraftAdapter;
use watchkeeperhq\watchkeeper\tests\Support\FakeOnboardingSources;
use watchkeeperhq\watchkeeper\tests\Support\FakePushState;
use watchkeeperhq\watchkeeper\tests\Support\FakeSite;
use watchkeeperhq\watchkeeper\tests\Support\RecordingLog;

function onboardingKey(): KeyPair
{
    return KeyPair::fromSeed(str_repeat("\x0b", SODIUM_CRYPTO_SIGN_SEEDBYTES));
}

/**
 * @return array{FakeOnboardingSources, FakeAgentAdapter, FakeCraftAdapter}
 */
function onboardingFakes(bool $configured = false): array
{
    $sources = new FakeOnboardingSources();
    $agent = new FakeAgentAdapter();

    if ($configured) {
        $sources->raw['dashboardUrl'] = 'https://dashboard.example.com';
        $agent->dashboardUrl = 'https://dashboard.example.com';
        $agent->privateKey = onboardingKey()->secretKeyBase64Url();
    }

    return [$sources, $agent, new FakeCraftAdapter()];
}

/**
 * @return array{
 *     complete: bool,
 *     fields: array<string, array{value: string, overridden: bool, errors: list<string>, warning: ?string}>,
 *     keyCheck: array{found: bool, message: string, fingerprint: ?string},
 *     envVariable: string,
 *     card: ?array{siteName: string, baseUrl: string, environment: ?string, publicKey: string, fingerprint: string},
 *     environmentNames: list<string>,
 *     status: ?list<string>,
 *     preview: ?string,
 * }
 */
function onboardingVariables(FakeOnboardingSources $sources, FakeAgentAdapter $agent, FakeCraftAdapter $craft): array
{
    $encoder = new ReportEncoder(FakeSite::fromFixture('healthy')->builder());

    return (new OnboardingPage(
        $sources,
        $agent,
        $craft,
        new StatusReport($agent, new FakePushState(), new RecordingLog()),
        new Preview($agent, $encoder),
    ))->variables();
}

it('starts the wizard on a fresh install with no status, preview or dashboard card (CAP-1)', function() {
    $variables = onboardingVariables(...onboardingFakes());

    expect($variables['complete'])->toBeFalse()
        ->and($variables['status'])->toBeNull()
        ->and($variables['preview'])->toBeNull()
        ->and($variables['card'])->toBeNull()
        ->and($variables['envVariable'])->toBe('WATCHKEEPER_PRIVATE_KEY')
        ->and($variables['environmentNames'])->toBe(['$WATCHKEEPER_PRIVATE_KEY'])
        ->and($variables['keyCheck'])->toBe([
            'found' => false,
            'message' => "WATCHKEEPER_PRIVATE_KEY is not set, or is empty, in this environment. Add the line from the previous step to the .env file or the host's environment panel.",
            'fingerprint' => null,
        ])
        ->and($variables['fields'])->toBe([
            'dashboardUrl' => ['value' => '', 'overridden' => false, 'errors' => [], 'warning' => null],
            'privateKey' => ['value' => '$WATCHKEEPER_PRIVATE_KEY', 'overridden' => false, 'errors' => [], 'warning' => null],
            'pushInterval' => ['value' => '3600', 'overridden' => false, 'errors' => [], 'warning' => null],
            'webTrigger' => ['value' => 'true', 'overridden' => false, 'errors' => [], 'warning' => null],
            'timeout' => ['value' => '10', 'overridden' => false, 'errors' => [], 'warning' => null],
        ])
    ;
});

it('shows status, the escaped preview and the Add site values once setup is complete (CAP-1, CAP-3)', function() {
    [$sources, $agent, $craft] = onboardingFakes(true);
    $sources->raw['webTrigger'] = false;

    $variables = onboardingVariables($sources, $agent, $craft);
    $preview = is_string($variables['preview']) ? json_decode($variables['preview'], true, 512, JSON_THROW_ON_ERROR) : null;

    expect($variables['complete'])->toBeTrue()
        ->and($variables['status'])->toBe((new StatusReport($agent, new FakePushState(), new RecordingLog()))->run()->lines)
        ->and($variables['preview'])->toContain(PHP_EOL . '    "agentVersion": "1.0.0"')
        ->and($preview)->toBe(json_decode((new Preview($agent, new ReportEncoder(FakeSite::fromFixture('healthy')->builder())))->run()->lines[0], true))
        ->and($variables['keyCheck'])->toBe(['found' => true, 'message' => 'WATCHKEEPER_PRIVATE_KEY holds a valid private key.', 'fingerprint' => onboardingKey()->keyId()->value])
        ->and($variables['fields']['webTrigger']['value'])->toBe('false')
        ->and($variables['card'])->toBe([
            'siteName' => 'Example site',
            'baseUrl' => 'https://www.example.com/',
            'environment' => 'Production',
            'publicKey' => onboardingKey()->publicKeyBase64Url(),
            'fingerprint' => onboardingKey()->keyId()->value,
        ])
    ;
});

it('names the environment as the dashboard\'s Add site form does', function(?string $environment, ?string $label) {
    [$sources, $agent, $craft] = onboardingFakes(true);
    $craft->environment = $environment;
    $sources->siteName = null;
    $sources->siteBaseUrl = null;

    $card = onboardingVariables($sources, $agent, $craft)['card'];

    expect(is_array($card) ? [$card['environment'], $card['siteName'], $card['baseUrl']] : null)->toBe([$label, '', '']);
})->with([
    'staging' => ['stage', 'Staging'],
    'development' => ['local', 'Development'],
    'unrecognised' => ['qa', null],
    'unset' => [null, null],
]);

it('shows the report failure instead of a preview when the report cannot be built', function() {
    [$sources, $agent, $craft] = onboardingFakes(true);
    $agent->throwing = ['version'];

    expect(onboardingVariables($sources, $agent, $craft)['preview'])->toBe('Cannot build the report.');
});

it('never sends a literal private key back to the page and says it must be an environment variable', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $literal = onboardingKey()->secretKeyBase64Url();
    $sources->raw['privateKey'] = $literal;
    $agent->privateKey = RuntimeAgentAdapter::UNUSABLE;

    $variables = onboardingVariables($sources, $agent, $craft);

    expect($variables['fields']['privateKey'])->toBe(['value' => '', 'overridden' => false, 'errors' => [], 'warning' => SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE])
        ->and($variables['keyCheck'])->toBe(['found' => false, 'message' => SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE, 'fingerprint' => null])
        ->and($variables['envVariable'])->toBe('WATCHKEEPER_PRIVATE_KEY')
        ->and(json_encode($variables, JSON_THROW_ON_ERROR))->not->toContain($literal)
    ;
});

it('says when no variable is named, or the named variable does not hold a key, without showing its value', function(?string $raw, bool|string|null $resolved, string $message) {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->raw['privateKey'] = $raw;
    $agent->privateKey = $resolved;

    $variables = onboardingVariables($sources, $agent, $craft);

    expect($variables['keyCheck']['message'])->toBe($message)
        ->and(json_encode($variables, JSON_THROW_ON_ERROR))->not->toContain('not-a-key-value')
    ;
})->with([
    'no variable' => [null, null, 'No private key variable is set. Enter the name of the environment variable that holds the key.'],
    'empty' => ['', '', 'No private key variable is set. Enter the name of the environment variable that holds the key.'],
    'not a key' => ['$WK_KEY', 'not-a-key-value', 'WK_KEY is set but does not hold a valid Watchkeeper private key. Generate a key and set WK_KEY to it.'],
]);

it('uses the configured variable name for the generated env line', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->raw['privateKey'] = '$SITE_SIGNING_KEY';

    expect(onboardingVariables($sources, $agent, $craft)['envVariable'])->toBe('SITE_SIGNING_KEY');
});

it('hides the value of a field set in config/watchkeeper.php and reports its problem', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->overridden = ['dashboardUrl', 'privateKey'];
    $sources->raw['dashboardUrl'] = 'http://dashboard.example.com';
    $agent->dashboardUrl = 'http://dashboard.example.com';

    $fields = onboardingVariables($sources, $agent, $craft)['fields'];

    expect($fields['dashboardUrl'])->toBe(['value' => '', 'overridden' => true, 'errors' => [], 'warning' => 'Dashboard base URL is not canonical: scheme must be https.'])
        ->and($fields['privateKey'])->toBe(['value' => '', 'overridden' => true, 'errors' => [], 'warning' => null])
    ;
});

it('passes on the messages of a refused save', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->errors = ['timeout' => ['The timeout must be a whole number of seconds from 1 to 60.']];

    expect(onboardingVariables($sources, $agent, $craft)['fields']['timeout']['errors'])->toBe(['The timeout must be a whole number of seconds from 1 to 60.']);
});
