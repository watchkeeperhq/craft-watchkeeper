<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\assets;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

class OnboardingAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CpAsset::class];
        $this->js = ['onboarding.js'];

        parent::init();
    }
}
