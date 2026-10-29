<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use yii\caching\FileCache;

/**
 * Craft's default cache backend, recording each write, so the runtime test sees the real cache files written.
 */
class RecordingFileCache extends FileCache
{
    use RecordsCacheWrites;
}
