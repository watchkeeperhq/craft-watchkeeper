<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\db\Connection;
use craft\db\Query;
use craft\queue\Queue;
use RuntimeException;
use watchkeeperhq\watchkeeper\jobs\PushJob;

class CraftPushQueue implements PushQueue
{
    // A plain read of Craft's queue table: Queue::getJobInfo() would first rewrite expired reservations.
    public function hasWaitingJob(): bool
    {
        $queue = CraftApplication::current()->getQueue();

        if (! $queue instanceof Queue) {
            return false;
        }

        return (new Query())
            ->from($queue->tableName)
            ->where(['description' => PushJob::DESCRIPTION, 'fail' => false])
            ->exists($queue->db instanceof Connection ? $queue->db : null)
        ;
    }

    public function push(): void
    {
        if (CraftApplication::current()->getQueue()->push(new PushJob()) === null) {
            throw new RuntimeException('The push job was not queued.');
        }
    }
}
