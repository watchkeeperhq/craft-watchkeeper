<?php

declare(strict_types=1);

use craft\helpers\App;
use craft\services\ProjectConfig;

$database = getenv('DB_DATABASE') ?: 'watchkeeper_agent_test';

if (preg_match('/^[a-z0-9_]{1,58}_test$/', $database) !== 1) {
    throw new RuntimeException('DB_DATABASE must be lowercase letters, digits and underscores, ending in _test.');
}

return [
    'components' => [
        // Each test database keeps its own project config, so runs against different databases never rewrite each other's YAML.
        'projectConfig' => function() use ($database): ProjectConfig {
            $config = App::projectConfigConfig();

            return new ProjectConfig([
                'readOnly' => $config['readOnly'],
                'writeYamlAutomatically' => $config['writeYamlAutomatically'],
                'folderName' => "project/{$database}",
            ]);
        },
    ],
];
