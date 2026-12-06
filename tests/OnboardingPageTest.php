<?php

declare(strict_types=1);

use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\services\AgentSettings;
use watchkeeperhq\watchkeeper\services\OnboardingPage;
use watchkeeperhq\watchkeeper\services\PageRequest;
use watchkeeperhq\watchkeeper\services\Preview;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\services\ReportSummary;
use watchkeeperhq\watchkeeper\services\SettingMessages;
use watchkeeperhq\watchkeeper\services\StatusOverview;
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
 * @return array<string, mixed>
 */
function onboardingVariables(FakeOnboardingSources $sources, FakeAgentAdapter $agent, FakeCraftAdapter $craft, PageRequest $request = new PageRequest(), FakePushState $state = new FakePushState()): array
{
    $encoder = new ReportEncoder(FakeSite::fromFixture('healthy')->builder());

    return (new OnboardingPage(
        $sources,
        $agent,
        $craft,
        new StatusOverview($agent, $state, new RecordingLog()),
        new Preview($agent, $encoder),
    ))->variables($request);
}

it('starts the wizard at the dashboard step on a fresh install, with no preview or dashboard card (CAP-1)', function() {
    $variables = rendered(onboardingVariables(...onboardingFakes()));

    expect($variables['mode'])->toBe(OnboardingPage::WIZARD)
        ->and($variables['step'])->toBe(1)
        ->and($variables['complete'])->toBeFalse()
        ->and($variables['preview'])->toBeNull()
        ->and($variables['card'])->toBeNull()
        ->and($variables['links'])->toBeNull()
        ->and($variables['dashboard'])->toBe(['choice' => 'cloud', 'host' => null, 'cloudUrl' => AgentSettings::CLOUD_DASHBOARD_URL, 'isCloudDefault' => false])
        ->and($variables['envVariable'])->toBe('WATCHKEEPER_PRIVATE_KEY')
        ->and($variables['keyOptions'])->toBe(['$WATCHKEEPER_PRIVATE_KEY'])
        ->and($variables['environmentNames'])->toBe(['$WATCHKEEPER_PRIVATE_KEY'])
        ->and($variables['keyCheck'])->toBe([
            'found' => false,
            'message' => "WATCHKEEPER_PRIVATE_KEY is not set in this environment yet. Add the key to .env or the host's environment settings as WATCHKEEPER_PRIVATE_KEY, then check again.",
            'fingerprint' => null,
        ])
        ->and($variables['fields'])->toBe([
            'dashboardUrl' => ['value' => '', 'overridden' => false, 'errors' => [], 'warning' => null],
            'privateKey' => ['value' => '$WATCHKEEPER_PRIVATE_KEY', 'overridden' => false, 'errors' => [], 'warning' => null],
            'pushInterval' => ['value' => '3600', 'overridden' => false, 'errors' => [], 'warning' => null],
            'webTrigger' => ['value' => 'true', 'overridden' => false, 'errors' => [], 'warning' => null],
            'timeout' => ['value' => '10', 'overridden' => false, 'errors' => [], 'warning' => null],
        ])
        ->and($variables['webTriggerOn'])->toBeTrue()
        ->and($variables['cooldownUntil'])->toBeNull()
    ;
});

it('starts at the key step once the dashboard is set', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $agent->dashboardUrl = 'https://dashboard.example.com';

    expect(onboardingVariables($sources, $agent, $craft)['step'])->toBe(2);
});

it('shows the tabs, the summarised preview and the Add site link once set-up is complete (CAP-1, CAP-3)', function() {
    [$sources, $agent, $craft] = onboardingFakes(true);
    $sources->raw['webTrigger'] = false;
    $agent->webTrigger = false;

    $variables = onboardingVariables($sources, $agent, $craft);
    $preview = is_array($variables['preview']) ? $variables['preview'] : [];
    $expected = (new Preview($agent, new ReportEncoder(FakeSite::fromFixture('healthy')->builder())))->run()->lines[0];

    expect($variables['mode'])->toBe(OnboardingPage::TABS)
        ->and($variables['tab'])->toBe(PageRequest::STATUS)
        ->and($variables['complete'])->toBeTrue()
        ->and($preview['json'] ?? null)->toContain(PHP_EOL . '    "agentVersion": "1.0.0"')
        ->and(json_decode(is_string($preview['json'] ?? null) ? $preview['json'] : '', true))->toBe(json_decode($expected, true))
        ->and($preview['bytes'] ?? null)->toBe(strlen($expected))
        ->and($preview['summary'] ?? null)->toBeInstanceOf(ReportSummary::class)
        ->and(array_key_exists('failure', $preview) ? $preview['failure'] : 'missing')->toBeNull()
        ->and(rendered($variables)['keyCheck'])->toBe(['found' => true, 'message' => 'WATCHKEEPER_PRIVATE_KEY holds a valid private key.', 'fingerprint' => onboardingKey()->keyId()->value])
        ->and($variables['webTriggerOn'])->toBeFalse()
        ->and($variables['card'])->toBe([
            'siteName' => 'Example site',
            'baseUrl' => 'https://www.example.com/',
            'environment' => 'Production',
            'publicKey' => onboardingKey()->publicKeyBase64Url(),
            'fingerprint' => onboardingKey()->keyId()->value,
        ])
        ->and($variables['links'])->toBe([
            'home' => 'https://dashboard.example.com/',
            'sites' => 'https://dashboard.example.com/sites',
            'addSite' => 'https://dashboard.example.com/sites/create?name=Example%20site&base_url=https%3A%2F%2Fwww.example.com%2F&environment=production&public_key=' . onboardingKey()->publicKeyBase64Url(),
        ])
    ;
});

it('keeps the wizard when a step is asked for, and opens the replace key page or the sent view', function() {
    $fakes = onboardingFakes(true);

    $step = onboardingVariables(...[...$fakes, new PageRequest(3)]);
    $replace = onboardingVariables(...[...$fakes, new PageRequest(view: PageRequest::REPLACE_KEY)]);
    $sent = onboardingVariables(...[...$fakes, new PageRequest(tab: PageRequest::SCHEDULE, view: PageRequest::SENT)]);

    expect([$step['mode'], $step['step'], $step['preview']])->toBe([OnboardingPage::WIZARD, 3, null])
        ->and([$replace['mode'], $replace['step']])->toBe([OnboardingPage::REPLACE_KEY, 1])
        ->and([$sent['mode'], $sent['tab'], $sent['view']])->toBe([OnboardingPage::TABS, PageRequest::PREVIEW, PageRequest::SENT])
    ;
});

it('keeps the tabs for a site that has reported before, so a lost key shows as a problem on Status', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $agent->dashboardUrl = 'https://dashboard.example.com';

    $variables = onboardingVariables($sources, $agent, $craft, state: new FakePushState(1800000000, 1800000000));

    expect($variables['mode'])->toBe(OnboardingPage::TABS)
        ->and(is_array($variables['status']) ? $variables['status']['state'] : null)->toBe(StatusOverview::INCOMPLETE)
    ;
});

it('names the environment as the dashboard\'s Add site form does, and leaves it out of the link when unknown', function(?string $environment, ?string $label, string $query) {
    [$sources, $agent, $craft] = onboardingFakes(true);
    $craft->environment = $environment;
    $sources->siteName = null;
    $sources->siteBaseUrl = null;

    $variables = onboardingVariables($sources, $agent, $craft);
    $card = is_array($variables['card']) ? $variables['card'] : [];
    $links = is_array($variables['links']) ? $variables['links'] : [];

    expect([$card['environment'] ?? null, $card['siteName'] ?? 'x', $card['baseUrl'] ?? 'x'])->toBe([$label, '', ''])
        ->and($links['addSite'] ?? null)->toBe("https://dashboard.example.com/sites/create?{$query}public_key=" . onboardingKey()->publicKeyBase64Url())
    ;
})->with([
    'staging' => ['stage', 'Staging', 'environment=staging&'],
    'development' => ['local', 'Development', 'environment=development&'],
    'unrecognised' => ['qa', null, ''],
    'unset' => [null, null, ''],
]);

it('shows the report failure instead of a preview when the report cannot be built', function() {
    [$sources, $agent, $craft] = onboardingFakes(true);
    $agent->throwing = ['version'];

    expect(onboardingVariables($sources, $agent, $craft)['preview'])->toBe(['json' => '', 'bytes' => 0, 'summary' => null, 'failure' => 'Cannot build the report.']);
});

it('never sends a literal private key back to the page or offers it as a choice, and says it must be an environment variable', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $literal = onboardingKey()->secretKeyBase64Url();
    $sources->raw['privateKey'] = $literal;
    $agent->privateKey = RuntimeAgentAdapter::UNUSABLE;

    $variables = rendered(onboardingVariables($sources, $agent, $craft));
    $fields = is_array($variables['fields']) ? $variables['fields'] : [];

    expect($fields['privateKey'])->toBe(['value' => '', 'overridden' => false, 'errors' => [], 'warning' => SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE])
        ->and($variables['keyCheck'])->toBe(['found' => false, 'message' => SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE, 'fingerprint' => null])
        ->and($variables['keyOptions'])->toBe(['$WATCHKEEPER_PRIVATE_KEY'])
        ->and(json_encode($variables, JSON_THROW_ON_ERROR))->not->toContain($literal)
    ;
});

it('offers only variable names for the private key: the suggested one, the saved one and this environment\'s', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->raw['privateKey'] = '$SITE_SIGNING_KEY';
    $sources->environmentNames = ['APP_KEY', 'WATCHKEEPER_PRIVATE_KEY', keyShapedLikeAVariableName()];

    $variables = onboardingVariables($sources, $agent, $craft);

    expect($variables['keyOptions'])->toBe(['$WATCHKEEPER_PRIVATE_KEY', '$SITE_SIGNING_KEY', '$APP_KEY'])
        ->and($variables['envVariable'])->toBe('SITE_SIGNING_KEY')
    ;
});

it('says when no variable is chosen, or the chosen variable does not hold a key, without showing its value', function(?string $raw, bool|string|null $resolved, string $message) {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->raw['privateKey'] = $raw;
    $agent->privateKey = $resolved;

    $variables = rendered(onboardingVariables($sources, $agent, $craft));

    expect(is_array($variables['keyCheck']) ? $variables['keyCheck']['message'] : null)->toBe($message)
        ->and(json_encode($variables, JSON_THROW_ON_ERROR))->not->toContain('not-a-key-value')
    ;
})->with([
    'no variable' => [null, null, 'No private key variable is chosen. Choose the environment variable that holds the key.'],
    'empty' => ['', '', 'No private key variable is chosen. Choose the environment variable that holds the key.'],
    'not a key' => ['$WK_KEY', 'not-a-key-value', 'WK_KEY is set but does not hold a valid Watchkeeper private key. Generate a key and set WK_KEY to it.'],
]);

it('chooses Watchkeeper Cloud for an empty or Cloud address and Self-hosted otherwise, and names the Cloud default', function(?string $raw, ?string $resolved, bool $refused, string $choice, bool $isDefault) {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->raw['dashboardUrl'] = $raw;
    $agent->dashboardUrl = $resolved;
    $sources->errors = $refused ? ['dashboardUrl' => ['Enter it.']] : [];

    $dashboard = onboardingVariables($sources, $agent, $craft)['dashboard'];

    expect(is_array($dashboard) ? [$dashboard['choice'], $dashboard['isCloudDefault']] : null)->toBe([$choice, $isDefault]);
})->with([
    'empty in production' => [null, AgentSettings::CLOUD_DASHBOARD_URL, false, 'cloud', true],
    'empty elsewhere' => ['', null, false, 'cloud', false],
    'Cloud saved' => [AgentSettings::CLOUD_DASHBOARD_URL, AgentSettings::CLOUD_DASHBOARD_URL, false, 'cloud', false],
    'own address' => ['$WATCHKEEPER_DASHBOARD_URL', 'https://dashboard.example.com', false, 'self-hosted', false],
    'Self-hosted refused without an address' => ['', null, true, 'self-hosted', false],
]);

it('lists the interval choices with the saved value kept when it is not one of them', function(int|string $saved, array $extra) {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->raw['pushInterval'] = $saved;

    $intervals = rendered(onboardingVariables($sources, $agent, $craft))['intervals'];

    expect($intervals)->toBe([
        ['value' => '900', 'label' => 'Every 15 minutes'],
        ['value' => '1800', 'label' => 'Every 30 minutes'],
        ['value' => '3600', 'label' => 'Every hour'],
        ['value' => '21600', 'label' => 'Every 6 hours'],
        ['value' => '43200', 'label' => 'Every 12 hours'],
        ['value' => '86400', 'label' => 'Every 24 hours'],
        ...$extra,
    ]);
})->with([
    'a listed value' => [3600, []],
    'empty' => ['', []],
    'another number' => [7200, [['value' => '7200', 'label' => 'Every 7200 seconds']]],
    'a reference' => ['$WK_INTERVAL', [['value' => '$WK_INTERVAL', 'label' => '$WK_INTERVAL (from the environment or another value)']]],
]);

it('says until when Send report now is resting', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->sendCooldownStartedAt = 1800000000;

    expect(onboardingVariables($sources, $agent, $craft)['cooldownUntil'])->toBe(1800000060);
});

it('hides the value of a field set in config/watchkeeper.php and reports its problem', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->overridden = ['dashboardUrl', 'privateKey'];
    $sources->raw['dashboardUrl'] = 'http://dashboard.example.com';
    $agent->dashboardUrl = 'http://dashboard.example.com';

    $variables = rendered(onboardingVariables($sources, $agent, $craft));
    $fields = is_array($variables['fields']) ? $variables['fields'] : [];

    expect($fields['dashboardUrl'])->toBe(['value' => '', 'overridden' => true, 'errors' => [], 'warning' => 'Dashboard base URL is not canonical: scheme must be https.'])
        ->and($fields['privateKey'])->toBe(['value' => '', 'overridden' => true, 'errors' => [], 'warning' => null])
    ;
});

it('passes on the messages of a refused save', function() {
    [$sources, $agent, $craft] = onboardingFakes();
    $sources->errors = ['timeout' => ['The timeout must be a whole number of seconds from 1 to 60.']];

    $variables = rendered(onboardingVariables($sources, $agent, $craft));
    $fields = is_array($variables['fields']) && is_array($variables['fields']['timeout']) ? $variables['fields']['timeout'] : [];

    expect($fields['errors'] ?? null)->toBe(['The timeout must be a whole number of seconds from 1 to 60.']);
});
