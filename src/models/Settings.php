<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\models;

use craft\base\Model;

class Settings extends Model
{
    public ?string $dashboardUrl = null;

    public ?string $privateKey = '$WATCHKEEPER_PRIVATE_KEY';

    public float|int|string|null $pushInterval = 3600;

    public bool|int|string|null $webTrigger = true;

    public float|int|string|null $timeout = 10;
}
