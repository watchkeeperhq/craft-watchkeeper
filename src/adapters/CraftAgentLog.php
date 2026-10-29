<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use Craft;

class CraftAgentLog implements AgentLog
{
    public const CATEGORY = 'watchkeeper';

    public function warning(string $reason, array $identifiers = []): void
    {
        Craft::warning(self::line($reason, $identifiers), self::CATEGORY);
    }

    /**
     * @param array<string, int|string> $identifiers
     */
    public static function line(string $reason, array $identifiers): string
    {
        $fields = ["reason={$reason}"];

        foreach ($identifiers as $name => $value) {
            $fields[] = "{$name}={$value}";
        }

        return implode(' ', $fields);
    }
}
