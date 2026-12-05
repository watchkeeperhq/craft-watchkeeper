<?php

declare(strict_types=1);

// Craft before 5.12 does not create the resource folder itself, so the lowest supported Craft needs it to exist.
$resourceBasePath = sys_get_temp_dir() . '/watchkeeper-agent-test-cpresources';

if (! is_dir($resourceBasePath)) {
    mkdir($resourceBasePath, 0775, true);
}

return [
    'securityKey' => 'watchkeeper-test-security-key',
    'resourceBasePath' => $resourceBasePath,
];
