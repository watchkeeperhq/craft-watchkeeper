<?php

declare(strict_types=1);

use craft\services\Updates;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\SettingsPage;
use watchkeeperhq\watchkeeper\assets\OnboardingAsset;
use watchkeeperhq\watchkeeper\Plugin;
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
function renderedPage(array $settings = [], array $environment = [], bool $readOnly = false, ?Plugin $plugin = null): string
{
    $view = craftApp()->getView();
    $view->js = [];

    $html = withEnvironment(
        ['WATCHKEEPER_PRIVATE_KEY' => null, 'WK_SIGNER' => pageKey()->secretKeyBase64Url(), 'WATCHKEEPER_TEST_VISIBLE' => PAGE_VISIBLE_VALUE, ...$environment],
        fn (): string => withPluginSettings($settings, fn (): string => SettingsPage::html($plugin ?? loadedPlugin(), $readOnly)),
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

it('starts the onboarding wizard on a fresh install, with the hosted dashboard shown as coming soon (CAP-1)', function() {
    $page = renderedPage();

    expect($page)->toContain('Set up Watchkeeper')
        ->and($page)->toContain('Step 1 of 5: Choose your dashboard')
        ->and($page)->toContain('Step 5 of 5: Test the connection')
        ->and($page)->toMatch('#<input type="radio" id="[^"]+" class="radio" value="hosted" disabled>#')
        ->and($page)->toContain('Watchkeeper hosted (watchkeeperhq.com), coming soon')
        ->and($page)->toContain('data-watchkeeper-action="watchkeeper/onboarding/generate-key"')
        ->and($page)->toContain('data-watchkeeper-action="watchkeeper/onboarding/test-connection"')
        ->and($page)->toContain('WATCHKEEPER_PRIVATE_KEY is not set, or is empty, in this environment.')
        ->and($page)->not->toContain('data-watchkeeper-status')
        ->and($page)->not->toContain('data-watchkeeper-card')
        ->and(array_keys(craftApp()->getView()->assetBundles))->toContain(OnboardingAsset::class)
    ;
});

it('announces each action result in a live region its button points to', function() {
    $page = renderedPage();

    foreach (['generate-key' => 'watchkeeper-generate-message', 'test-connection' => 'watchkeeper-test-message'] as $action => $id) {
        expect($page)->toContain('data-watchkeeper-action="watchkeeper/onboarding/' . $action . '" aria-describedby="' . $id . '"')
            ->and($page)->toContain('<div id="' . $id . '" role="status" data-watchkeeper-message></div>')
        ;
    }

    expect((string) file_get_contents(__DIR__ . '/../../src/assets/dist/onboarding.js'))->not->toContain('.disabled =');
});

it('writes copy with no dashes, exclamation marks or emoji', function() {
    $template = (string) file_get_contents(__DIR__ . '/../../src/templates/_settings.twig');
    preg_match_all("/'([^'\\\\]|\\\\.)*'/", (string) file_get_contents(__DIR__ . '/../../src/assets/dist/onboarding.js'), $strings);
    $copy = preg_replace('/!==?|<!--|\\{#/', '', $template) . implode(' ', $strings[0]);

    expect(preg_match('/[\x{2013}\x{2014}!\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', (string) $copy))->toBe(0)
        ->and($strings[0])->toContain("'The request failed. Reload the page and try again.'")
    ;
});

it('lists environment variable names but never their values (CAP-1, AD-4)', function() {
    $page = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com']);

    expect($page)->toContain('$WATCHKEEPER_TEST_VISIBLE')
        ->and($page)->toContain('$WK_SIGNER')
        ->and($page)->not->toContain(PAGE_VISIBLE_VALUE)
        ->and($page)->not->toContain(pageKey()->secretKeyBase64Url())
    ;
});

it('leaves request values the web server fills in out of the suggested names', function() {
    $page = renderedPage(environment: ['REQUEST_URI' => '/admin/x', 'QUERY_STRING' => 'a=b', 'PHP_AUTH_USER' => 'someone', 'not a name' => 'x']);

    expect($page)->toContain('$WATCHKEEPER_TEST_VISIBLE')
        ->and($page)->not->toContain('$REQUEST_URI')
        ->and($page)->not->toContain('$QUERY_STRING')
        ->and($page)->not->toContain('$PHP_AUTH_USER')
        ->and($page)->not->toContain('$not a name')
    ;
});

it('names on the page exactly the fields Generate key returns', function() {
    preg_match_all('/data-watchkeeper-field="([^"]+)"/', renderedPage(), $fields);
    $response = OnboardingRequests::run(loadedPlugin(), 'generate-key');

    expect($fields[1])->toBe(array_keys($response instanceof yii\web\Response && is_array($response->data) ? $response->data : []));
});

it('explains a primary site with no name or base URL instead of showing empty values', function() {
    $site = craftApp()->getSites()->getPrimarySite();
    [$name, $baseUrl] = [$site->getName(), $site->getBaseUrl(false)];
    $site->setName('');
    $site->setBaseUrl(null);

    try {
        $page = renderedPage(['privateKey' => '$WK_SIGNER']);
    } finally {
        $site->setName($name);
        $site->setBaseUrl($baseUrl);
    }

    expect($page)->toContain('The primary site has no name.')
        ->and($page)->toContain('The primary site has no base URL.')
        ->and($page)->not->toContain('id="cardBaseUrl"')
    ;
});

it('shows status, the escaped preview and the Add site values once setup is complete (CAP-1, CAP-3)', function() {
    $response = new Response();
    craftApp()->set('response', $response);

    $page = renderedPage(['privateKey' => '$WK_SIGNER', 'dashboardUrl' => 'https://dashboard.example.com']);

    expect($page)->toContain('data-watchkeeper-status')
        ->and($page)->toContain('<li>Transport: push</li>')
        ->and($page)->toContain('<li>Key fingerprint: ' . pageKey()->keyId()->value . '</li>')
        ->and($page)->toContain('data-watchkeeper-preview')
        ->and($page)->toContain('&quot;agentVersion&quot;')
        ->and($page)->not->toContain('"agentVersion"')
        ->and($page)->toContain('WK_SIGNER holds a valid private key.')
        ->and($page)->toContain('value="' . pageKey()->publicKeyBase64Url() . '"')
        ->and($page)->toContain('value="' . pageKey()->keyId()->value . '"')
        ->and($page)->toContain('value="Watchkeeper test"')
        ->and($page)->toContain('value="https://watchkeeper.test/"')
        ->and($page)->toContain('This environment is not recognised.')
        ->and($response->getHeaders()->get('Cache-Control'))->toBe('no-store')
    ;
});

it('re-renders a refused literal key as an empty field with the reason, never the key (CAP-1, AD-4)', function() {
    $literal = pageKey()->secretKeyBase64Url();
    $settings = pluginSettings(loadedPlugin());

    $page = withPluginSettings([], function() use ($settings, $literal): string {
        $saved = craftApp()->getPlugins()->savePluginSettings(loadedPlugin(), ['privateKey' => $literal]);
        expect($saved)->toBeFalse();

        try {
            return renderedPage(['privateKey' => $literal]);
        } finally {
            $settings->clearErrors();
        }
    });

    expect($page)->not->toContain($literal)
        ->and($page)->toContain(htmlspecialchars(SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE, ENT_QUOTES))
        ->and($page)->toContain('id="privateKey-preview" class="text fullwidth text fullwidth" value=""')
    ;
});

it('shows a field set in config/watchkeeper.php disabled and without its value, and reports a literal key there (AD-4)', function() {
    $literal = pageKey()->secretKeyBase64Url();

    $page = withPageConfigFile(
        "<?php return ['dashboardUrl' => 'https://config-only.example.com', 'privateKey' => '{$literal}'];",
        function(): string {
            $instance = Plugin::getInstance();
            $plugin = craftApp()->getPlugins()->createPlugin('watchkeeper', craftApp()->getPlugins()->getStoredPluginInfo('watchkeeper'));

            try {
                return renderedPage(plugin: $plugin instanceof Plugin ? $plugin : throw new RuntimeException('The plugin could not be created.'));
            } finally {
                Plugin::setInstance($instance);
            }
        },
    );

    expect($page)->not->toContain($literal)
        ->and($page)->not->toContain('config-only.example.com')
        ->and($page)->toMatch('#<input type="text" id="dashboardUrl" class="text fullwidth" value="" disabled#')
        ->and($page)->toMatch('#<input type="text" id="privateKey" class="text fullwidth" value="" disabled#')
        ->and($page)->toContain('This is set in config/watchkeeper.php or config/app.php, which override this field. Change it there.')
        ->and($page)->toContain(htmlspecialchars(SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE, ENT_QUOTES))
    ;
});

/**
 * Asks the plugin for its settings page as Craft's settings controller does, and returns the settings HTML it renders.
 *
 * @return array{yii\web\Response, array<array-key, mixed>, string}
 */
function settingsResponse(bool $readOnly): array
{
    $response = new Response();
    $controller = new ReflectionProperty(craftApp(), 'controller');
    $previous = $controller->getValue(craftApp());
    $controller->setValue(craftApp(), new TestOnboardingController('onboarding', loadedPlugin(), ['response' => $response]));

    try {
        $returned = withEnvironment(
            ['WATCHKEEPER_PRIVATE_KEY' => null],
            fn (): mixed => $readOnly ? loadedPlugin()->getReadOnlySettingsResponse() : loadedPlugin()->getSettingsResponse(),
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

it('renders the editable settings page through Craft\'s own settings response (CAP-1)', function() {
    [, $variables, $html] = settingsResponse(false);

    expect($variables['readOnly'] ?? null)->toBeFalse()
        ->and($html)->toContain('id="settings-dashboardUrl-container" class="autosuggest-container"')
        ->and($html)->toContain('Step 1 of 5: Choose your dashboard')
        ->and($html)->not->toContain('Admin changes are turned off')
    ;
});

it('renders the read-only page with disabled fields, env and config guidance and working buttons (AD-4, AD-5)', function() {
    [, $variables, $html] = settingsResponse(true);

    expect($variables['readOnly'] ?? null)->toBeTrue()
        ->and($html)->toContain('Admin changes are turned off in this environment')
        ->and($html)->toMatch('#<input type="text" id="settings-pushInterval" class="text fullwidth" value="3600" disabled#')
        ->and($html)->toContain('<button type="button" class="btn" data-watchkeeper-action="watchkeeper/onboarding/generate-key" aria-describedby="settings-watchkeeper-generate-message">')
        ->and($html)->toContain('<button type="button" class="btn" data-watchkeeper-action="watchkeeper/onboarding/test-connection" aria-describedby="settings-watchkeeper-test-message">')
        ->and($html)->not->toContain('name="settings[')
    ;
});

it('needs a control panel request for the read-only page', function() {
    SettingsPage::readOnlyResponse(loadedPlugin());
})->throws(RuntimeException::class, 'The settings page needs a control panel request.');
