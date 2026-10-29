<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

trait CapturesOutput
{
    public string $output = '';

    public function stdout($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }

    public function stderr($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }
}
