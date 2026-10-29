<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

class ConfigFile
{
    /**
     * @return array<array-key, mixed>
     */
    public static function settings(string $handle): array
    {
        $config = CraftApplication::current()->getConfig()->getConfigFromFile($handle);

        return is_array($config) ? $config : [];
    }
}
