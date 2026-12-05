<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\web\Controller;
use craft\web\View;
use RuntimeException;
use watchkeeperhq\watchkeeper\assets\OnboardingAsset;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\services\OnboardingPage;
use watchkeeperhq\watchkeeper\services\Preview;
use watchkeeperhq\watchkeeper\services\ReportBuilder;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\services\StatusReport;
use watchkeeperhq\watchkeeper\services\SystemClock;
use yii\web\Response;

class SettingsPage
{
    public const TEMPLATE = 'watchkeeper/_settings';

    public static function html(Plugin $plugin, bool $readOnly): string
    {
        $view = self::view();
        $view->registerAssetBundle(OnboardingAsset::class);
        self::keepOutOfBrowserCaches();

        return $view->renderTemplate(self::TEMPLATE, [
            ...self::page($plugin)->variables(),
            'readOnly' => $readOnly,
        ], View::TEMPLATE_MODE_CP);
    }

    /**
     * Craft's default read-only page disables every button and drops the page's scripts, which would also switch off
     * Generate key and Test connection; this page disables only the setting fields.
     */
    public static function readOnlyResponse(Plugin $plugin): Response
    {
        $controller = CraftApplication::current()->controller;

        if (! $controller instanceof Controller) {
            throw new RuntimeException('The settings page needs a control panel request.');
        }

        return $controller->renderTemplate('settings/plugins/_settings.twig', [
            'plugin' => $plugin,
            'settingsHtml' => self::view()->namespaceInputs(fn (): string => self::html($plugin, true), 'settings'),
            'readOnly' => true,
        ]);
    }

    private static function page(Plugin $plugin): OnboardingPage
    {
        $agent = new RuntimeAgentAdapter($plugin);
        $log = new CraftAgentLog();
        $encoder = new ReportEncoder(new ReportBuilder(
            new RuntimeCraftAdapter(),
            new RuntimePhpAdapter(),
            new RuntimeUpdatesAdapter(),
            new RuntimePluginsAdapter(),
            new RuntimeHealthAdapter(),
            new SystemClock(),
            $log,
        ));

        return new OnboardingPage(
            new RuntimeOnboardingSources($plugin),
            $agent,
            new RuntimeCraftAdapter(),
            new StatusReport($agent, new CachePushStateReader(), $log),
            new Preview($agent, $encoder),
        );
    }

    // The page that shows a generated key is never kept for the back button or by a proxy.
    private static function keepOutOfBrowserCaches(): void
    {
        $response = CraftApplication::current()->getResponse();

        if ($response instanceof Response) {
            $response->getHeaders()->set('Cache-Control', 'no-store');
        }
    }

    private static function view(): View
    {
        return CraftApplication::current()->getView();
    }
}
