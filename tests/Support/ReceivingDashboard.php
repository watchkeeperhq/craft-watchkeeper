<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use Psr\Clock\ClockInterface;
use watchkeeperhq\protocol\contracts\RequestIdStore;
use watchkeeperhq\protocol\keys\SiteKey;
use watchkeeperhq\protocol\contracts\SiteKeyLookup;
use watchkeeperhq\protocol\envelope\Verifier;
use watchkeeperhq\protocol\envelope\VerifiedRequest;
use watchkeeperhq\protocol\keys\KeyId;
use watchkeeperhq\protocol\keys\KeyPair;
use watchkeeperhq\protocol\keys\SignatureAlgorithm;

class ReceivingDashboard implements SiteKeyLookup, RequestIdStore
{
    /** @var array<string, true> */
    private array $seen = [];

    public function __construct(
        private readonly KeyPair $siteKey,
        private readonly ClockInterface $clock,
    ) {
    }

    public function find(KeyId $keyId): ?SiteKey
    {
        return $keyId->value === $this->siteKey->keyId()->value ? new SiteKey($this->siteKey->publicKey(), false, SignatureAlgorithm::Ed25519) : null;
    }

    public function remember(KeyId $keyId, string $requestId, int $ttlSeconds): bool
    {
        if (isset($this->seen[$requestId])) {
            return false;
        }

        $this->seen[$requestId] = true;

        return true;
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    public function verify(string $host, string $path, array $headers, string $body): VerifiedRequest
    {
        return (new Verifier($this, $this, $this->clock))->verify('POST', $host, $path, $headers, $body);
    }
}
