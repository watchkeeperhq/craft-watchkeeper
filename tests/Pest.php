<?php

declare(strict_types=1);

/**
 * @return array{type: string, require: array<string, string>, extra: array{handle: string}}
 */
function manifest(): array
{
    /** @var array{type: string, require: array<string, string>, extra: array{handle: string}} */
    return json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
}
