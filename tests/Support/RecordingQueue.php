<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use RuntimeException;
use yii\queue\Queue;

class RecordingQueue extends Queue
{
    /** @var list<mixed> */
    public array $jobs = [];

    public bool $refusing = false;

    public function push($job): ?string
    {
        if ($this->refusing) {
            return null;
        }

        $this->jobs[] = $job;

        return (string) count($this->jobs);
    }

    public function status($id): int
    {
        return self::STATUS_WAITING;
    }

    protected function pushMessage($payload, $ttr, $delay, $priority): string
    {
        throw new RuntimeException('Jobs are recorded, not serialised.');
    }
}
