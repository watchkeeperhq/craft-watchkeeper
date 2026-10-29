# craft-watchkeeper

Read-only Craft CMS plugin that reports update, licence and health status to Watchkeeper.

Part of [Watchkeeper](https://watchkeeperhq.com), which tells agencies which of their Craft CMS client sites need attention.

## Install

Craft 5 and PHP 8.2 or later with the `sodium` extension are required. Craft needs a working cache, because the plugin keeps its push times there and reads Craft's update and licence information from it. Without one, the update check is reported as unknown and plugins are listed with the licence status `unknown`.

1. Require the plugin and install it:

    ```sh
    composer require watchkeeperhq/craft-watchkeeper
    php craft plugin/install watchkeeper
    ```

2. Create the site's key pair:

    ```sh
    php craft watchkeeper/keygen
    ```

    It prints the private key once, on the `WATCHKEEPER_PRIVATE_KEY=` line. Run it in a terminal whose output is not logged or recorded, never in CI or a deployment log. Give the public key or its fingerprint to the dashboard.

3. Add the private key line and the dashboard URL to the site's environment, for example in `.env`:

    ```sh
    WATCHKEEPER_PRIVATE_KEY=...
    WATCHKEEPER_DASHBOARD_URL=https://dashboard.example.com
    ```

    and point the plugin at the URL in `config/watchkeeper.php` (see [Settings](#settings)).

4. Check the setup with `php craft watchkeeper/status`, then send a first report with `php craft watchkeeper/push`.

5. Push from cron:

    ```
    */15 * * * * php craft watchkeeper/push
    ```

## Settings

Settings come only from `config/watchkeeper.php` and environment variables. The plugin has no control panel settings screen, never saves its settings, and ignores plugin settings in project config or `config/app.php`.

| Key | Default | Meaning |
|---|---|---|
| `dashboardUrl` | none | The dashboard's base URL, such as `https://dashboard.example.com`. Must be `https` and printable ASCII, so give an international domain name in punycode. A user name or password (anything with `@` before the host) is refused, so never put credentials in the URL. Reports go to this URL with `/api/v1/reports` appended. The host must be letters, digits and hyphens in dot-separated labels, with no trailing dot, underscore or IPv6 address. A port must be 1 to 65535 without leading zeros. The path may contain only letters, digits, `-`, `.`, `_`, `~`, `/` and `%XX` escapes, with no `.` or `..` segments. These are the canonical endpoint rules of the Watchkeeper protocol, and a URL that breaks them is reported as invalid. |
| `privateKey` | `$WATCHKEEPER_PRIVATE_KEY` | The site's private signing key, base64url. Keep it in the environment, never in a file under version control. |
| `pushInterval` | `3600` | Seconds between reports, from 900 (15 minutes, the cron cadence below) to 86400. The dashboard rejects reports with a shorter interval. |
| `webTrigger` | `true` | Whether site traffic may trigger a report when cron has not. It takes effect from a later release; this release reads and checks it but never pushes from site traffic. |
| `timeout` | `10` | Seconds to wait for the dashboard, and for Craft's own update check while a report is built, from 1 to 60. |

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
- `php craft watchkeeper/push` sends a report now. It prints `Sent.` and exits 0 when the dashboard accepts the report, or prints one line giving the reason and exits 1. See [Pushing a report](#pushing-a-report).
- `php craft watchkeeper/status` prints the transport, the dashboard host, the key fingerprint, the settings, and the times of the last attempt and last success. It never prints the key, the URL path or query, or any environment value. A missing or malformed setting is shown as `not configured` or `invalid` with its name, for example a `pushInterval` below the minimum of 900 seconds.

Each command exits with a non-zero code when it fails.

## Pushing a report

`watchkeeper/push` builds the same body that `preview` prints, signs it with the site key and sends one `POST` to `<dashboardUrl>/api/v1/reports` with the Guzzle client bundled with Craft. The URL, the host and the path are derived by the protocol's canonical endpoint rules, so the request goes to exactly what is signed. The signature covers the dashboard host in lowercase (with the port when the URL gives one other than 443) and that path, with trailing slashes removed from the base path before `/api/v1/reports` is appended. A query string or fragment in `dashboardUrl` is not sent, and a URL with a user name or password is refused. Each push uses a new request ID.

- Only a `202` response counts as success. Any other status, a redirect, a timeout, or a TLS or DNS failure is a failure. Redirects are never followed and the response body is never read.
- The `timeout` setting limits both connecting and the whole request.
- The push ignores `config/guzzle.php`, so site HTTP client settings cannot turn off certificate checks, follow redirects, store cookies or trace the request. Only Craft's `httpProxy` general setting applies. Certificates are always verified.
- A report over 256 KB is not sent.
- When a setting is missing or malformed, nothing is sent and one warning naming the setting is logged.
- Each failure is logged once as a warning in the `watchkeeper` category, with a reason code and only the key fingerprint and the status code, for example `reason=rejected keyId=LlSGXeF_TbwKbCPnIfyKhg status=401` (an example key id, not a real one). The key, the URL path or query, the report body and error details are never logged or printed.

| Reason code | Meaning |
|---|---|
| `bad_settings` | A setting is missing or malformed. Nothing was sent. |
| `report_failed` | The report could not be built. Nothing was sent. |
| `body_too_large` | The report is over 256 KB. Nothing was sent. |
| `attempt_not_recorded` | The last attempt could not be saved in the cache. Nothing was sent. |
| `transport_failed` | The dashboard could not be reached in time (timeout, TLS or DNS failure). |
| `redirected` | The dashboard answered with a redirect, which is not followed. |
| `rejected` | The dashboard answered with a status other than `202`. |
| `success_not_recorded` | The dashboard accepted the report, but the last success could not be saved in the cache. |
| `push_failed` | Anything else went wrong before sending. Nothing was sent. |

When a request is sent, the time of the attempt is saved in the Craft cache, and the time of success when the dashboard answers `202`. `status` shows both. They are the only values the push writes.

When one of the values in a report cannot be read, it is sent as `null` and the report is still built. Each such failure is logged once as a warning in the `watchkeeper` category, naming only the report value, for example `reason=probe_failed probe=health.queueFailedJobs`. When the update check itself fails, `updates.checkSucceeded` is `null` and no update counts or packages are sent, so the dashboard never reads a failure as "no updates".

## Side effects

The plugin writes nothing of its own to files, the database or project config. Its only writes are the last attempt and last success times that `push` saves in the Craft cache, and the warnings it sends to Craft's log. Building a report can cause these effects inside Craft:

- When Craft has no cached update information, Craft checks for updates. This sends the CMS licence key and the site's host to Craft's update server and may refresh Craft's licence data. When Craft's server issues a licence in its answer, Craft may write `config/license.key`, `.env` or project config. The plugin gives this check the `timeout` setting for connecting and for the whole request, so it cannot hang the report; a check that runs out of time counts as failed. It does this with a copy of Craft's API client that keeps any handler or middleware the site configured, and puts the original client back afterwards.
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
