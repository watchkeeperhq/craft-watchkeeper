<?php

declare(strict_types=1);

use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\services\Attempt;
use watchkeeperhq\watchkeeper\services\PushOutcome;
use watchkeeperhq\watchkeeper\services\StatusOverview;
use watchkeeperhq\watchkeeper\tests\Support\FakeAgentAdapter;
use watchkeeperhq\watchkeeper\tests\Support\FakePushState;
use watchkeeperhq\watchkeeper\tests\Support\RecordingLog;

const OVERVIEW_NOW = 1800000000;

function overviewKey(): KeyPair
{
    return KeyPair::fromSeed(str_repeat("\x15", SODIUM_CRYPTO_SIGN_SEEDBYTES));
}

function overviewAgent(): FakeAgentAdapter
{
    $agent = new FakeAgentAdapter();
    $agent->dashboardUrl = 'https://Dashboard.Example.com/base?token=secret';
    $agent->privateKey = overviewKey()->secretKeyBase64Url();

    return $agent;
}

/**
 * @return array<array-key, mixed>
 */
function overview(FakeAgentAdapter $agent, FakePushState $state, bool $logging = true): array
{
    $log = new RecordingLog();
    $log->writing = $logging;

    return rendered((new StatusOverview($agent, $state, $log))->run());
}

function failedAt(PushOutcome $outcome, ?int $status = null): FakePushState
{
    return new FakePushState(OVERVIEW_NOW, OVERVIEW_NOW - 7200, 2, [new Attempt(OVERVIEW_NOW, $outcome, $status), new Attempt(OVERVIEW_NOW - 3600, PushOutcome::Sent, 202)]);
}

it('reports normally after an accepted report, with the cards and the recent attempts (CAP-3)', function() {
    $state = new FakePushState(OVERVIEW_NOW, OVERVIEW_NOW, 0, [new Attempt(OVERVIEW_NOW, PushOutcome::Sent, 202), new Attempt(OVERVIEW_NOW - 3600, PushOutcome::TransportFailed)]);

    expect(overview(overviewAgent(), $state))->toBe([
        'state' => StatusOverview::NORMAL,
        'severity' => 'resolved',
        'title' => 'Reporting normally',
        'summary' => 'Connected to dashboard.example.com.',
        'fix' => null,
        'finishStep' => null,
        'host' => 'dashboard.example.com',
        'lastAttempt' => ['at' => OVERVIEW_NOW, 'succeeded' => true, 'label' => 'Accepted'],
        'lastSuccess' => OVERVIEW_NOW,
        'nextDue' => OVERVIEW_NOW + 3600,
        'failures' => 0,
        'interval' => 'Every hour',
        'webTrigger' => true,
        'fingerprint' => overviewKey()->keyId()->value,
        'warningsLogged' => true,
        'attempts' => [
            ['at' => OVERVIEW_NOW, 'succeeded' => true, 'label' => 'Accepted'],
            ['at' => OVERVIEW_NOW - 3600, 'succeeded' => false, 'label' => 'Could not reach the dashboard'],
        ],
    ]);
});

it('waits for the first report when nothing has been sent', function() {
    $overview = overview(overviewAgent(), new FakePushState());

    expect([$overview['state'], $overview['title'], $overview['summary'], $overview['nextDue']])->toBe([
        StatusOverview::WAITING, 'Waiting for the first report', 'Connected to dashboard.example.com. No report has been sent yet.', null,
    ]);
});

it('reads a site upgraded from 1.0, which kept times but no history', function(?int $lastSuccess, string $state, string $summary) {
    $overview = overview(overviewAgent(), new FakePushState(OVERVIEW_NOW, $lastSuccess));

    expect([$overview['state'], $overview['summary']])->toBe([$state, $summary]);
})->with([
    'last attempt succeeded' => [OVERVIEW_NOW, StatusOverview::NORMAL, 'Connected to dashboard.example.com.'],
    'last attempt failed' => [OVERVIEW_NOW - 60, StatusOverview::FAILING, 'The last report was not delivered.'],
]);

it('names the reason and the fix for each failing state, with the doubled wait before the next try', function(PushOutcome $outcome, ?int $status, string $state, string $title, string $summary, string $fix) {
    $overview = overview(overviewAgent(), failedAt($outcome, $status));

    expect([$overview['state'], $overview['title'], $overview['summary'], $overview['fix']])->toBe([$state, $title, $summary, $fix])
        ->and($overview['nextDue'])->toBe(OVERVIEW_NOW + 7200)
        ->and($overview['failures'])->toBe(2)
    ;
})->with([
    'unknown key' => [PushOutcome::Rejected, 401, StatusOverview::FAILING, 'Not reporting', "The dashboard refused the last report (401). It does not recognise this site's key, so the site will soon show as not reporting there too.", 'Check that the site in the dashboard has the public key with fingerprint ' . overviewKey()->keyId()->value . '. If the key was replaced, add the new public key there.'],
    'dashboard error' => [PushOutcome::Rejected, 503, StatusOverview::FAILING, 'Not reporting', 'The dashboard answered 503 to the last report.', 'The dashboard had a problem of its own. The next attempt may work; if it keeps failing, check the dashboard.'],
    'wrong address' => [PushOutcome::Rejected, 404, StatusOverview::FAILING, 'Not reporting', 'The dashboard answered 404 to the last report.', 'Check the dashboard address and that this site has been added there.'],
    'redirect' => [PushOutcome::Redirected, 301, StatusOverview::FAILING, 'Not reporting', 'The dashboard answered 301, a redirect, which is never followed.', "Use the dashboard's final https address."],
    'clock' => [PushOutcome::ClockSkew, 401, StatusOverview::CLOCK, 'Server clock is out', "This server's clock is more than 5 minutes out, so the dashboard refuses its reports.", 'Turn on time synchronisation, or ask the host to.'],
    'unreachable' => [PushOutcome::TransportFailed, null, StatusOverview::UNREACHABLE, "Can't reach the dashboard", 'The last attempt could not reach dashboard.example.com within 10 seconds.', 'Check that the server allows outbound HTTPS to dashboard.example.com.'],
    'report failed' => [PushOutcome::ReportFailed, null, StatusOverview::FAILING, 'Not reporting', 'The last report was not sent.', "Craft's log has a watchkeeper warning with the reason code report_failed."],
]);

it('says set-up is incomplete and which step finishes it', function(array $settings, string $summary, ?int $step) {
    $agent = overviewAgent();

    foreach ($settings as $name => $value) {
        $agent->{$name} = $value;
    }

    $overview = overview($agent, new FakePushState(OVERVIEW_NOW, OVERVIEW_NOW));

    expect([$overview['state'], $overview['severity'], $overview['title'], $overview['summary'], $overview['finishStep']])->toBe([StatusOverview::INCOMPLETE, 'medium', 'Set-up incomplete', $summary, $step]);
})->with([
    'no dashboard' => [['dashboardUrl' => null], 'No dashboard is set for this environment, so nothing is sent.', 1],
    'no key' => [['privateKey' => null], 'The private key variable is empty in this environment, so nothing is sent.', 2],
    'not a key' => [['privateKey' => 'not-a-key'], 'The private key variable does not hold a valid key, so nothing is sent.', 2],
    'bad timeout' => [['timeout' => 900], 'The timeout setting is not valid, so nothing is sent.', null],
]);

it('shows the schedule, a web trigger that is off and a site that does not log warnings', function() {
    $agent = overviewAgent();
    $agent->pushInterval = 21600;
    $agent->webTrigger = false;

    $overview = overview($agent, new FakePushState(), false);

    expect([$overview['interval'], $overview['webTrigger'], $overview['warningsLogged']])->toBe(['Every 6 hours', false, false]);
});

it('says the status cannot be read instead of failing the page', function(string $throwing) {
    $agent = overviewAgent();
    $state = new FakePushState();
    $agent->throwing = $throwing === 'settings' ? ['settings'] : [];
    $state->throwing = $throwing === 'settings' ? [] : [$throwing];

    $overview = overview($agent, $state);

    expect([$overview['state'], $overview['title'], $overview['summary'], $overview['fix'], $overview['attempts']])->toBe([
        StatusOverview::UNREADABLE, 'Status unavailable', 'The settings or the push state cannot be read.', 'Run php craft watchkeeper/status for details.', [],
    ]);
})->with(['settings', 'recentAttempts', 'failures']);

it('labels every outcome an attempt can record', function(PushOutcome $outcome, ?int $status, string $label) {
    expect((string) StatusOverview::attemptLabel(new Attempt(OVERVIEW_NOW, $outcome, $status)))->toBe($label);
})->with([
    [PushOutcome::Sent, 202, 'Accepted'],
    [PushOutcome::SuccessNotRecorded, 202, 'Accepted, but the push state could not be saved'],
    [PushOutcome::Rejected, 401, 'Refused by the dashboard (401)'],
    [PushOutcome::Redirected, 302, 'Redirected by the dashboard (302), not followed'],
    [PushOutcome::ClockSkew, 401, 'Refused (401): the server clock is out'],
    [PushOutcome::TransportFailed, null, 'Could not reach the dashboard'],
    [PushOutcome::BadSettings, null, 'Not sent: set-up incomplete'],
    [PushOutcome::ReportFailed, null, 'Not sent: the report could not be built'],
    [PushOutcome::BodyTooLarge, null, 'Not sent: the report is over 256 KB'],
    [PushOutcome::StateNotRecorded, null, 'Not delivered, and the push state could not be saved'],
    [PushOutcome::Failed, null, 'Not sent: the push failed (push_failed)'],
]);

it('counts a delivered report whose state was not saved as a success', function() {
    expect((new Attempt(OVERVIEW_NOW, PushOutcome::SuccessNotRecorded, 202))->succeeded())->toBeTrue()
        ->and(overview(overviewAgent(), new FakePushState(OVERVIEW_NOW, null, 0, [new Attempt(OVERVIEW_NOW, PushOutcome::SuccessNotRecorded, 202)]))['state'])->toBe(StatusOverview::NORMAL)
    ;
});

it('waits for the next report once set-up is complete after an attempt that found it incomplete', function() {
    $overview = overview(overviewAgent(), failedAt(PushOutcome::BadSettings));

    expect([$overview['state'], $overview['summary'], $overview['fix']])->toBe([StatusOverview::WAITING, 'Connected to dashboard.example.com. Set-up is complete, so the next report goes out when it is due.', null]);
});
