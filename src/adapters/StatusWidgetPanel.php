<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\events\RegisterComponentTypesEvent;
use craft\services\Dashboard;
use craft\web\View;
use watchkeeperhq\watchkeeper\assets\OnboardingAsset;
use watchkeeperhq\watchkeeper\services\AgentSettings;
use watchkeeperhq\watchkeeper\services\DashboardLinks;
use watchkeeperhq\watchkeeper\services\ReportSummary;
use watchkeeperhq\watchkeeper\services\StatusOverview;
use watchkeeperhq\watchkeeper\widgets\StatusWidget;
use yii\base\Event;

class StatusWidgetPanel
{
    public const TEMPLATE = 'watchkeeper/_widget';

    public const ICON = __DIR__ . '/../icon-mask.svg';

    public const HIGHLIGHTS = 3;

    public static function register(): void
    {
        Event::on(Dashboard::class, Dashboard::EVENT_REGISTER_WIDGET_TYPES, static function(RegisterComponentTypesEvent $event): void {
            $event->types[] = StatusWidget::class;
        });
    }

    public static function viewerIsAdmin(): bool
    {
        return CraftApplication::current()->getUser()->getIsAdmin();
    }

    public static function html(): string
    {
        $agent = new RuntimeAgentAdapter();
        $state = new CachePushStateReader();
        $report = $state->lastReport();
        $summary = $report === null ? null : ReportSummary::fromBody($report);
        $view = CraftApplication::current()->getView();
        $view->registerAssetBundle(OnboardingAsset::class);

        return $view->renderTemplate(self::TEMPLATE, [
            'status' => (new StatusOverview($agent, $state, new CraftAgentLog()))->run(),
            'highlights' => array_slice($summary === null ? [] : $summary->highlights, 0, self::HIGHLIGHTS),
            'dashboardHome' => self::dashboardHome($agent),
        ], View::TEMPLATE_MODE_CP);
    }

    private static function dashboardHome(RuntimeAgentAdapter $agent): ?string
    {
        return DashboardLinks::for(AgentSettings::from($agent->settings())->dashboardUrl)?->home();
    }
}
