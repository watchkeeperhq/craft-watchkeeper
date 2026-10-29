<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Throwable;
use watchkeeperhq\protocol\Contracts\Clock;
use watchkeeperhq\protocol\Contracts\RequestIdGenerator;
use watchkeeperhq\protocol\Envelope\Endpoint;
use watchkeeperhq\protocol\Envelope\Signer;
use watchkeeperhq\protocol\Envelope\Transport;
use watchkeeperhq\protocol\Keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\AgentAdapter;
use watchkeeperhq\watchkeeper\adapters\AgentLog;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\PushStateWriter;

class PushClient
{
    public function __construct(
        private readonly AgentAdapter $agent,
        private readonly ReportEncoder $encoder,
        private readonly Clock $clock,
        private readonly RequestIdGenerator $requestIds,
        private readonly HttpTransport $transport,
        private readonly PushStateWriter $pushState,
        private readonly AgentLog $log,
    ) {
    }

    public function push(): PushResult
    {
        try {
            return $this->attempt();
        } catch (Throwable) {
            return $this->fail(new PushResult(PushOutcome::Failed));
        }
    }

    private function attempt(): PushResult
    {
        $settings = AgentSettings::from($this->agent->settings());
        $problems = $settings->problems();
        $dashboardUrl = $settings->dashboardUrl;
        $keyPair = $settings->keyPair;
        $pushInterval = $settings->pushInterval;
        $timeout = $settings->timeout;

        if ($problems !== [] || ! is_string($dashboardUrl) || ! $keyPair instanceof KeyPair || ! is_int($pushInterval) || ! is_int($timeout)) {
            return $this->refuse($problems);
        }

        $keyId = ['keyId' => $keyPair->keyId()->value];

        try {
            $body = $this->encoder->encode($pushInterval, $this->agent->version(), $timeout);
        } catch (Throwable) {
            return $this->fail(new PushResult(PushOutcome::ReportFailed), $keyId);
        }

        if (strlen($body) > Transport::MAX_BODY_BYTES) {
            return $this->fail(new PushResult(PushOutcome::BodyTooLarge), $keyId);
        }

        $endpoint = Endpoint::fromBaseUrl($dashboardUrl);
        $headers = (new Signer($keyPair, $this->clock, $this->requestIds))->sign(Transport::METHOD, $endpoint->host, $endpoint->path, $body);

        try {
            $this->pushState->recordAttempt($this->clock->now());
        } catch (Throwable) {
            return $this->fail(new PushResult(PushOutcome::AttemptNotRecorded), $keyId);
        }

        try {
            $status = $this->transport->post($endpoint->url(), [...$headers, 'Content-Type' => Transport::CONTENT_TYPE], $body, $timeout);
        } catch (Throwable) {
            return $this->fail(new PushResult(PushOutcome::TransportFailed), $keyId);
        }

        if ($status !== Transport::ACCEPTED_STATUS) {
            $outcome = $status >= 300 && $status < 400 ? PushOutcome::Redirected : PushOutcome::Rejected;

            return $this->fail(new PushResult($outcome, $status), [...$keyId, 'status' => $status]);
        }

        try {
            $this->pushState->recordSuccess($this->clock->now());
        } catch (Throwable) {
            return $this->fail(new PushResult(PushOutcome::SuccessNotRecorded, $status), $keyId);
        }

        return new PushResult(PushOutcome::Sent, $status);
    }

    /**
     * @param array<string, SettingProblem> $problems
     */
    private function refuse(array $problems): PushResult
    {
        $identifiers = [];

        foreach ($problems as $name => $problem) {
            $identifiers[$name] = str_replace(' ', '_', $problem->value);
        }

        return $this->fail(new PushResult(PushOutcome::BadSettings, problems: $problems), $identifiers);
    }

    /**
     * @param array<string, int|string> $identifiers
     */
    private function fail(PushResult $result, array $identifiers = []): PushResult
    {
        try {
            $this->log->warning($result->outcome->value, $identifiers);
        } catch (Throwable) {
            // A log that cannot be written must not turn a reported failure into an escaping exception.
        }

        return $result;
    }
}
