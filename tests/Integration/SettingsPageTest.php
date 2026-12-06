<?php

declare(strict_types=1);

use craft\services\Updates;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\CachePushStateWriter;
use watchkeeperhq\watchkeeper\adapters\CacheSendCooldown;
use watchkeeperhq\watchkeeper\adapters\SettingsPage;
use watchkeeperhq\watchkeeper\assets\OnboardingAsset;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\services\Attempt;
use watchkeeperhq\watchkeeper\services\PageRequest;
use watchkeeperhq\watchkeeper\services\PushOutcome;
use watchkeeperhq\watchkeeper\services\SettingMessages;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\OfflineApi;
use watchkeeperhq\watchkeeper\tests\Support\OnboardingRequests;
use watchkeeperhq\watchkeeper\tests\Support\TestOnboardingController;
use yii\caching\ArrayCache;

const PAGE_VISIBLE_VALUE = 'visible-env-value-4711';

function pageKey(): KeyPair
{
    return KeyPair::fromSeed(str_repeat("\x0e", SODIUM_CRYPTO_SIGN_SEEDBYTES));
}

/**
 * The page HTML plus every script it registered, which is where Craft's autosuggest puts its suggestions.
 *
 * @param array<string, bool|float|int|string|null> $settings
 * @param array<string, string|null> $environment
 */
function renderedPage(array $settings = [], array $environment = [], bool $readOnly = false, ?Plugin $plugin = null, PageRequest $request = new PageRequest()): string
{
    $view = craftApp()->getView();
    $view->js = [];

    $html = withEnvironment(
        ['WATCHKEEPER_PRIVATE_KEY' => null, 'WK_SIGNER' => pageKey()->secretKeyBase64Url(), 'WATCHKEEPER_TEST_VISIBLE' => PAGE_VISIBLE_VALUE, ...$environment],
        fn (): string => withPluginSettings($settings, fn (): string => SettingsPage::html($plugin ?? loadedPlugin(), $readOnly, $request)),
    );

    return $html . json_encode($view->js, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

/**
 * @template T
 *
 * @param Closure(): T $callback
 * @return T
 */
function withPageConfigFile(string $contents, Closure $callback): mixed
{
    $path = craftApp()->getConfig()->getConfigFilePath('watchkeeper');
    file_put_contents($path, $contents);

    try {
        return $callback();
    } finally {
        unlink($path);
    }
}

beforeEach(function() {
    CraftComponents::save(['api', 'cache', 'updates', 'response']);
    craftApp()->set('api', new OfflineApi());
    craftApp()->set('cache', new ArrayCache());
    craftApp()->set('updates', new Updates());
    craftCache()->set(craftApp()->getUpdates()->cacheKey, ['cms' => ['status' => 'eligible', 'releases' => []], 'plugins' => []], 86400);
});

afterEach(function() {
    CraftComponents::restore();
});

it('starts the set-up wizard on a fresh install at the dashboard step, with Watchkeeper Cloud chosen (CAP-1)', function() {
    $page = renderedPage();

    expect($page)->toContain('Connect to your dashboard')
        ->and($page)->toContain('<li aria-current="step">')
        ->and($page)->toMatch('#<input type="radio" name="dashboardType" value="cloud" data-watchkeeper-dashboard-choice checked>#')
        ->and($page)->toMatch('#<input type="radio" name="dashboardType" value="self-hosted" data-watchkeeper-dashboard-choice>#')
        ->and($page)->toContain('<div data-watchkeeper-self-hosted hidden>')
        ->and($page)->toContain('Watchkeeper Cloud is the default in production only.')
        ->and($page)->toContain('data-watchkeeper-secured')
        ->and($page)->toContain('href="https://watchkeeperhq.com/privacy"')
        ->and($page)->not->toContain('data-watchkeeper-never-sent')
        ->and($page)->toContain('class="btn submit formsubmit" data-redirect="')
        ->and($page)->not->toContain('data-watchkeeper-status')
        ->and(array_keys(craftApp()->getView()->assetBundles))->toContain(OnboardingAsset::class)
    ;
});

it('names Watchkeeper Cloud as where reports go in production when no address is saved', function() {
    $page = inCraftEnvironment('production', fn (): string => renderedPage(request: new PageRequest(1)));

    expect($page)->toContain('Reports go to app.watchkeeperhq.com.')
        ->and($page)->not->toContain('Watchkeeper Cloud is the default in production only.')
    ;
});

it('opens Self-hosted with the address field for a saved address of its own', function() {
    $page = renderedPage(['dashboardUrl' => '$WATCHKEEPER_TEST_VISIBLE'], request: new PageRequest(1));

    expect($page)->toMatch('#value="self-hosted" data-watchkeeper-dashboard-choice checked>#')
        ->and($page)->toContain('<div data-watchkeeper-self-hosted>')
        ->and($page)->toContain('id="dashboardUrl-container" class="autosuggest-container"')
    ;
});

it('announces each action result in a live region its button points to', function() {
    $page = renderedPage(['dashboardUrl' => 'https://dashboard.example.com', 'privateKey' => '$WK_SIGNER'], request: new PageRequest(4)) . renderedPage(request: new PageRequest(2));

    foreach (['generate-key' => 'watchkeeper-generate-message', 'test-connection' => 'watchkeeper-test-message'] as $action => $id) {
        expect($page)->toContain('data-watchkeeper-action="watchkeeper/onboarding/' . $action . '" aria-describedby="' . $id . '"')
            ->and($page)->toContain('<div id="' . $id . '" role="status" class="wk-feedback" data-watchkeeper-message></div>')
        ;
    }

    expect((string) file_get_contents(__DIR__ . '/../../src/assets/dist/onboarding.js'))->not->toContain('.disabled =');
});

it('writes copy with no dashes, exclamation marks or emoji', function() {
    $templates = '';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../src/templates', FilesystemIterator::SKIP_DOTS)) as $file) {
        $templates .= $file instanceof SplFileInfo ? (string) file_get_contents($file->getPathname()) : '';
    }

    preg_match_all("/'([^'\\\\]|\\\\.)*'/", (string) file_get_contents(__DIR__ . '/../../src/assets/dist/onboarding.js'), $strings);
    $file = require __DIR__ . '/../../src/translations/en/watchkeeper.php';
    $translations = is_array($file) ? json_encode($file, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : '';
    $copy = preg_replace('/!==?|<!--|\\{#|-->/', '', $templates) . implode(' ', $strings[0]) . $translations;

    expect(preg_match('/[\x{2013}\x{2014}!\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', (string) $copy))->toBe(0)
        ->and($strings[0])->toContain("'The request failed. Reload the page and try again.'")
    ;
});

it('lists environment variable names but never their values (CAP-1, AD-4)', function() {
    $page = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com'], request: new PageRequest(2));

    expect($page)->toContain('<option value="$WATCHKEEPER_TEST_VISIBLE">$WATCHKEEPER_TEST_VISIBLE</option>')
        ->and($page)->toContain('<option value="$WK_SIGNER" selected>$WK_SIGNER</option>')
        ->and($page)->not->toContain(PAGE_VISIBLE_VALUE)
        ->and($page)->not->toContain(pageKey()->secretKeyBase64Url())
    ;
});

it('offers the private key variable as a menu of names, never a text box that could take a pasted key (AD-4)', function() {
    $page = renderedPage(request: new PageRequest(2));

    expect($page)->toContain('<select id="privateKey" name="privateKey"')
        ->and($page)->not->toMatch('#<input[^>]+name="privateKey"#')
        ->and($page)->toContain('<option value="$WATCHKEEPER_PRIVATE_KEY" selected>$WATCHKEEPER_PRIVATE_KEY</option>')
        ->and($page)->toContain('Continue once the variable holds a valid key')
        ->and($page)->toContain('aria-disabled="true"')
        ->and($page)->toContain('a new variable only takes effect after PHP restarts or the site is redeployed')
        ->and($page)->toContain('Suggested name: <span class="wk-chip">WATCHKEEPER_PRIVATE_KEY</span>')
        ->and((string) file_get_contents(__DIR__ . '/../../src/assets/dist/onboarding.js'))->toContain('[data-attribute="privateKey"] select:not([disabled])')
    ;
});

it('leaves request values the web server fills in out of the suggested names', function() {
    $page = renderedPage(environment: ['REQUEST_URI' => '/admin/x', 'QUERY_STRING' => 'a=b', 'PHP_AUTH_USER' => 'someone', 'not a name' => 'x'], request: new PageRequest(2));

    expect($page)->toContain('$WATCHKEEPER_TEST_VISIBLE')
        ->and($page)->not->toContain('$REQUEST_URI')
        ->and($page)->not->toContain('$QUERY_STRING')
        ->and($page)->not->toContain('$PHP_AUTH_USER')
        ->and($page)->not->toContain('$not a name')
    ;
});

it('names on the page exactly the fields Generate key returns', function() {
    preg_match_all('/data-watchkeeper-field="([^"]+)"/', renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com'], request: new PageRequest(view: PageRequest::REPLACE_KEY)), $fields);
    $response = OnboardingRequests::run(loadedPlugin(), 'generate-key');

    expect($fields[1])->toBe(array_keys($response instanceof yii\web\Response && is_array($response->data) ? $response->data : []));
});

it('explains a primary site with no name or base URL instead of showing empty values', function() {
    $site = craftApp()->getSites()->getPrimarySite();
    [$name, $baseUrl] = [$site->getName(), $site->getBaseUrl(false)];
    $site->setName('');
    $site->setBaseUrl(null);

    try {
        $page = renderedPage(['privateKey' => '$WK_SIGNER'], request: new PageRequest(3));
    } finally {
        $site->setName($name);
        $site->setBaseUrl($baseUrl);
    }

    expect($page)->toContain('The primary site has no name.')
        ->and($page)->toContain('The primary site has no base URL.')
        ->and($page)->not->toContain('id="cardBaseUrl"')
    ;
});

it('shows the Add site values and the pre-filled link on step 3 (CAP-1)', function() {
    $page = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com'], request: new PageRequest(3));

    expect($page)->toContain('value="' . pageKey()->publicKeyBase64Url() . '"')
        ->and($page)->toContain('value="' . pageKey()->keyId()->value . '"')
        ->and($page)->toContain('value="Watchkeeper test"')
        ->and($page)->toContain('value="https://watchkeeper.test/"')
        ->and($page)->toContain('This environment is not recognised.')
        ->and($page)->toContain('href="https://dashboard.example.com/sites/create?name=Watchkeeper%20test&amp;base_url=https%3A%2F%2Fwatchkeeper.test%2F&amp;public_key=' . pageKey()->publicKeyBase64Url() . '"')
        ->and($page)->toContain('primary site')
    ;
});

it('brings the header Save back to the plugin page and its tab, not the Settings index, and adds nothing when read-only', function() {
    $tabs = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com']);
    $wizard = renderedPage();
    $readOnly = renderedPage(readOnly: true);

    expect($tabs)->toMatch('#<input type="hidden" name="redirect" value="[0-9a-f]{64}settings/plugins/watchkeeper\?tab=status">#')
        ->and($wizard)->toMatch('#<input type="hidden" name="redirect" value="[0-9a-f]{64}settings/plugins/watchkeeper">#')
        ->and($readOnly)->not->toContain('name="redirect"')
    ;
});

it('shows the status, report preview and schedule tabs once set-up is complete (CAP-1, CAP-3)', function() {
    $response = new Response();
    craftApp()->set('response', $response);

    $page = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com']);

    expect($page)->toContain('<div id="tab-status" role="tabpanel"')
        ->and($page)->toContain('<div id="tab-preview" role="tabpanel" aria-labelledby="tab-settings-tab-preview" class="hidden"')
        ->and($page)->toContain('<div id="tab-schedule" role="tabpanel" aria-labelledby="tab-settings-tab-schedule" class="hidden"')
        ->and($page)->toContain('Waiting for the first report')
        ->and($page)->toContain(pageKey()->keyId()->value)
        ->and($page)->toContain('data-watchkeeper-action="watchkeeper/onboarding/send-report"')
        ->and($page)->toContain('Once a minute at most')
        ->and($page)->toContain('What stands out in this report')
        ->and($page)->toContain('<option value="3600" selected>Every hour (default)</option>')
        ->and($page)->toContain('class="lightswitch on"')
        ->and($page)->toContain('name="webTriggerSwitch" value="1"')
        ->and($page)->toContain('<input type="number" id="timeout" class="text" name="timeout" value="10"')
        ->and($page)->toContain('Using cron instead')
        ->and($response->getHeaders()->get('Cache-Control'))->toBe('no-store')
    ;
});

it('holds Send report now during its one-minute cooldown and says when it is available again', function() {
    $cooldown = new CacheSendCooldown();
    craftApp()->getCache()?->delete(CacheSendCooldown::KEY);
    $cooldown->start(time());

    try {
        $page = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com']);
    } finally {
        craftApp()->getCache()?->delete(CacheSendCooldown::KEY);
    }

    expect($page)->toMatch('#data-watchkeeper-action="watchkeeper/onboarding/send-report" aria-disabled="true"#')
        ->and($page)->toMatch('#You can send again at \d{2}:\d{2}:\d{2}\.#')
        ->and($page)->not->toContain('Once a minute at most')
        ->and($page)->toContain('cd /path/to/project &amp;&amp; php craft watchkeeper/push &gt; /dev/null')
    ;
});

it('lists the recent attempts on Status, and the reason and fix when reports are refused', function() {
    $writer = new CachePushStateWriter();
    $writer->recordAttempt(time());
    $writer->recordOutcome(new Attempt(time() - 3600, PushOutcome::Sent, 202), null);
    $writer->recordOutcome(new Attempt(time(), PushOutcome::Rejected, 401), null);

    $page = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com']);

    expect($page)->toContain('Not reporting')
        ->and($page)->toContain('To fix:')
        ->and($page)->toContain('Refused by the dashboard (401)')
        ->and($page)->toContain('data-watchkeeper-attempts')
        ->and($page)->toContain('Next try ')
    ;
});

it('shows exactly what is sent, escaped, beside what never leaves the site (CAP-3)', function() {
    $page = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com'], request: new PageRequest(view: PageRequest::SENT));

    expect($page)->toContain('<div id="tab-preview" role="tabpanel" aria-labelledby="tab-settings-tab-preview" class=""')
        ->and($page)->toContain('<pre id="watchkeeper-report-json"')
        ->and($page)->toContain('&quot;agentVersion&quot;')
        ->and($page)->not->toContain('"agentVersion"')
        ->and($page)->toContain('signed with key ' . pageKey()->keyId()->value)
        ->and($page)->toContain('data-watchkeeper-secured')
        ->and($page)->toContain('data-watchkeeper-never-sent')
        ->and($page)->toContain('Environment variable values')
        ->and($page)->toContain('href="https://watchkeeperhq.com/privacy"')
        ->and($page)->toContain('Back to the summary')
    ;
});

it('guides a key replacement without a gap, linking to the dashboard\'s sites', function() {
    $page = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com'], request: new PageRequest(view: PageRequest::REPLACE_KEY));

    expect($page)->toContain('Replace the site key')
        ->and(substr_count($page, 'data-watchkeeper-step="'))->toBe(4)
        ->and($page)->toContain('Generate new key')
        ->and($page)->toContain('href="https://dashboard.example.com/sites"')
        ->and($page)->not->toContain('/keys/create')
        ->and($page)->toContain('data-watchkeeper-action="watchkeeper/onboarding/test-connection"')
        ->and($page)->toContain('Revoke the old key')
    ;
});

it('re-renders a refused literal key as no choice with the reason, never the key (CAP-1, AD-4)', function() {
    $literal = pageKey()->secretKeyBase64Url();
    $settings = pluginSettings(loadedPlugin());

    $page = withPluginSettings([], function() use ($settings, $literal): string {
        $saved = craftApp()->getPlugins()->savePluginSettings(loadedPlugin(), ['privateKey' => $literal]);
        expect($saved)->toBeFalse();

        try {
            return renderedPage(['privateKey' => $literal], request: new PageRequest(2));
        } finally {
            $settings->clearErrors();
        }
    });

    expect($page)->not->toContain($literal)
        ->and($page)->toContain(htmlspecialchars(SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE, ENT_QUOTES))
        ->and($page)->toContain('<option value="$WATCHKEEPER_PRIVATE_KEY" selected>')
    ;
});

it('shows a field set in config/watchkeeper.php disabled and without its value, and reports a literal key there (AD-4)', function() {
    $literal = pageKey()->secretKeyBase64Url();

    [$dashboardStep, $keyStep] = withPageConfigFile(
        "<?php return ['dashboardUrl' => 'https://config-only.example.com/path', 'privateKey' => '{$literal}', 'timeout' => 5];",
        function(): array {
            $instance = Plugin::getInstance();
            $plugin = craftApp()->getPlugins()->createPlugin('watchkeeper', craftApp()->getPlugins()->getStoredPluginInfo('watchkeeper'));
            $plugin = $plugin instanceof Plugin ? $plugin : throw new RuntimeException('The plugin could not be created.');

            try {
                return [renderedPage(plugin: $plugin, request: new PageRequest(1)), renderedPage(plugin: $plugin, request: new PageRequest(2))];
            } finally {
                Plugin::setInstance($instance);
            }
        },
    );

    expect($dashboardStep . $keyStep)->not->toContain($literal)
        ->and($dashboardStep)->not->toContain('config-only.example.com/path')
        ->and($dashboardStep)->not->toContain('name="dashboardType"')
        ->and($dashboardStep)->toContain('The dashboard is set in config/watchkeeper.php or config/app.php, which override this page.')
        ->and($keyStep)->not->toContain('name="privateKey"')
        ->and($keyStep)->toContain(htmlspecialchars(SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE, ENT_QUOTES))
    ;
});

/**
 * Asks the plugin for its settings page as Craft's settings controller does, and returns the settings HTML it renders.
 *
 * @param array<string, bool|float|int|string|null> $settings
 * @return array{yii\web\Response, array<array-key, mixed>, string}
 */
function settingsResponse(bool $readOnly, array $settings = []): array
{
    $response = new Response();
    $controller = new ReflectionProperty(craftApp(), 'controller');
    $previous = $controller->getValue(craftApp());
    $controller->setValue(craftApp(), new TestOnboardingController('onboarding', loadedPlugin(), ['response' => $response]));

    try {
        $returned = withEnvironment(
            ['WATCHKEEPER_PRIVATE_KEY' => null, 'WK_SIGNER' => pageKey()->secretKeyBase64Url()],
            fn (): mixed => withPluginSettings($settings, fn (): mixed => $readOnly ? loadedPlugin()->getReadOnlySettingsResponse() : loadedPlugin()->getSettingsResponse()),
        );
    } finally {
        $controller->setValue(craftApp(), $previous);
    }

    $returned = $returned instanceof yii\web\Response ? $returned : throw new RuntimeException('No settings response.');
    $behavior = $returned->getBehavior(TemplateResponseBehavior::NAME);
    $variables = $behavior instanceof TemplateResponseBehavior ? $behavior->variables : [];
    $html = is_string($variables['settingsHtml'] ?? null) ? $variables['settingsHtml'] : '';

    expect($returned)->toBe($response)
        ->and($behavior instanceof TemplateResponseBehavior ? $behavior->template : null)->toBe('settings/plugins/_settings.twig')
    ;

    return [$returned, $variables, $html];
}

it('renders the editable wizard through Craft\'s own settings response, with no tabs before set-up (CAP-1)', function() {
    [, $variables, $html] = settingsResponse(false);

    expect($variables['readOnly'] ?? null)->toBeFalse()
        ->and($variables['tabs'] ?? null)->toBe([])
        ->and($html)->toContain('name="settings[dashboardType]"')
        ->and($html)->toContain('Connect to your dashboard')
        ->and($html)->not->toContain('Admin changes are off')
    ;
});

it('gives the connected page Craft\'s own tabs, which point at the namespaced panels', function() {
    [, $variables, $html] = settingsResponse(false, ['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com']);

    expect($variables['tabs'] ?? null)->toBe([
        'settings-tab-status' => ['label' => 'Status', 'url' => '#settings-tab-status'],
        'settings-tab-preview' => ['label' => 'Report preview', 'url' => '#settings-tab-preview'],
        'settings-tab-schedule' => ['label' => 'Schedule', 'url' => '#settings-tab-schedule'],
    ])
        ->and($variables['selectedTab'] ?? null)->toBe('settings-tab-status')
        ->and($html)->toContain('<div id="settings-tab-status" role="tabpanel" aria-labelledby="tab-settings-tab-status"')
        ->and($html)->toContain('name="settings[pushInterval]"')
        ->and($html)->toContain('name="settings[webTriggerSwitch]"')
    ;
});

it('renders the read-only page with guidance from config and the environment and no setting inputs (AD-4, AD-5)', function() {
    [, $variables, $html] = settingsResponse(true);

    expect($variables['readOnly'] ?? null)->toBeTrue()
        ->and($html)->toContain('Admin changes are off in this environment.')
        ->and($html)->toContain('To use your own dashboard')
        ->and($html)->toContain("'dashboardUrl' =&gt; '\$WATCHKEEPER_DASHBOARD_URL'")
        ->and($html)->toContain('data-watchkeeper-copy aria-controls="settings-watchkeeper-config-dashboard"')
        ->and($html)->not->toContain('name="settings[')
        ->and($html)->not->toContain('formsubmit')
    ;
});

it('shows the schedule read-only with its config file example when admin changes are off', function() {
    [, , $html] = settingsResponse(true, ['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com']);

    expect($html)->toMatch('#<select id="settings-pushInterval" disabled#')
        ->and($html)->toContain('class="lightswitch on noteditable"')
        ->and($html)->toMatch('#<input type="number" id="settings-timeout" class="text" value="10"[^>]* disabled#')
        ->and($html)->toContain("'pushInterval' =&gt; 3600")
        ->and($html)->toContain('data-watchkeeper-action="watchkeeper/onboarding/send-report"')
        ->and($html)->not->toContain('name="settings[')
    ;
});

it('needs a control panel request for the settings response', function() {
    SettingsPage::response(loadedPlugin(), true);
})->throws(RuntimeException::class, 'The settings page needs a control panel request.');

it('opens the step, tab or view the control panel request asks for', function() {
    $previous = craftApp()->getRequest();
    $request = new craft\web\Request(['cookieValidationKey' => 'test']);
    $request->setQueryParams(['tab' => 'schedule']);
    craftApp()->set('request', $request);

    try {
        [, $variables, $html] = settingsResponse(false, ['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com']);
    } finally {
        craftApp()->set('request', $previous);
    }

    expect($variables['selectedTab'] ?? null)->toBe('settings-tab-schedule')
        ->and($html)->toContain('<div id="settings-tab-schedule" role="tabpanel" aria-labelledby="tab-settings-tab-schedule" class=""')
    ;
});
