<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use RuntimeException;

trait FailsOnDemand
{
    public const FAILURE_MESSAGE = 'Probe failed reading /var/www/secret/.env';

    /** @var list<string> */
    public array $throwing = [];

    private function guard(string $method): void
    {
        if (in_array($method, $this->throwing, true)) {
            throw new RuntimeException(self::FAILURE_MESSAGE);
        }
    }
}
