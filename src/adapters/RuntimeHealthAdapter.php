<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\db\Connection;
use craft\db\Query;
use craft\queue\Queue;
use RuntimeException;

class RuntimeHealthAdapter implements HealthAdapter
{
    public function queueTotalJobs(): int
    {
        return $this->queue()->getTotalJobs();
    }

    public function queueFailedJobs(): int
    {
        $queue = $this->queue();
        $db = $queue->db instanceof Connection ? $queue->db : throw new RuntimeException('The queue has no database connection.');

        // Queue::getTotalFailed() first rewrites expired reservations; count directly to stay read-only.
        return (int) (new Query())
            ->from([$queue->tableName])
            ->where(['channel' => $queue->channel ?? 'queue', 'fail' => true])
            ->count('*', $queue->db)
        ;
    }

    public function deprecationWarnings(): int
    {
        return CraftApplication::current()->getDeprecator()->getTotalLogs();
    }

    public function pendingProjectConfigChanges(): bool
    {
        $projectConfig = CraftApplication::current()->getProjectConfig();

        // Craft regenerates or saves the config files on this path before returning false; skip it to stay read-only.
        if ($projectConfig->getHadFileWriteIssues() || ! $projectConfig->getDoesExternalConfigExist()) {
            return false;
        }

        return $projectConfig->areChangesPending();
    }

    private function queue(): Queue
    {
        $queue = CraftApplication::current()->getQueue();

        return $queue instanceof Queue ? $queue : throw new RuntimeException('The queue does not report job totals.');
    }
}
