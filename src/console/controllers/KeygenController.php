<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\console\controllers;

use craft\console\Controller;
use watchkeeperhq\watchkeeper\services\Keygen;

class KeygenController extends Controller
{
    public bool $force = false;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'force'];
    }

    public function actionIndex(): int
    {
        $raw = $_SERVER[Keygen::ENV_VARIABLE] ?? getenv(Keygen::ENV_VARIABLE);

        $result = (new Keygen())->run(is_string($raw) ? $raw : null, $this->force);

        foreach ($result->lines as $line) {
            $this->stdout($line . PHP_EOL);
        }

        return $result->exitCode;
    }
}
