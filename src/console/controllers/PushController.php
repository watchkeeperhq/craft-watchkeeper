<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\console\controllers;

use craft\console\Controller;
use watchkeeperhq\watchkeeper\adapters\GuzzleHttpTransport;
use watchkeeperhq\watchkeeper\adapters\HttpTransport;
use watchkeeperhq\watchkeeper\adapters\RuntimePush;

class PushController extends Controller
{
    public bool $force = false;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'force'];
    }

    public function actionIndex(): int
    {
        $result = RuntimePush::scheduler($this->transport())->run($this->force)->commandResult();

        foreach ($result->lines as $line) {
            $this->stdout($line . PHP_EOL);
        }

        return $result->exitCode;
    }

    protected function transport(): HttpTransport
    {
        return new GuzzleHttpTransport();
    }
}
