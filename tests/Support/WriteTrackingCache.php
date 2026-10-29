<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use yii\caching\ArrayCache;

class WriteTrackingCache extends ArrayCache
{
    /** @var list<string> */
    public array $writes = [];

    protected function setValue($key, $value, $duration): bool
    {
        $this->record('set', $key);

        return parent::setValue($key, $value, $duration);
    }

    protected function addValue($key, $value, $duration): bool
    {
        $this->record('add', $key);

        return parent::addValue($key, $value, $duration);
    }

    protected function deleteValue($key): bool
    {
        $this->record('delete', $key);

        return parent::deleteValue($key);
    }

    protected function flushValues(): bool
    {
        $this->record('flush', '');

        return parent::flushValues();
    }

    private function record(string $operation, mixed $key): void
    {
        $this->writes[] = trim($operation . ' ' . (is_string($key) ? $key : '?'));
    }
}
