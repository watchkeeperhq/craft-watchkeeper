<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\web\Controller;
use craft\web\Request;
use craft\web\View;
use RuntimeException;
use watchkeeperhq\watchkeeper\assets\OnboardingAsset;
use watchkeeperhq\watchkeeper\Plugin;
use watchkeeperhq\watchkeeper\services\OnboardingPage;
use watchkeeperhq\watchkeeper\services\PageRequest;
use watchkeeperhq\watchkeeper\services\Preview;
use watchkeeperhq\watchkeeper\services\ReportBuilder;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\services\StatusOverview;
use watchkeeperhq\watchkeeper\services\SystemClock;
use yii\web\Response;

class SettingsPage
{
    public const TEMPLATE = 'watchkeeper/_settings';

    public const NAMESPACE = 'settings';

    public const TABS = [
        PageRequest::STATUS => 'Status',
        PageRequest::PREVIEW => 'Report preview',
        PageRequest::SCHEDULE => 'Schedule',
    ];

    public static function html(Plugin $plugin, bool $readOnly, ?PageRequest $request = null): string
    {
        return self::render(self::variables($plugin, $request ?? self::request()), $readOnly);
    }

    /**
     * Craft's own settings screen, with the page's tabs once the site is set up. Craft's default read-only page disables
     * every button and drops the page's scripts, which would also switch off Generate key and the test; this page
     * disables only the setting fields.
     */
    public static function response(Plugin $plugin, bool $readOnly): Response
    {
        $controller = CraftApplication::current()->controller;

        if (! $controller instanceof Controller) {
            throw new RuntimeException('The settings page needs a control panel request.');
        }

        $variables = self::variables($plugin, self::request());
        $tabs = $variables['mode'] === OnboardingPage::TABS ? self::tabs() : [];

        return $controller->renderTemplate('settings/plugins/_settings.twig', [
            'plugin' => $plugin,
            'settingsHtml' => self::view()->namespaceInputs(fn (): string => self::render($variables, $readOnly), self::NAMESPACE),
            'readOnly' => $readOnly,
            'tabs' => $tabs,
            'selectedTab' => $tabs === [] || ! is_string($variables['tab']) ? null : self::tabId($variables['tab']),
        ]);
    }

    public static function tabId(string $tab): string
    {
        return self::NAMESPACE . "-tab-{$tab}";
    }

    /**
     * @return array<string, array{label: string, url: string}>
     */
    private static function tabs(): array
    {
        $tabs = [];

        foreach (self::TABS as $tab => $label) {
            $tabs[self::tabId($tab)] = ['label' => Translations::t($label), 'url' => '#' . self::tabId($tab)];
        }

        return $tabs;
    }

    /**
     * @param array<string, mixed> $variables
     */
    private static function render(array $variables, bool $readOnly): string
    {
        $view = self::view();
        $view->registerAssetBundle(OnboardingAsset::class);
        $view->registerTranslations(Translations::CATEGORY, OnboardingAsset::MESSAGES);
        self::keepOutOfBrowserCaches();

        return $view->renderTemplate(self::TEMPLATE, [...$variables, 'readOnly' => $readOnly], View::TEMPLATE_MODE_CP);
    }

    /**
     * @return array<string, mixed>
     */
    private static function variables(Plugin $plugin, PageRequest $request): array
    {
        return self::page($plugin)->variables($request);
    }

    // The page's own navigation: which step, tab or view to show. Nothing in the query string changes anything.
    private static function request(): PageRequest
    {
        $request = CraftApplication::current()->getRequest();

        if (! $request instanceof Request) {
            return new PageRequest();
        }

        return PageRequest::fromQuery($request->getQueryParam('step'), $request->getQueryParam('tab'), $request->getQueryParam('view'));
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
            new StatusOverview($agent, new CachePushStateReader(), $log),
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
