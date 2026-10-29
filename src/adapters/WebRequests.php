<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

use Closure;
use yii\web\Response;

class WebRequests
{
    /**
     * Runs the web trigger once the response has been sent, so the visitor never waits on it.
     *
     * @return (Closure(): void)|null the registered handler, or null in a console request
     */
    public static function fireWebTriggerAfterEach(): ?Closure
    {
        $app = CraftApplication::current();
        $response = $app->getResponse();

        if ($app->getRequest()->getIsConsoleRequest() || ! $response instanceof Response) {
            return null;
        }

        $handler = static function(): void {
            RuntimePush::webTrigger()->fire();
        };
        $response->on(Response::EVENT_AFTER_SEND, $handler);

        return $handler;
    }
}
