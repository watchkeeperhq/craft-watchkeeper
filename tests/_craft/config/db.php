<?php

declare(strict_types=1);

return [
    'dsn' => sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        getenv('DB_HOST') ?: '127.0.0.1',
        getenv('DB_PORT') ?: '5432',
        getenv('DB_DATABASE') ?: 'watchkeeper_agent_test',
    ),
    'user' => 'watchkeeper',
    'password' => 'watchkeeper',
];
