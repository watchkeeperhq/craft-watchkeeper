<?php

declare(strict_types=1);

use craft\helpers\App;
use craft\web\Request;

return [
    'components' => [
        // The cold web-request test runs under the CLI SAPI, which Yii would otherwise treat as a console request.
        'request' => function(): Request {
            $config = [];

            foreach (App::webRequestConfig() as $name => $value) {
                if (is_string($name) && $name !== 'class') {
                    $config[$name] = $value;
                }
            }

            $request = new Request($config);
            $request->csrfCookie = Craft::cookieConfig([], $request);
            $request->setIsConsoleRequest(false);

            return $request;
        },
    ],
];
