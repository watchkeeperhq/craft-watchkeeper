<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\console\controllers;

use craft\console\Controller;
use watchkeeperhq\protocol\Contracts\RandomRequestIdGenerator;
use watchkeeperhq\watchkeeper\adapters\CachePushStateWriter;
use watchkeeperhq\watchkeeper\adapters\CraftAgentLog;
use watchkeeperhq\watchkeeper\adapters\GuzzleHttpTransport;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\RuntimeAgentAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimeCraftAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimeHealthAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimePhpAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimePluginsAdapter;
use watchkeeperhq\watchkeeper\adapters\RuntimeUpdatesAdapter;
use watchkeeperhq\watchkeeper\services\PushClient;
use watchkeeperhq\watchkeeper\services\ReportBuilder;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\services\SystemClock;

class PushController extends Controller
{
    public function actionIndex(): int
    {
        $clock = new SystemClock();
        $log = new CraftAgentLog();
        $encoder = new ReportEncoder(new ReportBuilder(
            new RuntimeCraftAdapter(),
            new RuntimePhpAdapter(),
            new RuntimeUpdatesAdapter(),
            new RuntimePluginsAdapter(),
            new RuntimeHealthAdapter(),
            $clock,
            $log,
        ));
        $client = new PushClient(
            new RuntimeAgentAdapter(),
            $encoder,
            $clock,
            new RandomRequestIdGenerator(),
            $this->transport(),
            new CachePushStateWriter(),
            $log,
        );
        $result = $client->push()->commandResult();

        foreach ($result->lines as $line) {
            $this->stdout($line . PHP_EOL);
        }

        return $result->exitCode;
    }

    protected function transport(): HttpTransport
    {
        return new GuzzleHttpTransport();
    }
}
