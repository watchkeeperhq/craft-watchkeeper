<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

trait RecordsCacheWrites
{
    /** @var list<string> */
    public array $writes = [];

    private bool $adding = false;

    protected function setValue($key, $value, $duration): bool
    {
        // FileCache::addValue() writes through setValue(); that is still one add.
        if (! $this->adding) {
            $this->record('set', $key);
        }

        return parent::setValue($key, $value, $duration);
    }

    protected function addValue($key, $value, $duration): bool
    {
        $this->record('add', $key);
        $this->adding = true;

        try {
            return parent::addValue($key, $value, $duration);
        } finally {
            $this->adding = false;
        }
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
