<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

class UpdateCheck
{
    /**
     * @param list<PackageUpdate> $packages
     */
    public function __construct(
        public readonly bool $succeeded,
        public readonly array $packages,
    ) {
    }
}
