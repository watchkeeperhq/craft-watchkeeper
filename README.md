# craft-watchkeeper

Read-only Craft CMS plugin that reports update, licence and health status to Watchkeeper.

Part of [Watchkeeper](https://watchkeeperhq.com), which tells agencies which of their Craft CMS client sites need attention. The plugin builds a short status report about the site, signs it with the site's own key and sends it to your Watchkeeper dashboard on a schedule. It changes nothing on the site, has no control panel screens and accepts no incoming requests.

## Requirements

- Craft CMS 5.
- PHP 8.2 or later, with the `sodium` extension. Check both the command line PHP and the web server's PHP, since they can differ: `php -m | grep sodium`.
- A working Craft cache. The plugin keeps its push times and its lock there, and reads Craft's update and licence information from it. Without one, the update check is reported as unknown and plugins are listed with the licence status `unknown`.
- A shared cache when the site runs on more than one server. Craft's default file cache is local to each server, so each server keeps its own schedule and sends its own report each interval. Point Craft's `cache` component at a shared store such as Redis or the database to send one report per interval.
- A server clock within 300 seconds of real time (see [Server clock](#server-clock)).
- Outbound HTTPS from the server to your dashboard.
- Cron, or a running Craft queue if you rely on site traffic instead (see [Scheduling](#scheduling)).

## Install

### 1. Give Composer access to the repositories

Until the first release is published, the plugin and the protocol package it depends on are installed from private GitHub repositories. Composer needs a GitHub token that can read both: a fine-grained personal access token with read-only access to the contents of `watchkeeperhq/craft-watchkeeper` and `watchkeeperhq/watchkeeper-protocol` is enough.

```sh
composer config --global github-oauth.github.com <token>
```

On a deployment server or in a build pipeline, give the token through the `COMPOSER_AUTH` environment variable instead, for example `COMPOSER_AUTH='{"github-oauth":{"github.com":"<token>"}}'`. Never commit an `auth.json` that holds the token.

### 2. Require the plugin

From the Craft project's root:

```sh
composer config repositories.craft-watchkeeper vcs https://github.com/watchkeeperhq/craft-watchkeeper.git
composer config repositories.watchkeeper-protocol vcs https://github.com/watchkeeperhq/watchkeeper-protocol.git
composer require watchkeeperhq/craft-watchkeeper:dev-main "watchkeeperhq/watchkeeper-protocol:^0.1@dev"
```

This adds both repositories to the project's `composer.json`:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/watchkeeperhq/craft-watchkeeper.git"
    },
    {
        "type": "vcs",
        "url": "https://github.com/watchkeeperhq/watchkeeper-protocol.git"
    }
]
```

The protocol package is required by name as well, because it has no stable release yet and Composer accepts a development version only when the project itself asks for one.

### 3. Install the plugin in Craft

```sh
php craft plugin/install watchkeeper
```

The plugin has no database tables or migrations.

### 4. Create the site's key

```sh
php craft watchkeeper/keygen
```

It prints three things:

```
Add this line to the site environment:
WATCHKEEPER_PRIVATE_KEY=<private key>
Paste this public key into the dashboard:
<public key>
Fingerprint:
<key id>
```

The private key is printed once and stored nowhere. Run the command in a terminal whose output is not logged or recorded, never in CI, a deployment script or a shared shell session, and do not paste the private key anywhere except the site's environment. Each site needs its own key.

Add the site in your Watchkeeper dashboard with the public key. The fingerprint is the key id, which `status` and the plugin's log lines use to name the key.

`keygen` refuses when `WATCHKEEPER_PRIVATE_KEY` is already set, prints `WATCHKEEPER_PRIVATE_KEY is already set. Nothing was generated. Run with --force to generate a new key.` and exits 1. With `--force` it prints a new key and leaves the existing value unchanged; replace it yourself and give the dashboard the new public key.

### 5. Set the environment values

Add the private key line and your dashboard's URL to the site's environment, for example in `.env`:

```sh
WATCHKEEPER_PRIVATE_KEY=<private key>
WATCHKEEPER_DASHBOARD_URL=https://dashboard.example.com
```

`.env` must stay out of version control.

### 6. Create `config/watchkeeper.php`

The plugin reads the private key from `WATCHKEEPER_PRIVATE_KEY` by default, but the dashboard URL has no default. Create `config/watchkeeper.php`:

```php
<?php

return [
    'dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL',
];
```

See [Settings](#settings) for the other keys.

### 7. Check the setup

```sh
php craft watchkeeper/status
```

```
Transport: push
Dashboard host: dashboard.example.com
Key fingerprint: LlSGXeF_TbwKbCPnIfyKhg
Push interval: 3600 seconds
Web trigger: on
Timeout: 10 seconds
Warnings: logged
Last attempt: never
Last success: never
```

The key fingerprint above is an example, not a real key. The fingerprint must match the one the dashboard shows for the site. A setting that is missing or malformed shows as `not configured` or `invalid` with its name, for example `Dashboard host: not configured (dashboardUrl)`. Fix every such line before going on.

To see exactly what the site will send, run:

```sh
php craft watchkeeper/preview
```

It prints the report as JSON and sends nothing. Then send the first report:

```sh
php craft watchkeeper/push --force
```

It prints `Sent.` when the dashboard accepts the report. Anything else is one line giving the reason; see [Troubleshooting](#troubleshooting).

### 8. Add the cron line

```
*/15 * * * * cd /path/to/project && php craft watchkeeper/push > /dev/null
```

Replace `/path/to/project` with the Craft project's root. Cron runs every 15 minutes and the plugin sends only when a report is due, so most runs print `Not sent: not due until <time>.` and exit 0. Redirecting the output keeps cron from mailing that line; failures are still logged (see [Logging](#logging)). Without cron, site traffic triggers the report instead (see [Scheduling](#scheduling)).

## Server clock

Every report is signed with the server's current time, and the dashboard rejects a report whose time is more than 300 seconds from its own clock. Keep the server clock synchronised with NTP (for example `chrony` or `systemd-timesyncd`; `timedatectl` shows `System clock synchronized: yes` when it is). A server whose clock drifts gets `rejected status=401` on every push, so the dashboard receives no reports from it.

## Settings

Settings come only from `config/watchkeeper.php` and environment variables. The plugin has no control panel settings screen, never saves its settings, and ignores plugin settings in project config or `config/app.php`.

| Key | Default | Meaning |
|---|---|---|
| `dashboardUrl` | none | The dashboard's base URL, such as `https://dashboard.example.com`. Must be `https` and printable ASCII, so give an international domain name in punycode. A user name or password (anything with `@` before the host) is refused, so never put credentials in the URL. Reports go to this URL with `/api/v1/reports` appended. The host must be letters, digits and hyphens in dot-separated labels, with no trailing dot, underscore or IPv6 address. A port must be 1 to 65535 without leading zeros. The path may contain only letters, digits, `-`, `.`, `_`, `~`, `/` and `%XX` escapes, with no `.` or `..` segments. These are the canonical endpoint rules of the Watchkeeper protocol, and a URL that breaks them is reported as invalid. |
| `privateKey` | `$WATCHKEEPER_PRIVATE_KEY` | The site's private signing key, base64url. Keep it in the environment, never in a file under version control. |
| `pushInterval` | `3600` | Seconds between reports, from 900 (15 minutes, the cron cadence) to 86400. The dashboard rejects reports with a shorter interval. |
| `webTrigger` | `true` | Whether site traffic may queue a report when one is due. Set it to `false` when cron runs `watchkeeper/push` and you want no work at all in web requests. |
| `timeout` | `10` | Seconds to wait for the dashboard, and for Craft's own update check while a report is built, from 1 to 60. |

Any value can be an environment reference such as `'$WATCHKEEPER_DASHBOARD_URL'` or `'${WATCHKEEPER_DASHBOARD_URL}'`. Numbers must be whole numbers; a number given as a string or environment value must be digits only. `webTrigger` accepts `true`, `false`, `1`, `0`, `on`, `off`, `yes` and `no`. An empty or unset value for `pushInterval`, `webTrigger` or `timeout` falls back to the default.

Environment variables used by the plugin:

| Variable | Used by |
|---|---|
| `WATCHKEEPER_PRIVATE_KEY` | The default for `privateKey`; also what `keygen` checks before creating a key. |
| `WATCHKEEPER_DASHBOARD_URL` | Only when `config/watchkeeper.php` refers to it, as in the example. Any name works. |

## Commands

- `php craft watchkeeper/keygen [--force]` creates a key pair and prints the environment line, the public key and its fingerprint. It refuses to run when `WATCHKEEPER_PRIVATE_KEY` is already set, unless you add `--force`. It writes nothing.
- `php craft watchkeeper/preview` prints the exact report a push would send. It sends nothing and needs no key or dashboard URL. It prints `Cannot build the report: pushInterval is invalid.` and exits 1 when `pushInterval` is malformed, because a report needs it.
- `php craft watchkeeper/push [--force]` sends a report when one is due. It prints `Sent.` and exits 0 when the dashboard accepts the report, prints `Not sent: not due until <time>.` and exits 0 when no report is due, or prints one line giving the reason and exits 1. Add `--force` to send now, whether or not a report is due. See [Scheduling](#scheduling) and [Pushing a report](#pushing-a-report).
- `php craft watchkeeper/status` prints the transport, the dashboard host, the key fingerprint, the settings, whether warnings reach Craft's log, and the times of the last attempt and last success in UTC. It never prints the key, the URL path or query, or any environment value. A missing or malformed setting is shown as `not configured` or `invalid` with its name, for example a `pushInterval` below the minimum of 900 seconds.

Each command exits with a non-zero code when it fails.

## Scheduling

A report is due when `pushInterval` seconds have passed since the last attempt, or when no attempt has been made. Two things can send it, and they share the same check, lock and times in the Craft cache, so a site sends one report per interval however many of them run. That holds across servers only when they share one cache (see [Requirements](#requirements)).

- Cron: `php craft watchkeeper/push` every 15 minutes checks whether a report is due and sends only when it is.
- Site traffic: when `webTrigger` is `true`, every web request checks whether a report is due, after its response has been sent, so the visitor never waits on it. The check costs one cache read when no report is due. When one is due and no push is running, it adds one job, `Sending a Watchkeeper report`, to Craft's queue; it never builds a report, sends anything or waits on the network, and a failure never reaches the visitor. The job sends the report in the same way as cron the next time Craft runs its queue: from a queue worker, `php craft queue/run`, a control panel visit, or a later request that queues a job of its own. Because the job is added after the response, Craft does not start a queue runner from that same page. Only one push job waits in the queue at a time, however long the queue goes unrun. When adding the job fails, the plugin tries again, and logs the failure, at most once per interval.

Before building a report, a run takes a lock in the Craft cache and saves the time of the attempt. The lock expires after twice the `timeout` plus 60 seconds, so a run that crashed cannot block reports for long. Taking and releasing the lock happen inside Craft's own `mutex` component (by default a database lock, which writes nothing), because Craft's default file cache cannot add an entry atomically on its own. If the site's `mutex` component does not lock across processes (Craft's `NullMutex`, or a replacement that only locks within one process), only the cache's own add guards the lock, which is atomic on caches such as Redis or Memcached but not on the file cache. A run that finds no report due, or finds another run holding the lock, stops there: it builds no report and does not start Craft's update check.

After a failed run (any run that took the lock and did not end with `Sent.`, including missing settings), the plugin backs off. The first retry waits the normal interval; each further failure doubles the wait, up to 24 hours. With the default interval the waits are 1, 2, 4, 8 and 16 hours, then 24 hours. One success returns to the normal interval. Each attempt is signed with a new request ID. After fixing a problem, run `php craft watchkeeper/push --force` to send at once instead of waiting.

`--force` skips the due check and the back-off, but still takes the lock, so it never runs alongside another push. When another push holds the lock it prints `Not sent: another push is running.` and exits 1.

## Pushing a report

`watchkeeper/push` builds the same body that `preview` prints, signs it with the site key and sends one `POST` to `<dashboardUrl>/api/v1/reports` with the Guzzle client bundled with Craft. The URL, the host and the path are derived by the protocol's canonical endpoint rules, so the request goes to exactly what is signed. The signature covers the dashboard host in lowercase (with the port when the URL gives one other than 443) and that path, with trailing slashes removed from the base path before `/api/v1/reports` is appended. A query string or fragment in `dashboardUrl` is not sent, and a URL with a user name or password is refused. Each push uses a new request ID.

- Only a `202` response counts as success. Any other status, a redirect, a timeout, or a TLS or DNS failure is a failure. Redirects are never followed and the response body is never read.
- The `timeout` setting limits both connecting and the whole request.
- The push ignores `config/guzzle.php`, so site HTTP client settings cannot turn off certificate checks, follow redirects, store cookies or trace the request. Only Craft's `httpProxy` general setting applies. Certificates are always verified.
- A report over 256 KB is not sent.
- When a setting is missing or malformed, nothing is sent and one warning naming the setting is logged.

PHP values in the report, such as the memory limit, are those of the PHP that builds it. When the report is built from cron, these are the command line values, which can differ from the web server's.

## Logging

Each failure is logged once as a warning in the `watchkeeper` category, as one line of a reason code and identifiers, for example `reason=rejected keyId=LlSGXeF_TbwKbCPnIfyKhg status=401` (an example key id, not a real one). A settings problem names the setting, for example `reason=bad_settings dashboardUrl=not_configured`. The key, the URL path or query, the report body and error details are never logged or printed.

Warnings are written to Craft's own log (`web.log`, `console.log` or `queue.log` in `storage/logs`, or the output stream when Craft logs to a stream) straight through Craft's log target, so they never carry the request context (`$_SERVER`, cookies, session) that Craft adds to warnings in web and queue requests. If the site replaces Craft's default log targets with its own, the plugin writes no warnings, because such a target could add that context unredacted; `status` then shows `Warnings: not logged`. Other warnings on the site still make Craft log the request context, with values redacted when their names contain words such as `key`, `password`, `secret` or `token`. `WATCHKEEPER_PRIVATE_KEY` is redacted this way; the dashboard URL variable is not, so keep secrets out of the URL's path and query.

When one of the values in a report cannot be read, it is sent as `null` and the report is still built. Each such failure is logged once as `reason=probe_failed probe=<value>`, naming only the report value, for example `probe=health.queueFailedJobs`. When Craft's update check fails or runs out of time, `updates.checkSucceeded` is `false`; when the update information cannot be read at all, it is `null`. Either way no update counts or packages are sent, so the dashboard never reads a failure as "no updates".

## Troubleshooting

Run `php craft watchkeeper/status` first, then find the reason code in Craft's log (search for `watchkeeper`).

| Reason code | Line printed by `push` | What to check |
|---|---|---|
| `bad_settings` | `Not sent: <setting> is not configured.` or `... is invalid.` | The named setting. `status` shows which. Nothing was sent. |
| `rejected` | `Not delivered: the dashboard answered <status>.` | For `401`: the server clock (see [Server clock](#server-clock)); that the site exists in the dashboard and its key is not revoked; that the fingerprint in `status` matches the dashboard's; that `dashboardUrl` is the dashboard's own base URL, since the signature covers its host and path. The dashboard gives the same `401` for every reason and logs the reason on its side. Other statuses come from the dashboard or a proxy in front of it. |
| `redirected` | `Not delivered: the dashboard answered <status> and redirects are not followed.` | `dashboardUrl` points at an old address or a host that redirects. Use the final https URL. |
| `transport_failed` | `Not delivered: the dashboard could not be reached.` | DNS, firewall rules for outbound HTTPS, the TLS certificate (it is always verified), `httpProxy`, and whether `timeout` is long enough. |
| `report_failed` | `Not sent: the report cannot be built.` | Run `preview` to see whether the report builds. Nothing was sent. |
| `body_too_large` | `Not sent: the report is over 256 KB.` | Run `preview` and check its size. Nothing was sent. |
| `attempt_not_recorded` | `Not sent: the push state cannot be saved.` | Craft's cache: it must accept writes. Nothing was sent. |
| `state_unavailable` | `Not sent: the push state cannot be read.` | Craft's cache and Craft's `mutex` component. Nothing was sent. |
| `success_not_recorded` | `Delivered, but the push state cannot be saved.` | Craft's cache. The dashboard has the report, but `status` may show an older last success and the back-off may not reset. |
| `state_not_recorded` | the line for the run's own outcome | Craft's cache and `mutex`: after a run, the failure count, the lock or the queued marker could not be updated. |
| `push_failed` | `Not sent: the push failed.` | The plugin is installed and enabled, and its settings can be read. Nothing was sent. |
| `web_trigger_failed` | none (logged only) | Craft's cache and queue. The visitor's request is not affected. Logged at most once per interval for a failed queue push. |
| `probe_failed` | none (logged only) | One report value could not be read and was sent as `null`. The `probe` names it. |

Other lines `push` can print, which are not logged:

- `Not sent: not due until <time>.` (exit 0): no report is due yet. Add `--force` to send now.
- `Not sent: another push is running.` (exit 1): another run holds the lock. It expires after twice the `timeout` plus 60 seconds.

`status` shows `Warnings: not logged` when the site has replaced Craft's default log targets; see [Logging](#logging). `status` prints `Cannot read the status.` and `preview` prints `Cannot build the report.` when the plugin cannot read its settings or Craft's state.

## Side effects

The plugin writes nothing of its own to files, the database or project config. Its only writes are its entries in the Craft cache (`watchkeeper.lastAttempt`, `watchkeeper.lastSuccess`, `watchkeeper.failures`, the lock `watchkeeper.lock` and the queued marker `watchkeeper.queued`), the job it adds to Craft's queue when site traffic triggers a report (one row in Craft's `queue` table, and Craft caching that table's schema), and the warnings it sends to Craft's log. It also takes Craft's mutex while claiming a run, which by default is a database lock that writes nothing. Building a report can cause these effects inside Craft:

- When Craft has no cached update information, Craft checks for updates. This sends the CMS licence key and the site's host to Craft's update server and may refresh Craft's licence data. When Craft's server issues a licence in its answer, Craft may write `config/license.key`, `.env` or project config. The plugin gives this check the `timeout` setting for connecting and for the whole request, so it cannot hang the report; a check that runs out of time counts as failed. It does this with a copy of Craft's API client that keeps any handler or middleware the site configured, and puts the original client back afterwards.
- Craft may refresh or clear its project config cache while checking for pending project config changes.

## Security model

- The plugin runs no shell commands or `eval`, calls no `unserialize`, and writes no files, database rows, settings or project config beyond the side effects listed above. It never installs updates.
- It registers no URL rules, control panel pages or web controllers, so it adds no endpoint to the site.
- Its only outbound request is the signed `POST` to `dashboardUrl`, over HTTPS with the certificate verified. It acts on nothing in the response except the status code.
- The report holds only the fields the protocol schema defines: versions, flags, counts, licence statuses and update information. It never contains entries, assets, users, email addresses, file paths, environment values, licence keys or project config. Run `preview` to see every byte that is sent.
- The private key stays on the site and the dashboard stores only the public key. The key is never printed after `keygen`, logged, saved by the plugin or sent.
- The plugin requires only Craft, `ext-sodium` and the protocol package, which itself requires only PHP extensions.

The test suite enforces these limits. A static test reads the plugin's source as PHP tokens and fails on shell and `eval` calls, backticks, `unserialize`, includes of computed paths, filesystem writes, Craft save, delete and set calls, project config writes, URL rules, control panel pages, web controllers and any dependency other than Craft, `ext-sodium` and the protocol package. A runtime test runs every command, the queued job and the web trigger in a fresh Craft process while recording HTTP requests, SQL statements, cache writes and file writes, and fails on anything not listed above. The report test fails on any key the protocol schema does not define. The reasons behind these choices are recorded in [docs/decisions](docs/decisions/README.md).

## Uninstall

1. Remove the cron line.
2. Uninstall the plugin in Craft:

    ```sh
    php craft plugin/uninstall watchkeeper
    ```

3. If Craft's queue holds a waiting `Sending a Watchkeeper report` job, run the queue once with `php craft queue/run` before removing the package. With the plugin uninstalled the job sends nothing and ends.
4. Remove the packages and their repositories:

    ```sh
    composer remove watchkeeperhq/craft-watchkeeper watchkeeperhq/watchkeeper-protocol
    composer config --unset repositories.craft-watchkeeper
    composer config --unset repositories.watchkeeper-protocol
    ```

5. Delete `config/watchkeeper.php` and the `WATCHKEEPER_PRIVATE_KEY` and `WATCHKEEPER_DASHBOARD_URL` lines from the environment.
6. Revoke the site's key in the dashboard.

The plugin's cache entries stay until Craft's data cache is cleared, for example with `php craft clear-caches/data`. They are harmless if left.

## Development

```sh
composer install
composer check
```

`composer check` runs the linter, static analysis, the tests with a coverage threshold, and `composer audit`. Run `composer lint`, `composer analyse`, `composer test` or `composer mutate` on their own while working. The integration tests need Postgres; see `.github/workflows/ci.yml` for the settings CI uses.

## Licence

MIT, copyright Mike Stephens. See [LICENSE](LICENSE).

The licence covers the code. It gives no right to use the Watchkeeper name or logo, which identify the project and its maintainers. A fork published under another name must use its own.
