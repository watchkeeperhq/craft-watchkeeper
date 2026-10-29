<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use yii\log\Logger;
use yii\log\Target;

/**
 * Collects every SQL statement Yii profiles, on any connection that has profiling enabled. Craft logs queries only
 * at debug level, which is dropped outside YII_DEBUG; profiling records the raw SQL whatever the debug setting.
 */
class RecordingQueryTarget extends Target
{
    /** @var list<string> */
    public array $statements = [];

    /** @var list<string> */
    public $categories = ['yii\db\Command::query', 'yii\db\Command::execute'];

    /** @var list<string> */
    public $logVars = [];

    public $exportInterval = 1;

    public bool $recording = false;

    public function export(): void
    {
        foreach ($this->messages as $message) {
            if ($this->recording && is_array($message) && ($message[1] ?? null) === Logger::LEVEL_PROFILE_BEGIN) {
                $this->statements[] = is_string($message[0] ?? null) ? $message[0] : '?';
            }
        }
    }
}
