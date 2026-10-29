<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use Craft;
use RuntimeException;

class CraftComponents
{
    /** @var array<string, object|null> */
    private static array $saved = [];

    /**
     * @param list<string> $ids
     */
    public static function save(array $ids): void
    {
        foreach ($ids as $id) {
            self::$saved[$id] = self::app()->get($id);
        }
    }

    public static function saved(string $id): ?object
    {
        return self::$saved[$id] ?? null;
    }

    public static function restore(): void
    {
        foreach (self::$saved as $id => $component) {
            self::app()->set($id, $component);
        }

        self::$saved = [];
    }

    private static function app(): \craft\console\Application
    {
        $app = Craft::$app;

        return $app instanceof \craft\console\Application ? $app : throw new RuntimeException('Craft is not booted as a console application.');
    }
}
