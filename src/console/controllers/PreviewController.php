<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\console\controllers;

use craft\console\Controller;
use watchkeeperhq\watchkeeper\adapters\CraftAgentLog;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimeCraftAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimeHealthAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimePhpAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimePluginsAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimeUpdatesAdapter;
use watchkeeperhq\watchkeeper\services\Preview;
use watchkeeperhq\watchkeeper\services\ReportBuilder;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\services\SystemClock;

class PreviewController extends Controller
{
    public function actionIndex(): int
    {
        $encoder = new ReportEncoder(new ReportBuilder(
            new RuntimeCraftAdapter(),
            new RuntimePhpAdapter(),
            new RuntimeUpdatesAdapter(),
            new RuntimePluginsAdapter(),
            new RuntimeHealthAdapter(),
            new SystemClock(),
            new CraftAgentLog(),
        ));
        $result = (new Preview(new RuntimeAgentAdapter(), $encoder))->run();

        foreach ($result->lines as $line) {
            $this->stdout($line . PHP_EOL);
        }

        return $result->exitCode;
    }
}
