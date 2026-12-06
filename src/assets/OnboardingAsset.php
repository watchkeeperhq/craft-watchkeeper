<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\assets;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

class OnboardingAsset extends AssetBundle
{
    // The script's own copy, translated by Craft and read with Craft.t() in the browser.
    public const MESSAGES = [
        'The request failed. Reload the page and try again.',
        'Key generated. Copy it now: it is only shown once.',
        'Copied.',
        'The private key must be an environment variable reference, such as $WATCHKEEPER_PRIVATE_KEY. Never enter the key itself.',
    ];

    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CpAsset::class];
        $this->js = ['onboarding.js'];
        $this->css = ['onboarding.css'];

        parent::init();
    }
}
