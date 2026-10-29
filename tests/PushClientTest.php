<?php

declare(strict_types=1);

use watchkeeperhq\protocol\Envelope\RandomRequestIdGenerator;
use watchkeeperhq\protocol\Contracts\RequestIdGenerator;
use watchkeeperhq\protocol\Envelope\Headers;
use watchkeeperhq\protocol\Envelope\RejectedRequest;
use watchkeeperhq\protocol\Envelope\RejectionReason;
use watchkeeperhq\protocol\Envelope\Transport;
use watchkeeperhq\protocol\Keys\KeyPair;
use watchkeeperhq\watchkeeper\services\Preview;
use watchkeeperhq\watchkeeper\services\PushClient;
use watchkeeperhq\watchkeeper\services\PushOutcome;
use watchkeeperhq\watchkeeper\services\PushResult;
use watchkeeperhq\watchkeeper\services\ReportEncoder;
use watchkeeperhq\watchkeeper\tests\Support\FakeAgentAdapter;
use watchkeeperhq\watchkeeper\tests\Support\FakePushStateWriter;
use watchkeeperhq\watchkeeper\tests\Support\FakeSite;
use watchkeeperhq\watchkeeper\tests\Support\FixedBodyEncoder;
use watchkeeperhq\watchkeeper\tests\Support\FixedClock;
use watchkeeperhq\watchkeeper\tests\Support\ReceivingDashboard;
use watchkeeperhq\watchkeeper\tests\Support\RecordingLog;
use watchkeeperhq\watchkeeper\tests\Support\RecordingTransport;
use watchkeeperhq\watchkeeper\tests\Support\SequenceRequestIds;

const PUSH_DASHBOARD_URL = 'https://Dashboard.Example.com:8443/base?token=query-secret#fragment';

const PUSH_USERINFO_URL = 'https://watch-user:watch-password@Dashboard.Example.com:8443/base?token=query-secret#fragment';

const PUSH_ENDPOINT = 'https://dashboard.example.com:8443/base/api/v1/reports';

class PushHarness
{
    public FakeSite $site;

    public FakeAgentAdapter $agent;

    public FixedClock $clock;

    public RecordingTransport $transport;

    public FakePushStateWriter $pushState;

    public RecordingLog $log;

    public KeyPair $keyPair;

    public ?ReportEncoder $encoder = null;

    public RequestIdGenerator $requestIds;

    public function __construct()
    {
        $this->site = FakeSite::fromFixture('healthy');
        $this->keyPair = KeyPair::fromSeed(str_repeat("\x04", SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $this->agent = new FakeAgentAdapter();
        $this->agent->dashboardUrl = PUSH_DASHBOARD_URL;
        $this->agent->privateKey = $this->keyPair->secretKeyBase64Url();
        $this->clock = $this->site->clock;
        $this->transport = new RecordingTransport();
        $this->pushState = new FakePushStateWriter();
        $this->log = new RecordingLog();
        $this->requestIds = new SequenceRequestIds();
    }

    public function push(): PushResult
    {
        return $this->client()->push();
    }

    public function client(): PushClient
    {
        return new PushClient(
            $this->agent,
            $this->encoder ?? new ReportEncoder($this->site->builder()),
            $this->clock,
            $this->requestIds,
            $this->transport,
            $this->pushState,
            $this->log,
        );
    }

    public function previewBody(): string
    {
        return (new Preview($this->agent, new ReportEncoder($this->site->builder())))->run()->lines[0];
    }

    public function dashboard(): ReceivingDashboard
    {
        return new ReceivingDashboard($this->keyPair, $this->clock);
    }

    /**
     * @return array{string, array<string, int|string>}
     */
    public function failureWarning(string $reason, ?int $status = null): array
    {
        $identifiers = ['keyId' => $this->keyPair->keyId()->value];

        return [$reason, $status === null ? $identifiers : [...$identifiers, 'status' => $status]];
    }

    public function everythingVisible(PushResult $result): string
    {
        return $result->line() . "\n" . json_encode($this->log->warnings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}

it('sends one signed POST of the preview body to the dashboard and records the attempt and success (CAP-2)', function() {
    $push = new PushHarness();

    $result = $push->push();

    expect($push->transport->requests)->toHaveCount(1);
    $request = $push->transport->requests[0];
    $verified = $push->dashboard()->verify('dashboard.example.com:8443', '/base/api/v1/reports', $request['headers'], $request['body']);

    expect($result->outcome)->toBe(PushOutcome::Sent)
        ->and($result->commandResult()->exitCode)->toBe(0)
        ->and($result->commandResult()->lines)->toBe(['Sent.'])
        ->and($request['url'])->toBe(PUSH_ENDPOINT)
        ->and($request['body'])->toBe($push->previewBody())
        ->and($request['timeout'])->toBe(10)
        ->and($request['headers']['Content-Type'])->toBe('application/json')
        ->and($request['headers'][Headers::VERSION])->toBe('1')
        ->and($verified->keyId->value)->toBe($push->keyPair->keyId()->value)
        ->and($verified->timestamp)->toBe($push->clock->now)
        ->and($push->pushState->attempts)->toBe([$push->clock->now])
        ->and($push->pushState->successes)->toBe([$push->clock->now])
        ->and($push->log->warnings)->toBe([])
    ;
});

it('signs the canonical host and path the dashboard will see', function(string $dashboardUrl, string $url, string $host, string $path) {
    $push = new PushHarness();
    $push->agent->dashboardUrl = $dashboardUrl;

    $push->push();
    $request = $push->transport->requests[0];

    expect($request['url'])->toBe($url)
        ->and($push->dashboard()->verify($host, $path, $request['headers'], $request['body'])->keyId->value)->toBe($push->keyPair->keyId()->value)
    ;
})->with(fn (): array => array_combine(
    array_column(endpointVectors()['valid'], 'name'),
    array_map(fn (array $vector): array => [$vector['baseUrl'], $vector['url'], $vector['host'], $vector['path']], endpointVectors()['valid']),
));

it('signs a request the dashboard rejects for any other host or path', function(string $host, string $path) {
    $push = new PushHarness();

    $push->push();
    $request = $push->transport->requests[0];

    try {
        $push->dashboard()->verify($host, $path, $request['headers'], $request['body']);
        $reason = null;
    } catch (RejectedRequest $rejected) {
        $reason = $rejected->reason;
    }

    expect($reason)->toBe(RejectionReason::BadSignature);
})->with([
    'port dropped' => ['dashboard.example.com', '/base/api/v1/reports'],
    'base path dropped' => ['dashboard.example.com:8443', '/api/v1/reports'],
]);

it('passes the configured timeout to the transport and to Craft\'s update check', function() {
    $push = new PushHarness();
    $push->agent->timeout = 3;

    $push->push();

    expect($push->transport->requests[0]['timeout'])->toBe(3)
        ->and($push->site->updates->checkTimeouts)->toBe([3])
    ;
});

it('records the attempt but not the success when the dashboard answers anything but 202', function(int $status, PushOutcome $outcome, string $line) {
    $push = new PushHarness();
    $push->transport->status = $status;

    $result = $push->push();

    expect($result->outcome)->toBe($outcome)
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($result->commandResult()->lines)->toBe([$line])
        ->and($push->transport->requests)->toHaveCount(1)
        ->and($push->pushState->attempts)->toBe([$push->clock->now])
        ->and($push->pushState->successes)->toBe([])
        ->and($push->log->warnings)->toBe([$push->failureWarning($outcome->value, $status)])
    ;
})->with([
    'unauthorised' => [401, PushOutcome::Rejected, 'Not delivered: the dashboard answered 401.'],
    'server error' => [500, PushOutcome::Rejected, 'Not delivered: the dashboard answered 500.'],
    'ok is not accepted' => [200, PushOutcome::Rejected, 'Not delivered: the dashboard answered 200.'],
    'no content is not accepted' => [204, PushOutcome::Rejected, 'Not delivered: the dashboard answered 204.'],
    'informational' => [100, PushOutcome::Rejected, 'Not delivered: the dashboard answered 100.'],
    'moved permanently' => [301, PushOutcome::Redirected, 'Not delivered: the dashboard answered 301 and redirects are not followed.'],
    'found' => [302, PushOutcome::Redirected, 'Not delivered: the dashboard answered 302 and redirects are not followed.'],
    'permanent redirect' => [308, PushOutcome::Redirected, 'Not delivered: the dashboard answered 308 and redirects are not followed.'],
    'multiple choices' => [300, PushOutcome::Redirected, 'Not delivered: the dashboard answered 300 and redirects are not followed.'],
    'last redirect code' => [399, PushOutcome::Redirected, 'Not delivered: the dashboard answered 399 and redirects are not followed.'],
    'first client error' => [400, PushOutcome::Rejected, 'Not delivered: the dashboard answered 400.'],
]);

it('records the attempt and logs once without exception text when the dashboard cannot be reached', function() {
    $push = new PushHarness();
    $push->transport->failing = true;

    $result = $push->push();

    expect($result->outcome)->toBe(PushOutcome::TransportFailed)
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($result->line())->toBe('Not delivered: the dashboard could not be reached.')
        ->and($push->pushState->attempts)->toBe([$push->clock->now])
        ->and($push->pushState->successes)->toBe([])
        ->and($push->log->warnings)->toBe([$push->failureWarning('transport_failed')])
        ->and($push->everythingVisible($result))->not->toContain('cURL')
    ;
});

it('sends nothing and logs one warning naming the setting when settings are missing or malformed', function(array $settings, array $identifiers, string $line, string $value) {
    $push = new PushHarness();

    foreach ($settings as $name => $setting) {
        $push->agent->{$name} = $setting;
    }

    $result = $push->push();

    expect($result->outcome)->toBe(PushOutcome::BadSettings)
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($result->line())->toBe($line)
        ->and($push->transport->requests)->toBe([])
        ->and($push->pushState->attempts)->toBe([])
        ->and($push->pushState->successes)->toBe([])
        ->and($push->log->warnings)->toBe([['bad_settings', $identifiers]])
    ;

    if ($value !== '') {
        expect($push->everythingVisible($result))->not->toContain($value);
    }
})->with([
    'no key' => [['privateKey' => null], ['privateKey' => 'not_configured'], 'Not sent: privateKey is not configured.', ''],
    'invalid key' => [['privateKey' => 'not-a-real-private-key'], ['privateKey' => 'invalid'], 'Not sent: privateKey is invalid.', 'not-a-real-private-key'],
    'http URL' => [['dashboardUrl' => 'http://plain.example.com/base-path'], ['dashboardUrl' => 'invalid'], 'Not sent: dashboardUrl is invalid.', 'plain.example.com'],
    'no URL' => [['dashboardUrl' => ''], ['dashboardUrl' => 'not_configured'], 'Not sent: dashboardUrl is not configured.', ''],
    'malformed timeout' => [['timeout' => 'forever'], ['timeout' => 'invalid'], 'Not sent: timeout is invalid.', 'forever'],
    'malformed interval' => [['pushInterval' => 5], ['pushInterval' => 'invalid'], 'Not sent: pushInterval is invalid.', ''],
    'malformed web trigger' => [['webTrigger' => 'sometimes'], ['webTrigger' => 'invalid'], 'Not sent: webTrigger is invalid.', 'sometimes'],
    'dot segment in the base path' => [['dashboardUrl' => 'https://dashboard.example.com/base/../other'], ['dashboardUrl' => 'invalid'], 'Not sent: dashboardUrl is invalid.', 'other'],
    'several' => [
        ['dashboardUrl' => null, 'privateKey' => 'short'],
        ['dashboardUrl' => 'not_configured', 'privateKey' => 'invalid'],
        'Not sent: dashboardUrl is not configured, privateKey is invalid.',
        'short',
    ],
]);

it('sends a body of exactly 256 KB and refuses a larger one without recording an attempt', function() {
    $atCap = new PushHarness();
    $atCap->encoder = new FixedBodyEncoder(str_repeat('a', 262144));
    $overCap = new PushHarness();
    $overCap->encoder = new FixedBodyEncoder(str_repeat('a', 262145));

    $sent = $atCap->push();
    $refused = $overCap->push();

    expect($sent->outcome)->toBe(PushOutcome::Sent)
        ->and(strlen($atCap->transport->requests[0]['body']))->toBe(262144)
        ->and($refused->outcome)->toBe(PushOutcome::BodyTooLarge)
        ->and($refused->commandResult()->exitCode)->toBe(1)
        ->and($refused->line())->toBe('Not sent: the report is over 256 KB.')
        ->and($overCap->transport->requests)->toBe([])
        ->and($overCap->pushState->attempts)->toBe([])
        ->and($overCap->log->warnings)->toBe([$overCap->failureWarning('body_too_large')])
        ->and(Transport::MAX_BODY_BYTES)->toBe(256 * 1024)
    ;
});

it('uses a fresh request ID for every push', function() {
    $push = new PushHarness();
    $push->requestIds = new RandomRequestIdGenerator();
    $client = $push->client();
    $dashboard = $push->dashboard();

    $client->push();
    $client->push();
    [$first, $second] = $push->transport->requests;

    expect($first['headers'][Headers::REQUEST_ID])->not->toBe($second['headers'][Headers::REQUEST_ID])
        ->and($dashboard->verify('dashboard.example.com:8443', '/base/api/v1/reports', $first['headers'], $first['body'])->requestId)->toBe($first['headers'][Headers::REQUEST_ID])
        ->and($dashboard->verify('dashboard.example.com:8443', '/base/api/v1/reports', $second['headers'], $second['body'])->requestId)->toBe($second['headers'][Headers::REQUEST_ID])
    ;
});

it('sends nothing when the report cannot be built', function(?string $throwing, string $version) {
    $push = new PushHarness();
    $push->agent->version = $version;
    $push->agent->throwing = $throwing === null ? [] : [$throwing];

    $result = $push->push();

    expect($result->outcome)->toBe(PushOutcome::ReportFailed)
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($result->line())->toBe('Not sent: the report cannot be built.')
        ->and($push->transport->requests)->toBe([])
        ->and($push->pushState->attempts)->toBe([])
        ->and($push->log->warnings)->toBe([$push->failureWarning('report_failed')])
    ;
})->with([
    'agent version the protocol rejects' => [null, 'not a version'],
    'version cannot be read' => ['version', '1.0.0'],
]);

it('sends nothing when the attempt cannot be recorded', function() {
    $push = new PushHarness();
    $push->pushState->throwing = ['recordAttempt'];

    $result = $push->push();

    expect($result->outcome)->toBe(PushOutcome::AttemptNotRecorded)
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($result->line())->toBe('Not sent: the push state cannot be saved.')
        ->and($push->transport->requests)->toBe([])
        ->and($push->log->warnings)->toBe([$push->failureWarning('attempt_not_recorded')])
    ;
});

it('reports a delivered push whose success cannot be recorded as a failure', function() {
    $push = new PushHarness();
    $push->pushState->throwing = ['recordSuccess'];

    $result = $push->push();

    expect($result->outcome)->toBe(PushOutcome::SuccessNotRecorded)
        ->and($result->statusCode)->toBe(202)
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($result->line())->toBe('Delivered, but the push state cannot be saved.')
        ->and($push->transport->requests)->toHaveCount(1)
        ->and($push->pushState->attempts)->toBe([$push->clock->now])
        ->and($push->log->warnings)->toBe([$push->failureWarning('success_not_recorded')])
    ;
});

it('catches every other failure inside the push path', function(string $failure) {
    $push = new PushHarness();

    if ($failure === 'settings') {
        $push->agent->throwing = ['settings'];
    } else {
        $push->requestIds = new SequenceRequestIds(8);
    }

    $result = $push->push();

    expect($result->outcome)->toBe(PushOutcome::Failed)
        ->and($result->commandResult()->exitCode)->toBe(1)
        ->and($result->line())->toBe('Not sent: the push failed.')
        ->and($push->transport->requests)->toBe([])
        ->and($push->pushState->attempts)->toBe([])
        ->and($push->log->warnings)->toBe([['push_failed', []]])
    ;
})->with(['settings', 'signing']);

it('still returns the result when the log cannot be written', function() {
    $push = new PushHarness();
    $push->transport->status = 401;
    $push->log->throwing = ['warning'];

    $result = $push->push();

    expect($result->outcome)->toBe(PushOutcome::Rejected)
        ->and($push->log->warnings)->toBe([$push->failureWarning('rejected', 401)])
    ;
});

it('never shows the key, the URL path or query, the body or exception text (CAP-2)', function(Closure $arrange) {
    $body = (new PushHarness())->previewBody();
    $push = new PushHarness();
    $arrange($push);

    $visible = $push->everythingVisible($push->push());

    foreach ([
        $push->keyPair->secretKeyBase64Url(),
        PUSH_DASHBOARD_URL,
        'user',
        'secret',
        'base',
        'api/v1/reports',
        'token',
        'query-secret',
        'fragment',
        'example.com',
        $body,
        substr($body, 0, 20),
        RecordingTransport::FAILURE_MESSAGE,
        'cURL',
        FakeAgentAdapter::FAILURE_MESSAGE,
        '/var/www',
    ] as $secret) {
        expect(str_contains($visible, $secret))->toBeFalse();
    }
})->with([
    'sent' => [fn (PushHarness $push) => null],
    'rejected' => [function(PushHarness $push) {
        $push->transport->status = 401;
    }],
    'unreachable' => [function(PushHarness $push) {
        $push->transport->failing = true;
    }],
    'report fails' => [function(PushHarness $push) {
        $push->agent->throwing = ['version'];
    }],
    'settings fail' => [function(PushHarness $push) {
        $push->agent->throwing = ['settings'];
    }],
    'state fails' => [function(PushHarness $push) {
        $push->pushState->throwing = ['recordAttempt'];
    }],
]);

it('refuses a dashboard URL with a user name and password without showing any part of it (CAP-2)', function() {
    $push = new PushHarness();
    $push->agent->dashboardUrl = PUSH_USERINFO_URL;

    $result = $push->push();
    $visible = $push->everythingVisible($result);

    expect($result->outcome)->toBe(PushOutcome::BadSettings)
        ->and($result->line())->toBe('Not sent: dashboardUrl is invalid.')
        ->and($push->log->warnings)->toBe([['bad_settings', ['dashboardUrl' => 'invalid']]])
        ->and($push->transport->requests)->toBe([])
        ->and($push->pushState->attempts)->toBe([])
    ;

    foreach ([PUSH_USERINFO_URL, 'watch-user', 'watch-password', 'example.com', '8443', 'base', 'token', 'query-secret', 'fragment'] as $part) {
        expect(str_contains($visible, $part))->toBeFalse();
    }
});
