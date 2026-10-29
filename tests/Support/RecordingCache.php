<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use yii\caching\ArrayCache;

class RecordingCache extends ArrayCache
{
    /** @var list<array{key: string, value: array<array-key, mixed>, duration: int}> */
    public array $writes = [];

    public function set($key, $value, $duration = null, $dependency = null): bool
    {
        if (is_string($key) && is_array($value) && is_int($duration)) {
            $this->writes[] = ['key' => $key, 'value' => $value, 'duration' => $duration];
        }

        return parent::set($key, $value, $duration, $dependency);
    }
}
