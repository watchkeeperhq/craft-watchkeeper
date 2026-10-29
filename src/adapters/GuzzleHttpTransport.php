<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use SensitiveParameter;

class GuzzleHttpTransport implements HttpTransport
{
    public function post(#[SensitiveParameter] string $url, array $headers, string $body, int $timeoutSeconds): int
    {
        return $this->client()
            ->request('POST', $url, [
                RequestOptions::HEADERS => $headers,
                RequestOptions::BODY => $body,
                RequestOptions::CONNECT_TIMEOUT => $timeoutSeconds,
                RequestOptions::TIMEOUT => $timeoutSeconds,
                RequestOptions::SINK => $this->discardingSink(),
            ])
            ->getStatusCode()
        ;
    }

    // Not Craft::createGuzzleClient(): config/guzzle.php could weaken TLS, follow redirects, store cookies or trace signed requests.
    private function client(): Client
    {
        $options = [
            'handler' => HandlerStack::create(),
            RequestOptions::VERIFY => true,
            RequestOptions::COOKIES => false,
            RequestOptions::DEBUG => false,
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::DECODE_CONTENT => false,
        ];
        $proxy = CraftApplication::current()->getConfig()->getGeneral()->httpProxy;

        if ($proxy !== null && $proxy !== '') {
            $options[RequestOptions::PROXY] = $proxy;
        }

        return new Client($options);
    }

    // The agent acts on nothing the dashboard returns, so the response body is dropped as it arrives.
    private function discardingSink(): FnStream
    {
        return FnStream::decorate(Utils::streamFor(''), [
            'write' => static fn (string $data): int => strlen($data),
        ]);
    }
}
