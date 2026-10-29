<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use yii\caching\ArrayCache;

class ReadCountingCache extends ArrayCache
{
    /** @var array<string, int> by built key */
    public array $reads = [];

    protected function getValue($key): mixed
    {
        $this->reads[$key] = ($this->reads[$key] ?? 0) + 1;

        return parent::getValue($key);
    }

    public function readsOf(string $key): int
    {
        return $this->reads[$this->buildKey($key)] ?? 0;
    }
}
