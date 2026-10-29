<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

class ReportEncoder
{
    public const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(
        private readonly ReportBuilder $builder,
    ) {
    }

    public function encode(int $pushInterval, string $agentVersion, int $updateCheckTimeout): string
    {
        return json_encode($this->builder->build($pushInterval, $agentVersion, $updateCheckTimeout), self::FLAGS);
    }
}
