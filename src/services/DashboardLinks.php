<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\services;

use SensitiveParameter;
use Throwable;
use watchkeeperhq\protocol\envelope\Endpoint;
use watchkeeperhq\protocol\envelope\Transport;

/**
 * Links into the dashboard, built from its canonical base address only, so no query or fragment of the setting is shown.
 */
class DashboardLinks
{
    public function __construct(
        private readonly string $base,
    ) {
    }

    public static function for(#[SensitiveParameter] string|SettingProblem $dashboardUrl): ?self
    {
        if ($dashboardUrl instanceof SettingProblem) {
            return null;
        }

        try {
            $endpoint = Endpoint::fromBaseUrl($dashboardUrl);
        } catch (Throwable) {
            return null;
        }

        return new self('https://' . $endpoint->host . substr($endpoint->path, 0, -strlen(Transport::ENDPOINT_PATH)));
    }

    public function home(): string
    {
        return "{$this->base}/";
    }

    public function sites(): string
    {
        return "{$this->base}/sites";
    }

    // The dashboard's Add site form fills itself from these and saves nothing until the person confirms.
    public function addSite(string $name, string $baseUrl, ?string $environment, string $publicKey): string
    {
        $query = array_filter(
            ['name' => $name, 'base_url' => $baseUrl, 'environment' => $environment, 'public_key' => $publicKey],
            fn (?string $value): bool => $value !== null && $value !== '',
        );

        return "{$this->base}/sites/create?" . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
