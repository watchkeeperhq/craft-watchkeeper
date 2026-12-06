<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Psr\Clock\ClockInterface;
use Throwable;
use watchkeeperhq\protocol\contracts\RequestIdGenerator;
use watchkeeperhq\protocol\envelope\Endpoint;
use watchkeeperhq\protocol\envelope\Signer;
use watchkeeperhq\protocol\envelope\Timing;
use watchkeeperhq\protocol\envelope\Transport;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\AgentAdapter;
use watchkeeperhq\watchkeeper\adapters\AgentLog;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\TransportResponse;

class PushClient
{
    public function __construct(
        private readonly AgentAdapter $agent,
        private readonly ReportEncoder $encoder,
        private readonly ClockInterface $clock,
        private readonly RequestIdGenerator $requestIds,
        private readonly HttpTransport $transport,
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
            $response = $this->transport->post($endpoint->url(), [...$headers, 'Content-Type' => Transport::CONTENT_TYPE], $body, $timeout);
        } catch (Throwable) {
            return $this->fail(new PushResult(PushOutcome::TransportFailed), $keyId);
        }

        $status = $response->statusCode;

        if ($status === Transport::ACCEPTED_STATUS) {
            return new PushResult(PushOutcome::Sent, $status, report: $body);
        }

        $clockOffset = $this->clockOffset($response);

        if ($clockOffset !== null) {
            return $this->fail(new PushResult(PushOutcome::ClockSkew, $status, clockOffset: $clockOffset), [...$keyId, 'status' => $status, 'clockOffset' => $clockOffset]);
        }

        $outcome = $status >= 300 && $status < 400 ? PushOutcome::Redirected : PushOutcome::Rejected;

        return $this->fail(new PushResult($outcome, $status), [...$keyId, 'status' => $status]);
    }

    // The dashboard answers a bodyless 401 for an unknown key and for a skewed clock alike, so only its Date header tells them apart.
    private function clockOffset(TransportResponse $response): ?int
    {
        if ($response->statusCode !== 401 || $response->serverTime === null) {
            return null;
        }

        $offset = $this->clock->now()->getTimestamp() - $response->serverTime;

        return abs($offset) > Timing::SKEW_SECONDS ? $offset : null;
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
