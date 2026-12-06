<?php

declare(strict_types=1);

use craft\events\RegisterComponentTypesEvent;
use craft\services\Dashboard;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\CachePushStateWriter;
use watchkeeperhq\watchkeeper\adapters\StatusWidgetPanel;
use watchkeeperhq\watchkeeper\services\Attempt;
use watchkeeperhq\watchkeeper\services\PushOutcome;
use watchkeeperhq\watchkeeper\tests\Support\CraftComponents;
use watchkeeperhq\watchkeeper\tests\Support\Fixtures;
use watchkeeperhq\watchkeeper\tests\Support\OnboardingRequests;
use watchkeeperhq\watchkeeper\tests\Support\WriteTrackingCache;
use watchkeeperhq\watchkeeper\widgets\StatusWidget;

/**
 * @template T
 *
 * @param Closure(): T $callback
 * @return T
 */
function asViewer(?craft\elements\User $user, Closure $callback): mixed
{
    $session = craftApp()->getUser();
    $previous = $session->getIdentity();
    $session->setIdentity($user);

    try {
        return $callback();
    } finally {
        $session->setIdentity($previous);
    }
}

function widgetBody(): ?string
{
    return withEnvironment(
        ['WATCHKEEPER_PRIVATE_KEY' => KeyPair::fromSeed(str_repeat("\x16", SODIUM_CRYPTO_SIGN_SEEDBYTES))->secretKeyBase64Url()],
        fn (): ?string => withPluginSettings(['dashboardUrl' => 'https://dashboard.example.com/base'], fn (): ?string => (new StatusWidget())->getBodyHtml()),
    );
}

beforeEach(function() {
    CraftComponents::save(['cache']);
    craftApp()->set('cache', new WriteTrackingCache());
});

afterEach(function() {
    CraftComponents::restore();
});

it('offers the widget on Craft\'s dashboard', function() {
    $event = new RegisterComponentTypesEvent(['types' => []]);

    craftApp()->getDashboard()->trigger(Dashboard::EVENT_REGISTER_WIDGET_TYPES, $event);

    expect($event->types)->toContain(StatusWidget::class)
        ->and(StatusWidget::displayName())->toBe('Watchkeeper')
        ->and(StatusWidget::icon())->toBe(StatusWidgetPanel::ICON)
        ->and(is_file(StatusWidgetPanel::ICON))->toBeTrue()
    ;
});

it('offers and shows the widget to admins only (AD-5)', function() {
    [$adminSelectable, $adminBody] = asViewer(OnboardingRequests::admin(), fn (): array => [StatusWidget::isSelectable(), widgetBody()]);
    [$editorSelectable, $editorBody] = asViewer(OnboardingRequests::nonAdmin(), fn (): array => [StatusWidget::isSelectable(), widgetBody()]);

    expect($adminSelectable)->toBeTrue()
        ->and($adminBody)->toContain('data-watchkeeper-widget')
        ->and($editorSelectable)->toBeFalse()
        ->and($editorBody)->toBeNull()
    ;
});

it('shows the cached status and what stood out in the last report, writing nothing and sending nothing', function() {
    $writer = new CachePushStateWriter();
    $writer->recordAttempt(time());
    $writer->recordSuccess(time());
    $report = json_encode(Fixtures::report('critical-craft-release'), JSON_THROW_ON_ERROR);
    $writer->recordOutcome(new Attempt(time(), PushOutcome::Sent, 202), $report);
    trackingCache()->writes = [];

    $body = (string) asViewer(OnboardingRequests::admin(), fn (): ?string => widgetBody());

    expect($body)->toContain('Reporting normally')
        ->and($body)->toContain('Last report accepted')
        ->and($body)->toContain('From the last report')
        ->and($body)->toContain('is a critical update')
        ->and($body)->toContain('href="https://dashboard.example.com/base/"')
        ->and($body)->toContain('settings/plugins/watchkeeper')
        ->and(trackingCache()->writes)->toBe([])
    ;
});

it('shows the status alone when no report has been accepted yet', function() {
    $body = (string) asViewer(OnboardingRequests::admin(), fn (): ?string => widgetBody());

    expect($body)->toContain('Waiting for the first report')
        ->and($body)->not->toContain('From the last report')
    ;
});
