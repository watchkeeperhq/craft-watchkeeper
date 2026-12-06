<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\adapters;

interface OnboardingSources
{
    /**
     * The settings as Craft holds them, before environment references are resolved.
     *
     * @return array<string, bool|float|int|string|null>
     */
    public function rawSettings(): array;

    /**
     * @return list<string>
     */
    public function overriddenSettings(): array;

    /**
     * Messages from a save Craft just refused, by setting.
     *
     * @return array<string, list<string>>
     */
    public function errorsFromLastSave(): array;

    /**
     * @return list<string>
     */
    public function environmentVariableNames(): array;

    public function siteName(): ?string;

    public function siteBaseUrl(): ?string;

    public function sendCooldownStartedAt(): ?int;
}
