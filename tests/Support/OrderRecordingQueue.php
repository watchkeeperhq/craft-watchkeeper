<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use craft\queue\Queue;

/**
 * Craft's own queue, noting how much of the page had already been written when a job was pushed.
 */
class OrderRecordingQueue extends Queue
{
    public const PAGE = 'watchkeeper-test-page';

    /** @var list<bool> */
    public array $pageWrittenAtPush = [];

    public function push($job): ?string
    {
        $this->pageWrittenAtPush[] = str_contains((string) ob_get_contents(), self::PAGE);

        return parent::push($job);
    }
}
