<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\jobs;

use craft\queue\BaseJob;
use watchkeeperhq\watchkeeper\adapters\GuzzleHttpTransport;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\RuntimePush;
use watchkeeperhq\watchkeeper\services\PushResult;

class PushJob extends BaseJob
{
    public const DESCRIPTION = 'Sending a Watchkeeper report';

    public function execute($queue): void
    {
        $this->push();
    }

    protected function push(): PushResult
    {
        return RuntimePush::scheduler($this->transport())->runQueued();
    }

    protected function defaultDescription(): ?string
    {
        return self::DESCRIPTION;
    }

    protected function transport(): HttpTransport
    {
        return new GuzzleHttpTransport();
    }
}
