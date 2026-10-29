<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\console\controllers;

use craft\console\Controller;
use watchkeeperhq\watchkeeper\adapters\CachePushStateReader;
use watchkeeperhq\watchkeeper\adapters\CraftAgentLog;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\services\StatusReport;

class StatusController extends Controller
{
    public function actionIndex(): int
    {
        $result = (new StatusReport(new RuntimeAgentAdapter(), new CachePushStateReader(), new CraftAgentLog()))->run();

        foreach ($result->lines as $line) {
            $this->stdout($line . PHP_EOL);
        }

        return $result->exitCode;
    }
}
