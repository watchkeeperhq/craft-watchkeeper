<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use Craft;
use craft\log\MessageProcessor;
use craft\log\MonologTarget;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\LogLevel;
use yii\log\Target;

/**
 * Replaces Craft's log targets with Craft's own MonologTarget writing to memory, configured like Craft's default
 * web, console or queue target, plus a target that sees every message dispatched through Craft's logger.
 */
class CapturedLog
{
    public readonly TestHandler $handler;

    public readonly MemoryLogTarget $dispatched;

    /** @var array<array-key, Target> */
    private array $previousTargets;

    public function __construct(string $name = 'console', bool $logContext = false)
    {
        Craft::getLogger()->flush(true);
        $this->handler = new TestHandler();
        $this->dispatched = new MemoryLogTarget();
        $handler = $this->handler;
        $log = self::app()->getLog();
        $this->previousTargets = $log->targets;
        $log->targets = [
            $name => new MonologTarget([
                'name' => $name,
                'logContext' => $logContext,
                'level' => LogLevel::WARNING,
                'logger' => fn (): Logger => (new Logger($name))
                    ->pushHandler($handler)
                    ->pushProcessor(new PsrLogMessageProcessor())
                    ->pushProcessor(new MessageProcessor()),
            ]),
            'memory' => $this->dispatched,
        ];
    }

    public function restore(): void
    {
        Craft::getLogger()->flush(true);
        self::app()->getLog()->targets = $this->previousTargets;
    }

    /**
     * @return list<string>
     */
    public function agentLines(): array
    {
        Craft::getLogger()->flush(true);

        return array_values(array_map(
            fn (LogRecord $record): string => strtolower($record->level->getName()) . ' watchkeeper ' . $record->message,
            array_filter($this->handler->getRecords(), fn (LogRecord $record): bool => ($record->extra['yii_category'] ?? null) === 'watchkeeper'),
        ));
    }

    private static function app(): \craft\console\Application
    {
        return Craft::$app instanceof \craft\console\Application ? Craft::$app : throw new \RuntimeException('Craft is not booted as a console application.');
    }

    public function everything(): string
    {
        Craft::getLogger()->flush(true);
        $lines = array_map(
            fn (LogRecord $record): string => (string) json_encode([$record->message, $record->context, $record->extra], JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            $this->handler->getRecords(),
        );

        foreach ($this->dispatched->lines as $line) {
            $lines[] = "{$line['level']} {$line['category']} {$line['text']}";
        }

        return implode("\n", $lines);
    }
}
