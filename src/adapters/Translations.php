<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use Craft;
use watchkeeperhq\watchkeeper\services\Message;

class Translations
{
    public const CATEGORY = 'watchkeeper';

    /**
     * @param array<string, int|string> $params
     */
    public static function t(string $text, array $params = []): string
    {
        return Craft::t(self::CATEGORY, $text, $params);
    }

    public static function message(Message $message): string
    {
        return self::t($message->text, $message->params);
    }
}
