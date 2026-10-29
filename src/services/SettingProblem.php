<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

enum SettingProblem: string
{
    case Missing = 'not configured';
    case Invalid = 'invalid';
}
