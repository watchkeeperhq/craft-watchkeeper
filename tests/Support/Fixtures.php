<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use RuntimeException;

class Fixtures
{
    private const DIRECTORY = __DIR__ . '/../../vendor/watchkeeperhq/watchkeeper-protocol/fixtures/craft5';

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(fn (string $path): string => basename($path, '.json'), glob(self::DIRECTORY . '/*.json') ?: []);
    }

    /**
     * @return array<mixed>
     */
    public static function report(string $name): array
    {
        $body = file_get_contents(self::DIRECTORY . "/{$name}.json");
        $report = json_decode($body === false ? '' : $body, true, 16, JSON_THROW_ON_ERROR);

        if (! is_array($report) || array_is_list($report)) {
            throw new RuntimeException("Fixture {$name} is not a report.");
        }

        return $report;
    }

    /**
     * @param array<mixed> $report
     */
    public static function get(array $report, string $path): mixed
    {
        $value = $report;

        foreach (explode('.', $path) as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }

    /**
     * @param array<mixed> $report
     * @return array<mixed>
     */
    public static function with(array $report, string $path, mixed $value): array
    {
        [$key, $rest] = array_pad(explode('.', $path, 2), 2, null);

        if ($rest === null) {
            return [...$report, $key => $value];
        }

        $child = $report[$key] ?? null;

        return [...$report, $key => self::with(is_array($child) ? $child : throw new RuntimeException("No section for {$path}."), $rest, $value)];
    }
}
