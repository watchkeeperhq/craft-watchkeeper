<?php

declare(strict_types=1);

use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\services\AgentSettings;
use watchkeeperhq\watchkeeper\services\SettingMessages;

const SAVED_SETTINGS_PATH = 'plugins.watchkeeper.settings';

/**
 * Saves through Craft's own plugin-settings save, as its control panel controller does, then puts everything back.
 *
 * @param array<string, string> $posted
 * @return array{saved: bool, projectConfig: mixed, errors: array<string, list<string>>}
 */
function saveSettings(array $posted, ?string $configFile = null): array
{
    $projectConfig = craftApp()->getProjectConfig();
    $before = $projectConfig->get(SAVED_SETTINGS_PATH);
    $save = fn (): array => withPluginSettings([], function() use ($posted, $projectConfig): array {
        $settings = pluginSettings(loadedPlugin());
        $saved = craftApp()->getPlugins()->savePluginSettings(loadedPlugin(), $posted);
        $errors = $settings->getErrors();
        $settings->clearErrors();

        return [
            'saved' => $saved,
            'projectConfig' => $projectConfig->get(SAVED_SETTINGS_PATH),
            'errors' => array_map(fn (array $messages): array => array_values(array_map(strval(...), $messages)), $errors),
        ];
    });

    try {
        return $configFile === null ? $save() : withConfigFileForSave($configFile, $save);
    } finally {
        if ($before === null) {
            $projectConfig->remove(SAVED_SETTINGS_PATH);
        } else {
            $projectConfig->set(SAVED_SETTINGS_PATH, $before);
        }

        // Restoring leaves Craft's working config ahead of the project config files. Its next pending check reports
        // that once and reloads, so check here and let the next test start from settled config.
        $projectConfig->areChangesPending(null, true);
        releaseProjectConfigLock();
    }
}

/**
 * @template T
 *
 * @param Closure(): T $callback
 * @return T
 */
function withConfigFileForSave(string $contents, Closure $callback): mixed
{
    $path = craftApp()->getConfig()->getConfigFilePath('watchkeeper');
    file_put_contents($path, $contents);

    try {
        return $callback();
    } finally {
        unlink($path);
    }
}

it('saves the settings into project config through Craft\'s own save (CAP-1, AD-4)', function() {
    $result = withEnvironment(['WATCHKEEPER_DASHBOARD_URL' => null], fn (): array => saveSettings([
        'dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL',
        'privateKey' => '$SITE_SIGNING_KEY',
        'pushInterval' => '7200',
        'webTrigger' => 'false',
        'timeout' => '5',
    ]));

    expect($result)->toBe([
        'saved' => true,
        'projectConfig' => [
            'dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL',
            'privateKey' => '$SITE_SIGNING_KEY',
            'pushInterval' => '7200',
            'timeout' => '5',
            'webTrigger' => 'false',
        ],
        'errors' => [],
    ]);
});

it('accepts a literal dashboard URL', function() {
    expect(saveSettings(['dashboardUrl' => 'https://dashboard.example.com/base'])['projectConfig'])->toBe([
        'dashboardUrl' => 'https://dashboard.example.com/base',
        'privateKey' => '$WATCHKEEPER_PRIVATE_KEY',
        'pushInterval' => 3600,
        'timeout' => 10,
        'webTrigger' => true,
    ]);
});

it('refuses a literal private key, says it must be an environment variable and writes nothing (CAP-1, AD-4)', function() {
    $key = KeyPair::generate()->secretKeyBase64Url();
    $before = craftApp()->getProjectConfig()->get(SAVED_SETTINGS_PATH);

    $result = saveSettings(['privateKey' => $key, 'timeout' => '5']);

    expect($result['saved'])->toBeFalse()
        ->and($result['projectConfig'])->toBe($before)
        ->and($result['errors'])->toBe(['privateKey' => [SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE]])
        ->and(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain($key)
    ;
});

it('refuses the same invalid values as the console, saying what to fix', function(string $setting, string $value, string $message) {
    $result = withEnvironment(
        ['WATCHKEEPER_TEST_BAD_URL' => 'http://dashboard.example.com', 'WATCHKEEPER_TEST_BAD_KEY' => 'not-a-key'],
        fn (): array => saveSettings([$setting => $value]),
    );

    expect($result['saved'])->toBeFalse()
        ->and($result['errors'])->toBe([$setting => [$message]])
    ;
})->with([
    'http url' => ['dashboardUrl', 'http://dashboard.example.com', 'Dashboard base URL is not canonical: scheme must be https.'],
    'url with userinfo' => ['dashboardUrl', 'https://user:pass@dashboard.example.com', 'Dashboard base URL is not canonical: userinfo is not allowed.'],
    'dollar and a key that fits a name' => ['privateKey', '$' . keyShapedLikeAVariableName(), SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE],
    'short interval' => ['pushInterval', '60', 'The push interval must be a whole number of seconds from 900 to 86400.'],
    'long timeout' => ['timeout', '61', 'The timeout must be a whole number of seconds from 1 to 60.'],
    'web trigger word' => ['webTrigger', 'sometimes', 'The web trigger must be true or false.'],
]);

it('saves a variable reference whatever the variable holds in this environment, since each environment sets its own', function() {
    $result = withEnvironment(
        ['WATCHKEEPER_TEST_BAD_URL' => 'http://dashboard.example.com', 'WATCHKEEPER_TEST_BAD_KEY' => 'not-a-key'],
        fn (): array => saveSettings(['dashboardUrl' => '$WATCHKEEPER_TEST_BAD_URL', 'privateKey' => '$WATCHKEEPER_TEST_BAD_KEY', 'timeout' => '${WATCHKEEPER_TEST_UNSET}']),
    );

    expect($result)->toBe([
        'saved' => true,
        'projectConfig' => [
            'dashboardUrl' => '$WATCHKEEPER_TEST_BAD_URL',
            'privateKey' => '$WATCHKEEPER_TEST_BAD_KEY',
            'pushInterval' => 3600,
            'timeout' => '${WATCHKEEPER_TEST_UNSET}',
            'webTrigger' => true,
        ],
        'errors' => [],
    ]);
});

it('never writes a key typed after a dollar sign to project config (AD-4)', function() {
    $key = keyShapedLikeAVariableName();

    $result = saveSettings(['privateKey' => '$' . $key]);

    expect($result['saved'])->toBeFalse()
        ->and(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain($key)
        ->and(json_encode(craftApp()->getProjectConfig()->get('plugins'), JSON_THROW_ON_ERROR))->not->toContain($key)
    ;
});

it('treats plugin settings in config/app.php as overrides that a save never copies (AD-4)', function() {
    $plugins = craftApp()->getPlugins();
    $property = new ReflectionProperty($plugins, 'pluginConfigs');
    $previous = $property->isInitialized($plugins) ? $plugins->pluginConfigs : null;
    $plugins->pluginConfigs = ['watchkeeper' => ['settings' => ['dashboardUrl' => 'https://app-config.example.com']]];

    try {
        $overridden = pluginSettings(loadedPlugin())->overridden();
        $result = saveSettings(['dashboardUrl' => 'https://posted.example.com', 'timeout' => '20']);
    } finally {
        if ($previous === null) {
            unset($plugins->pluginConfigs);
        } else {
            $plugins->pluginConfigs = $previous;
        }
    }

    expect($overridden)->toBe(['dashboardUrl'])
        ->and($result)->toBe(['saved' => true, 'projectConfig' => ['privateKey' => '$WATCHKEEPER_PRIVATE_KEY', 'pushInterval' => 3600, 'timeout' => '20', 'webTrigger' => true], 'errors' => []])
    ;
});

it('never writes a value set in config/watchkeeper.php to project config, even a literal key or a posted override (AD-4)', function() {
    $key = KeyPair::generate()->secretKeyBase64Url();
    $config = "<?php return ['dashboardUrl' => 'http://config-file.example.com', 'privateKey' => '{$key}'];";

    $result = saveSettings(['dashboardUrl' => 'https://posted.example.com', 'privateKey' => '$POSTED', 'timeout' => '20'], $config);

    expect($result)->toBe(['saved' => true, 'projectConfig' => ['pushInterval' => 3600, 'timeout' => '20', 'webTrigger' => true], 'errors' => []])
        ->and(json_encode(craftApp()->getProjectConfig()->get('plugins'), JSON_THROW_ON_ERROR))->not->toContain($key)
    ;
});

it('names the settings that config/watchkeeper.php overrides', function() {
    $overridden = withConfigFileForSave("<?php return ['timeout' => 5, 'unknown' => 1];", fn (): array => pluginSettings(loadedPlugin())->overridden());

    expect($overridden)->toBe(['timeout'])
        ->and(pluginSettings(loadedPlugin())->overridden())->toBe([])
    ;
});

it('saves Watchkeeper Cloud as its address when the Cloud choice is posted, whatever URL comes with it', function() {
    $result = saveSettings(['dashboardType' => 'cloud', 'dashboardUrl' => 'https://ignored.example.com']);

    expect($result['saved'])->toBeTrue()
        ->and(is_array($result['projectConfig']) ? $result['projectConfig']['dashboardUrl'] : null)->toBe(AgentSettings::CLOUD_DASHBOARD_URL)
        ->and(is_array($result['projectConfig']) ? array_keys($result['projectConfig']) : [])->not->toContain('dashboardType')
    ;
});

it('saves a self-hosted address, and asks for one when Self-hosted is chosen without it', function() {
    $saved = saveSettings(['dashboardType' => 'self-hosted', 'dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL']);
    $refused = saveSettings(['dashboardType' => 'self-hosted', 'dashboardUrl' => '']);

    expect(is_array($saved['projectConfig']) ? $saved['projectConfig']['dashboardUrl'] : null)->toBe('$WATCHKEEPER_DASHBOARD_URL')
        ->and($refused['saved'])->toBeFalse()
        ->and($refused['errors'])->toBe(['dashboardUrl' => [SettingMessages::SELF_HOSTED_WITHOUT_URL]])
    ;
});

it('saves the web trigger lightswitch as on or off, never as the empty value that means the default', function(string $posted, bool $expected) {
    $result = saveSettings(['webTriggerSwitch' => $posted]);

    expect(is_array($result['projectConfig']) ? $result['projectConfig']['webTrigger'] : null)->toBe($expected)
        ->and(is_array($result['projectConfig']) ? array_keys($result['projectConfig']) : [])->not->toContain('webTriggerSwitch')
    ;
})->with([
    'on' => ['1', true],
    'off' => ['', false],
]);

it('keeps the settings a step does not post when it saves its own', function() {
    $result = withPluginSettings(['dashboardUrl' => 'https://dashboard.example.com', 'timeout' => 20], fn (): array => saveSettings(['privateKey' => '$WK_OTHER_KEY']));

    expect($result['projectConfig'])->toBe([
        'dashboardUrl' => 'https://dashboard.example.com',
        'privateKey' => '$WK_OTHER_KEY',
        'pushInterval' => 3600,
        'timeout' => 20,
        'webTrigger' => true,
    ]);
});
