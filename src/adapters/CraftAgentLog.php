<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use craft\log\Dispatcher;
use craft\log\MonologTarget;

/**
 * Writes straight to the logger of Craft's enabled default log target. Craft adds the request context ($_SERVER and
 * friends) only when a target exports its buffered messages, so agent lines never carry or trigger that context.
 */
class CraftAgentLog implements AgentLog
{
    public const CATEGORY = 'watchkeeper';

    private const DEFAULT_TARGETS = [Dispatcher::TARGET_WEB, Dispatcher::TARGET_CONSOLE, Dispatcher::TARGET_QUEUE];

    public function warning(string $reason, array $identifiers = []): void
    {
        self::defaultTarget()?->getLogger()->warning(self::line($reason, $identifiers), ['category' => self::CATEGORY]);
    }

    public function writesWarnings(): bool
    {
        return self::defaultTarget() !== null;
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

    // A site that replaced Craft's targets may have one that attaches unredacted request context, so nothing is written there.
    private static function defaultTarget(): ?MonologTarget
    {
        $targets = CraftApplication::current()->getLog()->targets;

        foreach (self::DEFAULT_TARGETS as $name) {
            $target = $targets[$name] ?? null;

            if ($target instanceof MonologTarget && $target->getEnabled()) {
                return $target;
            }
        }

        return null;
    }
}
