<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use craft\services\Api;
use RuntimeException;

class OfflineApi extends Api
{
    public int $calls = 0;

    public function getUpdates(array $maxVersions = []): never
    {
        $this->calls++;

        throw new RuntimeException('offline');
    }
}
