# 1. Settings come only from the config file and environment

Accepted, October 2026.

## Context

A Craft plugin's settings normally live in project config, can be edited in the control panel, and can also be set through `pluginConfigs` in `config/app.php`. The agent's settings include the site's private signing key and the dashboard URL. Project config is usually committed to version control and copied between environments, so a key saved there would leak and would sign reports from the wrong site. The agent also promises to write nothing to project config.

## Decision

Settings are read only from the defaults, `config/watchkeeper.php` and environment variables.

- `Plugin::createSettingsModel()` fills the settings model from the defaults and the config file only.
- `Plugin::setSettings()` ignores whatever Craft passes in, so project config and `pluginConfigs` have no effect.
- `Plugin::beforeSaveSettings()` returns `false`, so the settings are never saved.
- There is no control panel settings page (`hasCpSettings` is forbidden by the architecture test).
- `privateKey` defaults to `$WATCHKEEPER_PRIVATE_KEY`, so the key normally never appears in a file at all.

## Consequences

- A site is configured by deploying a config file and environment values, never through the control panel.
- Plugin settings left in project config by an earlier install are ignored rather than used.
- `status` is the only way to see the effective settings, and it never prints the key, the URL path or query, or any environment value.
