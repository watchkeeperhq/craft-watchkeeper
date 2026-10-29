<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use yii\caching\ArrayCache;

class WriteTrackingCache extends ArrayCache
{
    use RecordsCacheWrites;
}
