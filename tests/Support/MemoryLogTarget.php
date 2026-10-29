<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use yii\helpers\VarDumper;
use yii\log\Logger;
use yii\log\Target;

class MemoryLogTarget extends Target
{
    /** @var array<int, string> */
    public $logVars = [];

    /** @var list<array{level: string, category: string, text: string}> */
    public array $lines = [];

    public function export(): void
    {
        foreach ($this->messages as $message) {
            if (! is_array($message)) {
                continue;
            }

            [$text, $level, $category] = $message;
            $this->lines[] = [
                'level' => Logger::getLevelName(is_int($level) ? $level : 0),
                'category' => is_string($category) ? $category : '',
                'text' => is_string($text) ? $text : VarDumper::export($text),
            ];
        }
    }
}
