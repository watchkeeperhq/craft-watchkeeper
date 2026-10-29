<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

class InstalledPlugin
{
    public function __construct(
        public readonly string $handle,
        public readonly ?string $packageName,
        public readonly ?string $version,
        public readonly ?bool $enabled,
        public readonly ?string $licenseKeyStatus,
    ) {
    }
}
