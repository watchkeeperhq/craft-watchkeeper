# craft-watchkeeper

Read-only Craft CMS plugin that reports update, licence and health status to Watchkeeper.

Part of [Watchkeeper](https://watchkeeperhq.com), which tells agencies which of their Craft CMS client sites need attention.

## Settings

Settings come only from `config/watchkeeper.php` and environment variables. The plugin has no control panel settings screen, never saves its settings, and ignores plugin settings in project config or `config/app.php`.

| Key | Default | Meaning |
|---|---|---|
| `dashboardUrl` | none | The dashboard's ingest URL. Must be `https`. Give an international domain name in punycode. |
| `privateKey` | `$WATCHKEEPER_PRIVATE_KEY` | The site's private signing key, base64url. Keep it in the environment, never in a file under version control. |
| `pushInterval` | `3600` | Seconds between reports, from 60 to 86400. |
| `webTrigger` | `true` | Whether site traffic may trigger a report when cron has not. |
| `timeout` | `10` | Seconds to wait for the dashboard, from 1 to 60. |

Any value can be an environment reference such as `'$WATCHKEEPER_DASHBOARD_URL'` or `'${WATCHKEEPER_DASHBOARD_URL}'`. Numbers must be whole numbers.

```php
<?php

return [
    'dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL',
];
```

## Commands

- `php craft watchkeeper/keygen` creates a key pair and prints the environment line, the public key and its fingerprint. It refuses to run when `WATCHKEEPER_PRIVATE_KEY` is already set, unless you add `--force`. It writes nothing.
- `php craft watchkeeper/preview` prints the exact report a push would send. It sends nothing and needs no key or dashboard URL.
- `php craft watchkeeper/status` prints the transport, the dashboard host, the key fingerprint, the settings, and the times of the last attempt and last success. It never prints the key, the URL path or query, or any environment value. A missing or malformed setting is shown as `not configured` or `invalid` with its name.

Each command exits with a non-zero code when it fails.

## Side effects

The plugin writes nothing of its own to files, the database or project config. Building a report can cause these effects inside Craft:

- When Craft's cached update information is empty, Craft checks for updates. This sends the CMS licence key and the site's host to Craft's update server and may refresh Craft's licence data.
- Craft may refresh or clear its project config cache while checking for pending project config changes.

PHP values in the report, such as the memory limit, are those of the PHP that builds it. When the report is built from cron, these are the command line values, which can differ from the web server's.

## Development

```sh
composer install
composer check
```

`composer check` runs the linter, static analysis, the tests with a coverage threshold, and `composer audit`. Run `composer lint`, `composer analyse`, `composer test` or `composer mutate` on their own while working.

## Licence

To be decided before the first public release.
