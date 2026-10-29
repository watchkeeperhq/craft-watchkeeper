<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use watchkeeperhq\protocol\Envelope\RandomRequestIdGenerator;
use watchkeeperhq\watchkeeper\services\PushClient;
use watchkeeperhq\watchkeeper\services\PushGate;
use watchkeeperhq\watchkeeper\services\PushScheduler;
use watchkeeperhq\watchkeeper\services\ReportBuilder;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\services\SystemClock;
use watchkeeperhq\watchkeeper\services\WebTrigger;

class RuntimePush
{
    public static function scheduler(HttpTransport $transport): PushScheduler
    {
        $clock = new SystemClock();
        $log = new CraftAgentLog();
        $agent = new RuntimeAgentAdapter();
        $encoder = new ReportEncoder(new ReportBuilder(
            new RuntimeCraftAdapter(),
            new RuntimePhpAdapter(),
            new RuntimeUpdatesAdapter(),
            new RuntimePluginsAdapter(),
            new RuntimeHealthAdapter(),
            $clock,
            $log,
        ));
        $client = new PushClient($agent, $encoder, $clock, new RandomRequestIdGenerator(), $transport, $log);

        return new PushScheduler($agent, self::gate($clock, $log), $client, $log);
    }

    public static function webTrigger(): WebTrigger
    {
        $log = new CraftAgentLog();

        return new WebTrigger(new RuntimeAgentAdapter(), self::gate(new SystemClock(), $log), new CraftPushQueue(), $log);
    }

    private static function gate(SystemClock $clock, AgentLog $log): PushGate
    {
        return new PushGate(new CachePushGateStore(), new CraftClaimMutex(), new CachePushStateWriter(), $clock, new RandomRequestIdGenerator(), $log);
    }
}
