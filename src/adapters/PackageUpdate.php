<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use watchkeeperhq\protocol\Schema\PackageType;

class PackageUpdate
{
    /**
     * @param list<string> $releaseVersions newest first
     */
    public function __construct(
        public readonly PackageType $type,
        public readonly string $handle,
        public readonly ?string $packageName,
        public readonly array $releaseVersions,
        public readonly string $status,
        public readonly bool $abandoned,
        public readonly ?string $replacementName,
        public readonly ?bool $critical = null,
    ) {
    }
}
