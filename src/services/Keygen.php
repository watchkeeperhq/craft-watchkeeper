<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use watchkeeperhq\protocol\keys\KeyPair;

class Keygen
{
    public const ENV_VARIABLE = 'WATCHKEEPER_PRIVATE_KEY';

    public function run(?string $configuredKey, bool $force): CommandResult
    {
        $keyIsConfigured = $configuredKey !== null && $configuredKey !== '';

        if ($keyIsConfigured && ! $force) {
            return new CommandResult(1, [
                sprintf('%s is already set. Nothing was generated. Run with --force to generate a new key.', self::ENV_VARIABLE),
            ]);
        }

        $keyPair = KeyPair::generate();

        $lines = [
            'Add this line to the site environment:',
            self::envLine(self::ENV_VARIABLE, $keyPair),
            'Paste this public key into the dashboard:',
            $keyPair->publicKeyBase64Url(),
            'Fingerprint:',
            $keyPair->keyId()->value,
        ];

        if ($keyIsConfigured) {
            $lines[] = sprintf('The existing %s is unchanged.', self::ENV_VARIABLE);
        }

        return new CommandResult(0, $lines);
    }

    public static function envLine(string $variable, KeyPair $keyPair): string
    {
        return "{$variable}={$keyPair->secretKeyBase64Url()}";
    }
}
