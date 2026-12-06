# craft-watchkeeper

Read-only Craft CMS plugin that reports update, licence and health status to Watchkeeper.

Part of [Watchkeeper](https://watchkeeperhq.com), which tells agencies which of their Craft CMS client sites need attention. The plugin builds a short status report about the site, signs it with the site's own key and sends it to your Watchkeeper dashboard on a schedule. You set it up from its settings page in the Craft control panel. It changes nothing on the site, and nothing outside the control panel can reach it.

## Requirements

- Craft CMS 5.10 or later.
- PHP 8.2 or later, with the `sodium` extension. Check both the command line PHP and the web server's PHP, since they can differ: `php -m | grep sodium`.
- A working Craft cache. The plugin keeps its push times and its lock there, and reads Craft's update and licence information from it. Without one, the update check is reported as unknown and plugins are listed with the licence status `unknown`.
- A shared cache when the site runs on more than one server. Craft's default file cache is local to each server, so each server keeps its own schedule and sends its own report each interval. Point Craft's `cache` component at a shared store such as Redis or the database to send one report per interval.
- A server clock within 300 seconds of real time (see [Server clock](#server-clock)).
- Outbound HTTPS from the server to your dashboard.
- Cron, or a running Craft queue if you rely on site traffic instead (see [Scheduling](#scheduling)).

## Install

### 1. Require the plugin

From the Craft project's root:

```sh
composer require watchkeeperhq/craft-watchkeeper
```

Composer also installs the protocol package the plugin depends on, `watchkeeperhq/watchkeeper-protocol`.

### 2. Install the plugin in Craft

```sh
php craft plugin/install watchkeeper
```

Or install it from Settings, Plugins in the control panel. The plugin has no database tables or migrations.

### 3. Set it up in the control panel

As an admin, open Settings, Plugins, Watchkeeper. Until the site is set up, the page is a four-step wizard, one step at a time. Each step that has settings saves them when you choose Save and continue.

1. **Dashboard.** Choose Watchkeeper Cloud (`https://app.watchkeeperhq.com`) or Self-hosted. Self-hosted shows the Dashboard URL field: enter your dashboard's https address, such as `https://dashboard.example.com`, or an environment variable that holds it, such as `$WATCHKEEPER_DASHBOARD_URL`; the field suggests the names of the site's environment variables. Watchkeeper Cloud is the default only where Craft's environment is `production` (see [`dashboardUrl`](#settings)); elsewhere, saving the choice sets it.
2. **Site key.** Generate key creates the site's key pair and shows only the private key, once, with the suggested variable name `WATCHKEEPER_PRIVATE_KEY`. The plugin stores none of it; reload the page and the key is gone. Add it to `.env` or your host's environment settings, then choose the variable that holds it from the menu, which lists environment variable names only, so a key can never be typed into it. Check again saves the choice and checks the variable. On most hosts a new variable only takes effect after PHP restarts or the site is redeployed. Save and continue is available once the variable holds a valid key.
3. **Add to dashboard.** The page shows the primary site's name, base URL, environment, public key and fingerprint, each with a copy button, and a link that opens the dashboard's Add site form with those values filled in (`<dashboardUrl>/sites/create?name=…&base_url=…&environment=…&public_key=…`). The dashboard saves nothing until you confirm there.
4. **Test.** Send test report sends one report now with the saved settings, in the same way as `php craft watchkeeper/push --force`, and shows `Connected.` or the reason it was not sent.

Once set up, or once the site has reported, the page has three tabs:

- **Status**: whether the site is reporting normally, with the last and next report, the key fingerprint and variable, whether warnings reach Craft's log, and the last 10 attempts with their outcome. When something is wrong it names the reason and the fix: the dashboard does not recognise the key (`401`), the server clock is more than 5 minutes out, the dashboard cannot be reached, or set-up is incomplete. Send report now sends one report at once, at most once a minute. Replace key guides a key change without a gap in reports, and Run set-up again reopens the wizard.
- **Report preview**: what stands out in the report the site will send next, in neutral words, and what is all clear. The dashboard decides the findings; this is a guide. A link opens the exact report beside the list of what never leaves the site.
- **Schedule**: how often to send a report, whether site traffic may send it, and how long to wait for the dashboard, with the cron line for sites that use cron instead.

The fingerprint must match the one the dashboard shows for the site. Each site needs its own key.

Where `allowAdminChanges` is `false`, the wizard and the Schedule tab show the effective settings and the `config/watchkeeper.php` lines or environment variables that change them. Generate key, Check again, the test and Send report now still work there.

An admin can also add the Watchkeeper widget to Craft's dashboard. It shows the reporting status and what stood out in the last report the dashboard accepted, read from the plugin's own cache; it sends no request of its own.

Then add the cron line (see [step 5](#5-add-the-cron-line)).

### 4. Or set it up from the command line

Everything the wizard does is also available from the console and `config/watchkeeper.php`, for sites that keep their settings in code or where admin changes are turned off.

Create the site's key:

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

The private key is printed once and stored nowhere. Run the command in a terminal whose output is not logged or recorded, never in CI, a deployment script or a shared shell session, and do not paste the private key anywhere except the site's environment.

`keygen` always prints and checks `WATCHKEEPER_PRIVATE_KEY`, whatever variable `privateKey` names; Generate key in the control panel uses the variable `privateKey` names. `keygen` refuses when `WATCHKEEPER_PRIVATE_KEY` is already set, prints `WATCHKEEPER_PRIVATE_KEY is already set. Nothing was generated. Run with --force to generate a new key.` and exits 1. With `--force` it prints a new key and leaves the existing value unchanged; replace it yourself and give the dashboard the new public key.

Add the private key line and your dashboard's URL to the site's environment, for example in `.env`, which must stay out of version control:

```sh
WATCHKEEPER_PRIVATE_KEY=<private key>
WATCHKEEPER_DASHBOARD_URL=https://dashboard.example.com
```

Then create `config/watchkeeper.php`:

```php
<?php

return [
    'dashboardUrl' => '$WATCHKEEPER_DASHBOARD_URL',
];
```

See [Settings](#settings) for the other keys. Check the setup:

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

The key fingerprint above is an example, not a real key. A setting that is missing or malformed shows as `not configured` or `invalid` with its name, for example `Dashboard host: not configured (dashboardUrl)`. Fix every such line before going on.

To see exactly what the site will send, run `php craft watchkeeper/preview`. It prints the report as JSON and sends nothing. Then send the first report with `php craft watchkeeper/push --force`. It prints `Sent.` when the dashboard accepts the report. Anything else is one line giving the reason; see [Troubleshooting](#troubleshooting).

### 5. Add the cron line

```
*/15 * * * * cd /path/to/project && php craft watchkeeper/push > /dev/null
```

Replace `/path/to/project` with the Craft project's root. Cron runs every 15 minutes and the plugin sends only when a report is due, so most runs print `Not sent: not due until <time>.` and exit 0. Redirecting the output keeps cron from mailing that line; failures are still logged (see [Logging](#logging)). Without cron, site traffic triggers the report instead (see [Scheduling](#scheduling)).

## Server clock

Every report is signed with the server's current time, and the dashboard rejects a report whose time is more than 300 seconds from its own clock. Keep the server clock synchronised with NTP (for example `chrony` or `systemd-timesyncd`; `timedatectl` shows `System clock synchronized: yes` when it is). A server whose clock drifts gets `clock_skew status=401` on every push, so the dashboard receives no reports from it; the Status tab says the server clock is out.

## Settings

Settings are Craft's standard plugin settings. An admin saves them on the plugin's settings page, and Craft's own plugin-settings save stores them in project config. `config/watchkeeper.php`, and the plugin's `settings` in `config/app.php`, override them, as for any Craft plugin: a setting they give is shown disabled on the settings page, without its value and with a note that it is set in a config file, and a save never copies it into project config. The Status tab still shows the dashboard host, as `status` does.

Values you enter are checked when you save, with the same rules the console applies, and a refused save says what to fix. A setting that names an environment variable is saved whatever the variable holds on the server you save from, since each environment sets its own; the page and `status` report a variable that is unset or holds an invalid value.

When `allowAdminChanges` is `false`, the settings page is read-only and shows how to set each value in `config/watchkeeper.php` or through environment variables instead. Generate key, Test connection, Send report now, the status and the preview still work for admins there.

A step of the wizard posts only its own fields; the plugin saves every setting that a config file does not override each time, so a step never clears another.

| Key | Default | Meaning |
|---|---|---|
| `dashboardUrl` | Watchkeeper Cloud in production, otherwise none | When no value is saved and no config file gives one, `https://app.watchkeeperhq.com` where Craft's environment is `production` (also `prod` or `live`), and not configured anywhere else. A value from `config/watchkeeper.php` or `config/app.php` always wins, even an empty one, so a config file that reads the URL from an unset variable keeps the site from reporting. Because project config and keys are often copied between environments, leave the private key variable unset on development and staging copies that should not report, or give them their own key and dashboard URL. Otherwise, the dashboard's base URL, such as `https://dashboard.example.com`. Must be `https` and printable ASCII, so give an international domain name in punycode. A user name or password (anything with `@` before the host) is refused, so never put credentials in the URL. Reports go to this URL with `/api/v1/reports` appended. The host must be letters, digits and hyphens in dot-separated labels, with no trailing dot, underscore or IPv6 address. A port must be 1 to 65535 without leading zeros. The path may contain only letters, digits, `-`, `.`, `_`, `~`, `/` and `%XX` escapes, with no `.` or `..` segments. These are the canonical endpoint rules of the Watchkeeper protocol, and a URL that breaks them is reported as invalid. |
| `privateKey` | `$WATCHKEEPER_PRIVATE_KEY` | The name of the environment variable that holds the site's private signing key, written as `$NAME`. It must be an environment variable reference from every source: the settings page, `config/watchkeeper.php` and project config. A literal key is refused when you save, and from any other source it makes `status` show `invalid (privateKey)` and `push` and Test connection refuse with `bad_settings`, without ever showing or logging it. So a private key never reaches project config, a config file or version control. |
| `pushInterval` | `3600` | Seconds between reports, from 900 (15 minutes, the cron cadence) to 86400. The dashboard rejects reports with a shorter interval. |
| `webTrigger` | `true` | Whether site traffic may queue a report when one is due. Set it to `false` when cron runs `watchkeeper/push` and you want no work at all in web requests. |
| `timeout` | `10` | Seconds to wait for the dashboard, and for Craft's own update check while a report is built, from 1 to 60. |

Any other value can be a literal or an environment reference such as `'$WATCHKEEPER_DASHBOARD_URL'` or `'${WATCHKEEPER_DASHBOARD_URL}'`. A reference must be the whole value: a reference or alias inside a value, such as `https://${HOST}/base` or `@web`, is not expanded and is read as it is written, so no setting can copy another environment value into the dashboard URL or onto the page. On the settings page, the dashboard URL field suggests the names of the site's environment variables, never their values, and leaves out the request values the web server fills in; the private key variable is a menu of those names. `privateKey` accepts only the `$NAME` form, not `${NAME}`, and refuses a name that is itself a valid key. Numbers must be whole numbers; a number given as a string or environment value must be digits only. `webTrigger` accepts `true`, `false`, `1`, `0`, `on`, `off`, `yes` and `no`. An empty or unset value for `pushInterval`, `webTrigger` or `timeout` falls back to the default.

Environment variables used by the plugin:

| Variable | Used by |
|---|---|
| `WATCHKEEPER_PRIVATE_KEY` | The default for `privateKey`; also what `keygen` checks before creating a key. Any name works when `privateKey` names it. |
| `WATCHKEEPER_DASHBOARD_URL` | Only when a setting refers to it, as in the example. Any name works. |

## Control panel

The settings page is Craft's own plugin settings screen at Settings, Plugins, Watchkeeper, so it needs an admin. Its query string only chooses what to show (`step`, `tab` and `view`); it changes nothing. Generate key, Test connection and Send report now are three control panel actions:

- Only admins can use them, including where `allowAdminChanges` is `false`. Anyone else gets `403`. A visitor who is not signed in is sent to the login page, or gets `403` when the request asks for JSON.
- They accept only a `POST` with Craft's CSRF token that asks for JSON. A `GET` is refused, and so is the same action requested through the front-end `/actions/` URL.
- They take no input. Test connection and Send report now use the effective settings.
- Generate key returns the private key, public key and fingerprint only in the body of its own response, sent with `Cache-Control: no-store`. It is never redirected, stored in the session or a flash message, logged or saved. If generating fails, the error says only that the key could not be generated.
- Test connection runs the `push --force` path: the same lock, the same reason codes and lines, and the same record of the attempt and any back-off as a scheduled push. It skips only the due check and the back-off; while another push holds the lock it says `Not sent: another push is running.`, and it can run again as soon as the lock is free. Send report now does the same, at most once a minute per site: a second request within the minute sends nothing and says so. These are the only requests that wait on the dashboard. Each can take up to twice `timeout`: building the report may wait on Craft's own update check for up to `timeout` seconds when Craft has no cached update information, and the request then waits up to `timeout` again. With a `timeout` above 15 seconds, check that the web server's PHP `max_execution_time` allows for that. Opening the settings page once set up builds the preview, which can wait on Craft's own update check for up to `timeout` seconds when Craft has no cached update information.
- The Add site and Replace key links point at the dashboard's canonical address, built from `dashboardUrl` without any query string or fragment.

The page uses Craft's own control panel components: tabs, fields, menus, the lightswitch and copy buttons. Its script and stylesheet are a small asset bundle published by Craft, and every string goes through Craft's translations in the `watchkeeper` category (`src/translations/en/watchkeeper.php`). If you use Craft's debug toolbar, it records the raw body of every form you submit, including the settings form; keep the toolbar off on production sites.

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
- The push ignores `config/guzzle.php`, so site HTTP client settings cannot turn off certificate checks, follow redirects, store cookies or trace the request. Craft's `httpProxy` general setting applies; when it is not set, Guzzle's standard `HTTPS_PROXY` and `NO_PROXY` environment variables (and `HTTP_PROXY` on the command line) do. Certificates are always verified.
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
| `bad_settings` | `Not sent: <setting> is not configured.` or `... is invalid.` | The named setting. `status` shows which. Nothing was sent. `privateKey` must be `$NAME`: `${NAME}` and a literal key are invalid. A reference inside a value, such as `https://${HOST}`, is not expanded. |
| `clock_skew` | `Not delivered: the dashboard answered 401 and this server's clock is <n> seconds out.` | The server clock (see [Server clock](#server-clock)). The plugin compares the `Date` header of the dashboard's `401` with its own clock, and names this reason when they are more than 300 seconds apart. |
| `rejected` | `Not delivered: the dashboard answered <status>.` | For `401`: the server clock (see [Server clock](#server-clock)) when the dashboard sent no `Date` header; that the site exists in the dashboard and its key is not revoked; that the fingerprint in `status` matches the dashboard's; that `dashboardUrl` is the dashboard's own base URL, since the signature covers its host and path. The dashboard gives the same `401` for every reason and logs the reason on its side. Other statuses come from the dashboard or a proxy in front of it. |
| `redirected` | `Not delivered: the dashboard answered <status> and redirects are not followed.` | `dashboardUrl` points at an old address or a host that redirects. Use the final https URL. |
| `transport_failed` | `Not delivered: the dashboard could not be reached.` | DNS, firewall rules for outbound HTTPS, the TLS certificate (it is always verified), `httpProxy`, and whether `timeout` is long enough. |
| `report_failed` | `Not sent: the report cannot be built.` | Run `preview` to see whether the report builds. Nothing was sent. |
| `body_too_large` | `Not sent: the report is over 256 KB.` | Run `preview` and check its size. Nothing was sent. |
| `attempt_not_recorded` | `Not sent: the push state cannot be saved.` | Craft's cache: it must accept writes. Nothing was sent. |
| `state_unavailable` | `Not sent: the push state cannot be read.` | Craft's cache and Craft's `mutex` component. Nothing was sent. |
| `success_not_recorded` | `Delivered, but the push state cannot be saved.` | Craft's cache. The dashboard has the report, but `status` may show an older last success and the back-off may not reset. |
| `state_not_recorded` | the line for the run's own outcome | Craft's cache and `mutex`: after a run, the failure count, the lock or the queued marker could not be updated. |
| `history_not_recorded` | the line for the run's own outcome | Craft's cache: the attempt could not be added to the history the Status tab lists. The run and its schedule are not affected. |
| `push_failed` | `Not sent: the push failed.` | The plugin is installed and enabled, and its settings can be read. Nothing was sent. |
| `web_trigger_failed` | none (logged only) | Craft's cache and queue. The visitor's request is not affected. Logged at most once per interval for a failed queue push. |
| `probe_failed` | none (logged only) | One report value could not be read and was sent as `null`. The `probe` names it. |

Other lines `push` can print, which are not logged:

- `Not sent: not due until <time>.` (exit 0): no report is due yet. Add `--force` to send now.
- `Not sent: another push is running.` (exit 1): another run holds the lock. It expires after twice the `timeout` plus 60 seconds.

`status` shows `Warnings: not logged` when the site has replaced Craft's default log targets; see [Logging](#logging). `status` prints `Cannot read the status.` and `preview` prints `Cannot build the report.` when the plugin cannot read its settings or Craft's state.

## Side effects

The plugin writes nothing of its own to files, the database or project config. The one other write is Craft's own plugin-settings save, when an admin saves the settings page, which stores the settings that `config/watchkeeper.php` does not override in project config. The plugin's own writes are its entries in the Craft cache (`watchkeeper.lastAttempt`, `watchkeeper.lastSuccess`, `watchkeeper.failures`, the last 10 attempts `watchkeeper.attempts`, the body of the last report the dashboard accepted `watchkeeper.lastReport`, the lock `watchkeeper.lock`, the queued marker `watchkeeper.queued` and the one-minute Send report now marker `watchkeeper.sendNow`), the job it adds to Craft's queue when site traffic triggers a report (one row in Craft's `queue` table, and Craft caching that table's schema), and the warnings it sends to Craft's log. It also takes Craft's mutex while claiming a run, which by default is a database lock that writes nothing. Building a report can cause these effects inside Craft:

- When Craft has no cached update information, Craft checks for updates. This sends the CMS licence key and the site's host to Craft's update server and may refresh Craft's licence data. When Craft's server issues a licence in its answer, Craft may write `config/license.key`, `.env` or project config. The plugin gives this check the `timeout` setting for connecting and for the whole request, so it cannot hang the report; a check that runs out of time counts as failed. It does this with a copy of Craft's API client that keeps any handler or middleware the site configured, and puts the original client back afterwards.
- Craft may refresh or clear its project config cache while checking for pending project config changes.

Opening the settings page builds the preview, so it can cause the same effects. Craft also publishes the page's script to its `cpresources` folder, as it does for every control panel page.

## Security model

- The plugin runs no shell commands or `eval`, calls no `unserialize`, and writes no files, database rows, settings or project config beyond the side effects listed above. Settings reach project config only through Craft's own plugin-settings save, triggered by an admin, and a private key never does. It never installs updates.
- It registers no URL rules and no front-end or site routes. Its only web controller serves the three control panel actions, for admins only, by `POST` with CSRF (see [Control panel](#control-panel)). Nothing outside the control panel, including your dashboard, can reach the plugin.
- Its only outbound request is the signed `POST` to `dashboardUrl`, over HTTPS with the certificate verified. It acts on nothing in the response except the status code.
- The report holds only the fields the protocol schema defines: versions, flags, counts, licence statuses and update information. It never contains entries, assets, users, email addresses, file paths, environment values, licence keys or project config. Run `preview` to see every byte that is sent.
- The private key stays on the site and the dashboard stores only the public key. The key is shown only once, by `keygen` or by Generate key, and is never logged, saved by the plugin or sent. The settings page never shows an environment variable's value.
- The plugin requires only Craft, `ext-sodium`, `psr/clock` (the PSR-20 clock interface, no code) and the protocol package, which itself requires only PHP extensions and `psr/clock`.

The test suite enforces these limits. A static test reads the plugin's source as PHP tokens and fails on shell and `eval` calls, backticks, `unserialize`, includes of computed paths, filesystem writes, Craft save, delete and set calls (only response headers are exempt), project config writes, URL rules, a control panel section, any web controller other than the onboarding one, an onboarding controller missing a guard, an anonymous action, scripts or raw output in the templates, and any dependency other than Craft, `ext-sodium`, `psr/clock` and the protocol package. A runtime test runs every command, the queued job, the web trigger, the three control panel actions, the settings page and a settings save in a fresh Craft process while recording HTTP requests, SQL statements, cache writes and file writes, and fails on anything not listed above. Request tests send real requests through Craft and prove that visitors who are not signed in, non-admins, `GET`, a missing CSRF token and the front-end `/actions/` URL are refused, with `allowAdminChanges` on and off, and that a generated key never reaches the logs, the session, a flash message, project config or an error page. The report test fails on any key the protocol schema does not define.

## Uninstall

1. Remove the cron line.
2. Uninstall the plugin in Craft:

    ```sh
    php craft plugin/uninstall watchkeeper
    ```

3. If Craft's queue holds a waiting `Sending a Watchkeeper report` job, run the queue once with `php craft queue/run` before removing the package. With the plugin uninstalled the job sends nothing and ends.
4. Remove the package:

    ```sh
    composer remove watchkeeperhq/craft-watchkeeper
    ```

5. Delete `config/watchkeeper.php`, if you created one, and the `WATCHKEEPER_PRIVATE_KEY` and `WATCHKEEPER_DASHBOARD_URL` lines from the environment. Craft removes the saved settings from project config when it uninstalls the plugin.
6. Revoke the site's key in the dashboard.

The plugin's cache entries stay until Craft's data cache is cleared, for example with `php craft clear-caches/data`. They are harmless if left.

## Development

```sh
composer install
composer check
```

`composer check` runs the linter, static analysis, the tests with a coverage threshold, and `composer audit`. Run `composer lint`, `composer analyse`, `composer test` or `composer mutate` on their own while working. The integration tests need Postgres; see `.github/workflows/ci.yml` for the settings CI uses.

CI runs the full `composer check` on the highest dependency versions, and lint and the tests on the oldest Craft the plugin supports (5.10.0) with current libraries, where static analysis and the audit are skipped because that Craft's own type stubs and advisories are not the agent's to fix. CI also runs every day against the latest Craft 5 release, so a new Craft version is tested without waiting for a push. Each run records the Craft version it tested in the job summary. A failing daily run opens an issue, or comments on the open one.

## Licence

MIT, copyright Mike Stephens. See [LICENSE](LICENSE).

The licence covers the code. It gives no right to use the Watchkeeper name or logo, which identify the project and its maintainers. A fork published under another name must use its own. [NOTICE](NOTICE.md) lists the reserved files, including the plugin icon.
