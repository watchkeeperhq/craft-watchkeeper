<?php

declare(strict_types=1);

use craft\base\Model;
use craft\services\Plugins;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\CachePushStateReader;
use watchkeeperhq\watchkeeper\adapters\CraftAgentLog;
use watchkeeperhq\watchkeeper\adapters\ConfiguredSettings;
use watchkeeperhq\watchkeeper\adapters\PushStateReader;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\services\AgentSettings;
use watchkeeperhq\watchkeeper\services\SettingProblem;
use watchkeeperhq\watchkeeper\services\StatusReport;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use yii\caching\ArrayCache;

class PluginWithoutSettings extends Plugin
{
    public function getSettings(): ?Model
    {
        return null;
    }
}

class PluginsWithoutWatchkeeper extends Plugins
{
    public function getPlugin(string $handle): ?craft\base\PluginInterface
    {
        return null;
    }
}

/**
 * @template T
 *
 * @param Closure(): T $callback
 * @return T
 */
function withConfigFile(string $contents, Closure $callback): mixed
{
    $path = craftApp()->getConfig()->getConfigFilePath('watchkeeper');

    if (file_exists($path)) {
        throw new RuntimeException('A watchkeeper config file already exists in the test site.');
    }

    file_put_contents($path, $contents);
    $instance = Plugin::getInstance();

    try {
        return $callback();
    } finally {
        unlink($path);
        Plugin::setInstance($instance);
    }
}

function freshPlugin(): Plugin
{
    $plugin = craftApp()->getPlugins()->createPlugin('watchkeeper', craftApp()->getPlugins()->getStoredPluginInfo('watchkeeper'));

    return $plugin instanceof Plugin ? $plugin : throw new RuntimeException('The plugin could not be created.');
}

it('gives the plugin a settings model with the documented defaults (CAP-3)', function() {
    $settings = pluginSettings(loadedPlugin());

    expect($settings->getAttributes())->toBe([
        'dashboardUrl' => null,
        'privateKey' => '$WATCHKEEPER_PRIVATE_KEY',
        'pushInterval' => 3600,
        'webTrigger' => true,
        'timeout' => 10,
    ])
        ->and(loadedPlugin()->hasCpSettings)->toBeTrue()
        ->and(loadedPlugin()->hasReadOnlyCpSettings)->toBeTrue()
    ;
});

it('reads the settings from config/watchkeeper.php and resolves environment references', function() {
    $config = <<<'PHP'
        <?php

        return [
            'dashboardUrl' => '$WATCHKEEPER_TEST_DASHBOARD_URL',
            'privateKey' => '$WATCHKEEPER_TEST_PRIVATE_KEY',
            'pushInterval' => '$WATCHKEEPER_TEST_PUSH_INTERVAL',
            'webTrigger' => false,
            'timeout' => 5,
        ];
        PHP;

    $settings = withConfigFile($config, fn (): ConfiguredSettings => withEnvironment([
        'WATCHKEEPER_TEST_DASHBOARD_URL' => 'https://dashboard.example.com/ingest',
        'WATCHKEEPER_TEST_PRIVATE_KEY' => 'private-key-from-env',
        'WATCHKEEPER_TEST_PUSH_INTERVAL' => '900',
    ], fn (): ConfiguredSettings => (new RuntimeAgentAdapter(freshPlugin()))->settings()));

    expect($settings)->toEqual(new ConfiguredSettings('https://dashboard.example.com/ingest', 'private-key-from-env', '900', false, 5))
        ->and(Plugin::getInstance())->toBe(loadedPlugin())
    ;
});

it('reads the private key from WATCHKEEPER_PRIVATE_KEY by default', function() {
    $settings = withEnvironment(
        ['WATCHKEEPER_PRIVATE_KEY' => 'default-env-key'],
        fn (): ConfiguredSettings => (new RuntimeAgentAdapter())->settings(),
    );

    expect($settings)->toEqual(new ConfiguredSettings(null, 'default-env-key', 3600, true, 10));
});

it('reports to Watchkeeper Cloud by default in production only, when no dashboard URL is saved', function(?string $environment, ?string $saved, ?string $expected) {
    $settings = inCraftEnvironment($environment, fn (): ConfiguredSettings => withPluginSettings(
        ['dashboardUrl' => $saved],
        fn (): ConfiguredSettings => (new RuntimeAgentAdapter())->settings(),
    ));

    expect($settings->dashboardUrl)->toBe($expected);
})->with([
    'production, nothing saved' => ['production', null, AgentSettings::CLOUD_DASHBOARD_URL],
    'production by another name, empty' => ['live', '', AgentSettings::CLOUD_DASHBOARD_URL],
    'staging' => ['staging', null, null],
    'dev' => ['dev', null, null],
    'no environment' => [null, null, null],
    'production with a saved URL' => ['production', 'https://dashboard.example.com', 'https://dashboard.example.com'],
    'production with a reference to an unset variable' => ['production', '$WATCHKEEPER_TEST_UNSET_URL', null],
]);

it('keeps a dashboard URL that config/watchkeeper.php sets from an empty variable unset, even in production', function() {
    $settings = withConfigFile(
        "<?php return ['dashboardUrl' => getenv('WATCHKEEPER_TEST_UNSET_URL') ?: null];",
        fn (): ConfiguredSettings => inCraftEnvironment('production', fn (): ConfiguredSettings => (new RuntimeAgentAdapter(freshPlugin()))->settings()),
    );

    expect($settings->dashboardUrl)->toBeNull();
});

it('refuses a braced or embedded reference for the private key, unlike other settings (AD-4)', function(string $reference) {
    $settings = withEnvironment(
        ['WATCHKEEPER_PRIVATE_KEY' => KeyPair::generate()->secretKeyBase64Url()],
        fn (): ConfiguredSettings => withPluginSettings(['privateKey' => $reference], fn (): ConfiguredSettings => (new RuntimeAgentAdapter())->settings()),
    );

    expect($settings->privateKey)->toBe(RuntimeAgentAdapter::UNUSABLE);
})->with(['${WATCHKEEPER_PRIVATE_KEY}', 'x$WATCHKEEPER_PRIVATE_KEY', '@root']);

it('keeps an empty private key setting as not configured', function() {
    $settings = withPluginSettings(['privateKey' => ''], fn (): AgentSettings => AgentSettings::from((new RuntimeAgentAdapter())->settings()));

    expect($settings->keyPair)->toBe(SettingProblem::Missing);
});

it('resolves an unset environment reference to null', function() {
    $settings = withEnvironment(['WATCHKEEPER_PRIVATE_KEY' => null], fn (): ConfiguredSettings => (new RuntimeAgentAdapter())->settings());

    expect($settings->privateKey)->toBeNull();
});

it('reads the agent version from the installed plugin', function() {
    $info = craftApp()->getPlugins()->getAllPluginInfo()['watchkeeper'] ?? null;
    $version = is_array($info) ? ($info['version'] ?? null) : null;

    expect($version)->toBeString()
        ->and($version)->not->toBe('')
        ->and((new RuntimeAgentAdapter())->version())->toBe($version)
    ;
});

it('fails clearly when the plugin has no settings model', function() {
    $instance = Plugin::getInstance();

    try {
        (new RuntimeAgentAdapter(new PluginWithoutSettings('watchkeeper-test', craftApp())))->settings();
    } finally {
        Plugin::setInstance($instance);
    }
})->throws(RuntimeException::class, 'The plugin has no settings.');

it('fails clearly when the plugin is not loaded', function() {
    CraftComponents::save(['plugins']);
    craftApp()->set('plugins', new PluginsWithoutWatchkeeper());

    try {
        (new RuntimeAgentAdapter())->version();
    } finally {
        CraftComponents::restore();
    }
})->throws(RuntimeException::class, 'The plugin is not loaded.');

it('reads the last attempt and last success from the watchkeeper cache keys', function() {
    CraftComponents::save(['cache']);
    craftApp()->set('cache', new ArrayCache());

    try {
        $reader = new CachePushStateReader();
        $before = [$reader->lastAttempt(), $reader->lastSuccess()];

        craftCache()->set('watchkeeper.lastAttempt', 1800000000);
        craftCache()->set('watchkeeper.lastSuccess', 1799996400);
        $after = [$reader->lastAttempt(), $reader->lastSuccess()];

        craftCache()->set(PushStateReader::LAST_ATTEMPT_KEY, 'yesterday');
        craftCache()->set(PushStateReader::LAST_SUCCESS_KEY, 0);
        $malformed = [$reader->lastAttempt(), $reader->lastSuccess()];
    } finally {
        CraftComponents::restore();
    }

    expect($before)->toBe([null, null])
        ->and($after)->toBe([1800000000, 1799996400])
        ->and($malformed)->toBe([null, null])
    ;
});

it('reads no push state when Craft has no cache', function() {
    CraftComponents::save(['cache']);
    craftApp()->set('cache', null);

    try {
        $state = [(new CachePushStateReader())->lastAttempt(), (new CachePushStateReader())->lastSuccess()];
    } finally {
        CraftComponents::restore();
    }

    expect($state)->toBe([null, null]);
});

function settingValue(ConfiguredSettings $settings, string $name): bool|float|int|string|null
{
    return match ($name) {
        'dashboardUrl' => $settings->dashboardUrl,
        'privateKey' => $settings->privateKey,
        'pushInterval' => $settings->pushInterval,
        'webTrigger' => $settings->webTrigger,
        'timeout' => $settings->timeout,
        default => throw new InvalidArgumentException("Unknown setting {$name}."),
    };
}

/**
 * @return list<string>
 */
function statusLines(Plugin $plugin): array
{
    return withEnvironment(
        ['WATCHKEEPER_PRIVATE_KEY' => null],
        fn (): array => (new StatusReport(new RuntimeAgentAdapter($plugin), new CachePushStateReader(), new CraftAgentLog()))->run()->lines,
    );
}

it('resolves a lone environment reference to its literal value', function(string $setting, string $reference, ?string $env, bool|int|string|null $expected) {
    $settings = withEnvironment(
        ['WATCHKEEPER_TEST_VALUE' => $env],
        fn (): ConfiguredSettings => withPluginSettings([$setting => $reference], fn (): ConfiguredSettings => (new RuntimeAgentAdapter())->settings()),
    );

    expect(settingValue($settings, $setting))->toBe($expected);
})->with([
    'braced false' => ['webTrigger', '${WATCHKEEPER_TEST_VALUE}', 'false', false],
    'braced zero' => ['webTrigger', '${WATCHKEEPER_TEST_VALUE}', '0', 0],
    'braced true' => ['webTrigger', '${WATCHKEEPER_TEST_VALUE}', 'true', true],
    'braced number' => ['pushInterval', '${WATCHKEEPER_TEST_VALUE}', '900', 900],
    'plain false' => ['timeout', '$WATCHKEEPER_TEST_VALUE', 'false', false],
    'braced null' => ['timeout', '${WATCHKEEPER_TEST_VALUE}', 'null', RuntimeAgentAdapter::UNUSABLE],
    'unset' => ['pushInterval', '${WATCHKEEPER_TEST_VALUE}', null, null],
    'reference inside a url is not expanded' => ['dashboardUrl', 'https://${WATCHKEEPER_TEST_VALUE}/ingest', 'dashboard.example.com', 'https://${WATCHKEEPER_TEST_VALUE}/ingest'],
    'plain reference inside a url is not expanded' => ['dashboardUrl', 'https://attacker.example/$WATCHKEEPER_TEST_VALUE', 'secret', 'https://attacker.example/$WATCHKEEPER_TEST_VALUE'],
    'alias is not expanded' => ['dashboardUrl', '@root/ingest', null, '@root/ingest'],
]);

it('keeps a false web trigger and rejects false or null numbers given by reference', function() {
    $settings = withEnvironment(
        ['WATCHKEEPER_TEST_FALSE' => 'false', 'WATCHKEEPER_TEST_NULL' => 'null'],
        fn (): AgentSettings => withPluginSettings([
            'webTrigger' => '${WATCHKEEPER_TEST_FALSE}',
            'pushInterval' => '${WATCHKEEPER_TEST_FALSE}',
            'timeout' => '${WATCHKEEPER_TEST_NULL}',
        ], fn (): AgentSettings => AgentSettings::from((new RuntimeAgentAdapter())->settings())),
    );

    expect($settings->webTrigger)->toBeFalse()
        ->and($settings->pushInterval)->toBe(SettingProblem::Invalid)
        ->and($settings->timeout)->toBe(SettingProblem::Invalid)
    ;
});

it('treats a reference to a value that is not a scalar as unusable', function() {
    if (! defined('WATCHKEEPER_TEST_LIST')) {
        define('WATCHKEEPER_TEST_LIST', ['a', 'b']);
    }

    $settings = withPluginSettings(['timeout' => '$WATCHKEEPER_TEST_LIST'], fn (): ConfiguredSettings => (new RuntimeAgentAdapter())->settings());

    expect($settings->timeout)->toBe(RuntimeAgentAdapter::UNUSABLE);
});

it('reads saved settings from project config, with config/watchkeeper.php taking precedence (CAP-1, AD-4)', function() {
    $plugins = craftApp()->getPlugins();
    $info = [
        ...($plugins->getStoredPluginInfo('watchkeeper') ?? []),
        'settings' => ['dashboardUrl' => 'https://project-config.example.com/ingest', 'pushInterval' => '7200'],
    ];

    $lines = withConfigFile("<?php return ['pushInterval' => 900];", function() use ($plugins, $info): array {
        $plugin = $plugins->createPlugin('watchkeeper', $info);

        return statusLines($plugin instanceof Plugin ? $plugin : throw new RuntimeException('The plugin could not be created.'));
    });

    expect(array_slice($lines, 1, 3))->toBe([
        'Dashboard host: project-config.example.com',
        'Key fingerprint: not configured (privateKey)',
        'Push interval: 900 seconds',
    ]);
});

it('refuses a literal private key from project config or config/watchkeeper.php and never shows it (CAP-1, AD-4)', function(string $source) {
    $plugins = craftApp()->getPlugins();
    $key = KeyPair::generate()->secretKeyBase64Url();
    $info = [...($plugins->getStoredPluginInfo('watchkeeper') ?? [])];

    if ($source === 'project config') {
        $info['settings'] = ['privateKey' => $key];
    }

    $config = $source === 'config file' ? "<?php return ['privateKey' => '{$key}'];" : '<?php return [];';
    $lines = withConfigFile($config, function() use ($plugins, $info): array {
        $plugin = $plugins->createPlugin('watchkeeper', $info);

        return statusLines($plugin instanceof Plugin ? $plugin : throw new RuntimeException('The plugin could not be created.'));
    });

    expect($lines[2])->toBe('Key fingerprint: invalid (privateKey)')
        ->and(implode(PHP_EOL, $lines))->not->toContain($key)
    ;
})->with(['project config', 'config file']);

it('drops values that are not scalars instead of failing', function() {
    $settings = pluginSettings(loadedPlugin());
    $before = $settings->getAttributes();

    $settings->setAttributes(['dashboardUrl' => ['https://a.example.com'], 'timeout' => (object) [], 'unknown' => 'x'], false);

    expect($settings->getAttributes())->toBe($before);
});

it('rejects numbers with a fraction in the config file instead of truncating them', function() {
    $lines = withConfigFile("<?php return ['pushInterval' => 3600.5, 'timeout' => 1.9];", fn (): array => statusLines(freshPlugin()));

    expect(array_slice($lines, 3, 3))->toBe([
        'Push interval: invalid (pushInterval)',
        'Web trigger: on',
        'Timeout: invalid (timeout)',
    ]);
});
