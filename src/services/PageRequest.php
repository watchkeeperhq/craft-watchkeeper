<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

/**
 * Which part of the settings page to show, from its query string. Plain navigation only: it changes nothing, and any
 * value it does not know is ignored.
 */
class PageRequest
{
    public const STATUS = 'status';

    public const PREVIEW = 'preview';

    public const SCHEDULE = 'schedule';

    public const SENT = 'sent';

    public const REPLACE_KEY = 'replace-key';

    public const LAST_STEP = 4;

    public function __construct(
        public readonly ?int $step = null,
        public readonly ?string $tab = null,
        public readonly ?string $view = null,
    ) {
    }

    public static function fromQuery(mixed $step, mixed $tab, mixed $view): self
    {
        $step = is_string($step) && preg_match('/^[1-9]$/D', $step) === 1 && (int) $step <= self::LAST_STEP ? (int) $step : null;

        return new self(
            $step,
            in_array($tab, [self::STATUS, self::PREVIEW, self::SCHEDULE], true) ? $tab : null,
            in_array($view, [self::SENT, self::REPLACE_KEY], true) ? $view : null,
        );
    }
}
