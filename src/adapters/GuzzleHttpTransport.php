<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

class GuzzleHttpTransport implements HttpTransport
{
    // RFC 9110's preferred date format, always in GMT.
    private const HTTP_DATE = '!D, d M Y H:i:s \G\M\T';

    public function post(#[SensitiveParameter] string $url, array $headers, string $body, int $timeoutSeconds): TransportResponse
    {
        $response = $this->client()
            ->request('POST', $url, [
                RequestOptions::HEADERS => $headers,
                RequestOptions::BODY => $body,
                RequestOptions::CONNECT_TIMEOUT => $timeoutSeconds,
                RequestOptions::TIMEOUT => $timeoutSeconds,
                RequestOptions::SINK => $this->discardingSink(),
            ])
        ;

        return new TransportResponse($response->getStatusCode(), self::serverTime($response));
    }

    public static function serverTime(ResponseInterface $response): ?int
    {
        $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE, $response->getHeaderLine('Date'), new DateTimeZone('UTC'));

        return $date === false ? null : $date->getTimestamp();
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
