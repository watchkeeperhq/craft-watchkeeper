<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use yii\caching\ArrayCache;

class CacheCallCounter extends ArrayCache
{
    public int $reads = 0;

    public int $writes = 0;

    public function get($key): mixed
    {
        $this->reads++;

        return parent::get($key);
    }

    /**
     * @return array<mixed>
     */
    public function multiGet($keys): array
    {
        $this->reads++;

        return parent::multiGet($keys);
    }

    public function exists($key): bool
    {
        $this->reads++;

        return parent::exists($key);
    }

    protected function setValue($key, $value, $duration): bool
    {
        $this->writes++;

        return parent::setValue($key, $value, $duration);
    }

    protected function addValue($key, $value, $duration): bool
    {
        $this->writes++;

        return parent::addValue($key, $value, $duration);
    }

    protected function deleteValue($key): bool
    {
        $this->writes++;

        return parent::deleteValue($key);
    }
}
