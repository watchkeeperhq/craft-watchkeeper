<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use SensitiveParameter;

class ConfiguredSettings
{
    public function __construct(
        #[SensitiveParameter]
        public readonly bool|float|int|string|null $dashboardUrl,
        #[SensitiveParameter]
        public readonly bool|float|int|string|null $privateKey,
        public readonly bool|float|int|string|null $pushInterval,
        public readonly bool|float|int|string|null $webTrigger,
        public readonly bool|float|int|string|null $timeout,
    ) {
    }
}
