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

4. Check the setup with `php craft watchkeeper/status`, then send a first report with `php craft watchkeeper/push --force`.

5. Push from cron:

    ```
    */15 * * * * php craft watchkeeper/push
    ```

    Cron runs every 15 minutes and the plugin sends only when a report is due (see [Scheduling](#scheduling)). Without cron, site traffic triggers the report instead.

## Settings

Settings come only from `config/watchkeeper.php` and environment variables. The plugin has no control panel settings screen, never saves its settings, and ignores plugin settings in project config or `config/app.php`.

| Key | Default | Meaning |
|---|---|---|
| `dashboardUrl` | none | The dashboard's base URL, such as `https://dashboard.example.com`. Must be `https` and printable ASCII, so give an international domain name in punycode. A user name or password (anything with `@` before the host) is refused, so never put credentials in the URL. Reports go to this URL with `/api/v1/reports` appended. The host must be letters, digits and hyphens in dot-separated labels, with no trailing dot, underscore or IPv6 address. A port must be 1 to 65535 without leading zeros. The path may contain only letters, digits, `-`, `.`, `_`, `~`, `/` and `%XX` escapes, with no `.` or `..` segments. These are the canonical endpoint rules of the Watchkeeper protocol, and a URL that breaks them is reported as invalid. |
| `privateKey` | `$WATCHKEEPER_PRIVATE_KEY` | The site's private signing key, base64url. Keep it in the environment, never in a file under version control. |
| `pushInterval` | `3600` | Seconds between reports, from 900 (15 minutes, the cron cadence below) to 86400. The dashboard rejects reports with a shorter interval. |
| `webTrigger` | `true` | Whether site traffic may queue a report when one is due. Set it to `false` when cron runs `watchkeeper/push` and you want no work at all in web requests. |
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
- `php craft watchkeeper/push` sends a report when one is due. It prints `Sent.` and exits 0 when the dashboard accepts the report, prints `Not sent: not due until <time>.` and exits 0 when no report is due, or prints one line giving the reason and exits 1. Add `--force` to send now, whether or not a report is due. See [Scheduling](#scheduling) and [Pushing a report](#pushing-a-report).
- `php craft watchkeeper/status` prints the transport, the dashboard host, the key fingerprint, the settings, whether warnings reach Craft's log, and the times of the last attempt and last success. It never prints the key, the URL path or query, or any environment value. A missing or malformed setting is shown as `not configured` or `invalid` with its name, for example a `pushInterval` below the minimum of 900 seconds.

Each command exits with a non-zero code when it fails.

## Scheduling

A report is due when `pushInterval` seconds have passed since the last attempt, or when no attempt has been made. Two things can send it, and they share the same check, lock and times in the Craft cache, so a site sends one report per interval however many of them run. That holds across servers only when they share one cache: Craft's default file cache is local to each server, so a site on several web servers with the default cache sends one report per server per interval. Point Craft's `cache` component at a shared store such as Redis or the database on such sites.

- **Cron.** `*/15 * * * * php craft watchkeeper/push` checks every 15 minutes and sends only when a report is due.
- **Site traffic.** When `webTrigger` is `true`, every web request checks whether a report is due, after its response has been sent, so the visitor never waits on it. The check costs one cache read when no report is due. When one is due and no push is running, it adds one job to Craft's queue; it never builds a report, sends anything or waits on the network, and a failure never reaches the visitor. The job sends the report in the same way as cron the next time Craft runs its queue: from a queue worker, `php craft queue/run`, a control panel visit, or a later request that queues a job of its own. Because the job is added after the response, Craft does not start a queue runner from that same page. Only one push job waits in the queue at a time, however long the queue goes unrun. When adding the job fails, the plugin tries again, and logs the failure, at most once per interval.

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
| `state_unavailable` | The push times or the lock could not be read or taken in the cache. Nothing was sent. |
| `state_not_recorded` | After a run, the failure count, the lock or the queued marker could not be updated in the cache. |
| `web_trigger_failed` | After a web response, the plugin could not check the schedule or queue the job. The visitor's request is not affected. A failed queue push is retried and logged at most once per interval. |

The time of the attempt is saved in the Craft cache when a run takes the lock, before the report is built, and the time of success when the dashboard answers `202`. `status` shows both.

Warnings are written to Craft's own log (`web.log`, `console.log` or `queue.log` in `storage/logs`, or the output stream when Craft logs to a stream) straight through Craft's log target, so they never carry the request context (`$_SERVER`, cookies, session) that Craft adds to warnings in web and queue requests. If the site replaces Craft's default log targets with its own, the plugin writes no warnings, because such a target could add that context unredacted; `status` then shows `Warnings: not logged`. Other warnings on the site still make Craft log the request context, with values redacted when their names contain words such as `key`, `password`, `secret` or `token`. `WATCHKEEPER_PRIVATE_KEY` is redacted this way; the dashboard URL variable is not, so keep secrets out of the URL's path and query.

When one of the values in a report cannot be read, it is sent as `null` and the report is still built. Each such failure is logged once as a warning in the `watchkeeper` category, naming only the report value, for example `reason=probe_failed probe=health.queueFailedJobs`. When the update check itself fails, `updates.checkSucceeded` is `null` and no update counts or packages are sent, so the dashboard never reads a failure as "no updates".

## Side effects

The plugin writes nothing of its own to files, the database or project config. Its only writes are its entries in the Craft cache (`watchkeeper.lastAttempt`, `watchkeeper.lastSuccess`, `watchkeeper.failures`, the lock `watchkeeper.lock` and the queued marker `watchkeeper.queued`), the job it adds to Craft's queue when site traffic triggers a report (one row in Craft's `queue` table, and Craft caching that table's schema), and the warnings it sends to Craft's log. It also takes Craft's mutex while claiming a run, which by default is a database lock that writes nothing. Building a report can cause these effects inside Craft:

- When Craft has no cached update information, Craft checks for updates. This sends the CMS licence key and the site's host to Craft's update server and may refresh Craft's licence data. When Craft's server issues a licence in its answer, Craft may write `config/license.key`, `.env` or project config. The plugin gives this check the `timeout` setting for connecting and for the whole request, so it cannot hang the report; a check that runs out of time counts as failed. It does this with a copy of Craft's API client that keeps any handler or middleware the site configured, and puts the original client back afterwards.
- Craft may refresh or clear its project config cache while checking for pending project config changes.

These limits are enforced by the test suite. A static test reads the plugin's source as PHP tokens and fails on shell and `eval` calls, backticks, `unserialize`, includes of computed paths, filesystem writes, Craft save, delete and set calls, project config writes, URL rules, control panel pages, web controllers and any dependency other than Craft, `ext-sodium` and the protocol package. A runtime test runs every command, the queued job and the web trigger in a fresh Craft process while recording HTTP requests, SQL statements, cache writes and file writes, and fails on anything not listed above. The report test fails on any key the protocol schema does not define.

PHP values in the report, such as the memory limit, are those of the PHP that builds it. When the report is built from cron, these are the command line values, which can differ from the web server's.

## Development

```sh
composer install
composer check
```

`composer check` runs the linter, static analysis, the tests with a coverage threshold, and `composer audit`. Run `composer lint`, `composer analyse`, `composer test` or `composer mutate` on their own while working.

## Licence

To be decided before the first public release.
