<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\adapters\SettingsPage;
use watchkeeperhq\watchkeeper\assets\OnboardingAsset;
use watchkeeperhq\watchkeeper\controllers\OnboardingController;
use watchkeeperhq\watchkeeper\services\SettingMessages;

/**
 * @return array<string, string>
 */
function translations(): array
{
    /** @var array<string, string> */
    return require __DIR__ . '/../src/translations/en/watchkeeper.php';
}

function unquoted(string $literal): string
{
    return str_replace(["\\'", '\\\\'], ["'", '\\'], $literal);
}

it('has a translation for every literal the templates pass through the watchkeeper category', function() {
    $missing = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src/templates', FilesystemIterator::SKIP_DOTS)) as $file) {
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'\\s*\\)?\\s*\\|\\s*t\\('watchkeeper'/", (string) file_get_contents($file instanceof SplFileInfo ? $file->getPathname() : ''), $matches);

        foreach ($matches[1] as $literal) {
            if (! array_key_exists(unquoted($literal), translations())) {
                $missing[] = unquoted($literal);
            }
        }
    }

    expect($missing)->toBe([]);
});

it('has a translation for every message the services and adapters build', function() {
    $missing = [];

    foreach (glob(__DIR__ . '/../src/{services,adapters,controllers,models,widgets}/*.php', GLOB_BRACE) ?: [] as $file) {
        $code = (string) file_get_contents($file);
        preg_match_all("/(?:new Message|Translations::t)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $code, $single);
        preg_match_all('/new Message\\(\\s*"((?:[^"\\\\]|\\\\.)*)"/', $code, $double);

        foreach ([...array_map(unquoted(...), $single[1]), ...array_map(stripcslashes(...), $double[1])] as $text) {
            if (! array_key_exists($text, translations())) {
                $missing[] = $text;
            }
        }
    }

    expect($missing)->toBe([]);
});

it('has a translation for the strings the page translates by name', function() {
    $named = [
        ...array_values(SettingsPage::TABS),
        ...OnboardingAsset::MESSAGES,
        SettingMessages::PRIVATE_KEY_NOT_A_REFERENCE,
        SettingMessages::SELF_HOSTED_WITHOUT_URL,
        OnboardingController::CONNECTED,
        OnboardingController::KEY_NOT_GENERATED,
        OnboardingController::COOLING_DOWN,
    ];

    expect(array_values(array_diff($named, array_keys(translations()))))->toBe([]);
});

it('maps each English string to itself, with the same placeholders', function() {
    foreach (translations() as $source => $translation) {
        expect($translation)->toBe($source);
    }
});
