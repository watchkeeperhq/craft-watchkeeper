<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use watchkeeperhq\protocol\Keys\KeyPair;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\controllers\OnboardingController;

class TestOnboardingController extends OnboardingController
{
    public ?HttpTransport $transportUnderTest = null;

    /** @var (\Closure(string): void)|null */
    public ?\Closure $whileHoldingKey = null;

    /** @var (\Closure(): KeyPair)|null */
    public ?\Closure $keyPairUnderTest = null;

    protected function transport(): HttpTransport
    {
        return $this->transportUnderTest ?? parent::transport();
    }

    protected function generateKeyPair(): KeyPair
    {
        return $this->keyPairUnderTest === null ? parent::generateKeyPair() : ($this->keyPairUnderTest)();
    }

    protected function keyBody(KeyPair $keyPair, string $variable): array
    {
        $body = parent::keyBody($keyPair, $variable);

        if ($this->whileHoldingKey !== null) {
            ($this->whileHoldingKey)($body['privateKey']);
        }

        return $body;
    }
}
