<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use Stringable;

/**
 * A line of control panel copy with its placeholders apart, so the page can translate the text and then fill in names.
 */
class Message implements Stringable
{
    /**
     * @param array<string, int|string> $params
     */
    public function __construct(
        public readonly string $text,
        public readonly array $params = [],
    ) {
    }

    public function __toString(): string
    {
        $replacements = [];

        foreach ($this->params as $name => $value) {
            $replacements['{' . $name . '}'] = (string) $value;
        }

        return strtr($this->text, $replacements);
    }
}
