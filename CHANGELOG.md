# Changelog

All notable changes are recorded here. The format follows Keep a Changelog and the project follows semantic versioning.

## 1.1.0 - Unreleased

A new control panel set-up and settings page. The settings, commands and report are unchanged.

### Added

- **A four-step set-up wizard.** Dashboard, Site key, Add to dashboard and Test, one step at a time with Back and Save and continue, a step indicator, and a "Secured by design" summary of what the plugin does and never sends.
- **Watchkeeper Cloud as a dashboard choice.** Step 1 offers Watchkeeper Cloud (`https://app.watchkeeperhq.com`) or Self-hosted, which shows the dashboard URL field with environment variable suggestions.
- **A pre-filled Add site link.** Step 3 opens the dashboard's Add site form with the primary site's name, base URL, environment and public key filled in.
- **Status, Report preview and Schedule tabs** once the site is set up, using Craft's own tabs. Status shows whether the site is reporting, the last and next report, the key, the last 10 attempts, and for each problem the reason and the fix. Report preview lists what stands out in the next report and what is all clear, and links to the exact report beside the list of what never leaves the site. Schedule offers an interval menu, a switch for sending from site traffic and a timeout field.
- **Send report now**, at most once a minute.
- **A guided key replacement** that keeps reports going while the new key is added to the dashboard and the old one revoked.
- **A Craft dashboard widget** for admins, showing the reporting status and what stood out in the last report the dashboard accepted. It reads the plugin's own cache and sends no request.
- **A server clock check.** When the dashboard refuses a report with `401` and its `Date` header is more than 300 seconds from the server's clock, the push reports `clock_skew` instead of `rejected`.
- The plugin icon in the control panel.
- Every control panel string is translatable, in the `watchkeeper` category.
- **Test results with the fix.** A failed test on step 4 shows the reason and, under it, the same fix the Status tab gives.
- **The header Save stays on the plugin page**, on the tab you were on, instead of returning to Craft's Settings index.
- **A NOTICE file** saying the plugin icon files are reserved trademark assets that the MIT licence does not cover.

### Changed

- `dashboardUrl` defaults to Watchkeeper Cloud where Craft's environment is `production` and nothing is saved or set in a config file. Elsewhere it must still be set. A value from `config/watchkeeper.php` or `config/app.php` always wins, even an empty one.
- The private key variable is chosen from a menu of the site's environment variable names instead of typed, so a key can never be entered there. The server still refuses a literal key.
- In set-up, Generate key shows only the private key, with the suggested variable name `WATCHKEEPER_PRIVATE_KEY`, instead of a whole `.env` line. Replace key's Generate new key also shows the public key and fingerprint, for the dashboard.
- Saving the settings page keeps every setting a config file does not override, so a step that posts only its own fields never clears another.
- New cache entries: `watchkeeper.attempts` (the last 10 attempts), `watchkeeper.lastReport` (the last accepted report) and `watchkeeper.sendNow` (the Send report now cooldown). New reason codes: `clock_skew` and `history_not_recorded`.

### Security

- The new Send report now action follows the same rules as the others: control panel only, admins only, `POST` with Craft's CSRF token, asking for JSON, no input.
- The page's query string only chooses which step, tab or view to show.
- Links into the dashboard are built from its canonical address, without any query string or fragment from `dashboardUrl`.

## 1.0.0 - 2026-12-06

The first release: a read-only Craft CMS 5 plugin that reports a site's update, licence and health status to a Watchkeeper dashboard. Requires Craft 5.10 or later and PHP 8.2 or later with the `sodium` extension.

### Added

- **The report.** Craft version, edition, environment and maintenance mode; PHP version, OPcache, memory limit and maximum execution time; five Craft config flags (`devMode`, `allowAdminChanges`, `allowUpdates`, whether a security key is set, `sendPoweredByHeader`); available updates with criticality; installed plugins with licence status; and health (queue job counts, deprecation warnings and pending project config changes). It is built from read-only Craft reads and checked against the Watchkeeper protocol's schema before it is sent. A value that cannot be read is sent as `null` and logged once.
- **Signed pushes.** `watchkeeper/push` signs the report with the site's Ed25519 key and sends it to `<dashboardUrl>/api/v1/reports`. Only a `202` response counts as success. Every failure is logged once with a reason code.
- **Scheduling.** Pushes run from cron (`watchkeeper/push` sends only when a report is due; `--force` sends now) or, with `webTrigger` on, from site traffic, which queues one Craft queue job after the response has been sent. Cron and site traffic share one lock, so one report is sent per `pushInterval`. After failures the wait doubles, up to 24 hours.
- **Set-up in the control panel.** The plugin's settings page is a five-step wizard: choose the dashboard, generate a key, point to the key's environment variable, add the site to the dashboard, and test the connection. Once set up, it shows the status and the exact report. Generate key and Test connection work for admins even where `allowAdminChanges` is `false`.
- **Commands.** `watchkeeper/keygen` creates the site's key pair and prints the environment line, the public key and its fingerprint. `watchkeeper/preview` prints the exact report a push would send. `watchkeeper/status` prints the transport, the dashboard host, the key fingerprint, the settings, and the last attempt and success.
- **Settings.** `dashboardUrl`, `privateKey`, `pushInterval` (900 seconds to 24 hours), `webTrigger` and `timeout` (1 to 60 seconds), from the settings page, `config/watchkeeper.php` or environment variables.
- An operator's guide in `README.md`: install, set-up, the clock requirement, troubleshooting by reason code and uninstall.

### Security

- **Read-only.** The plugin runs no shell commands or `eval` and writes nothing on the site beyond its own cache entries, one queue job and Craft's own save of its settings. A test reads the source as PHP tokens and fails on shell, filesystem, database and project config writes. A runtime test records the HTTP, SQL, cache and file activity of every command, the queued job and the web trigger.
- **The private key stays out of storage.** `privateKey` must be an environment variable reference (`$NAME`) from every source. A literal key is refused when saved, and anywhere else it is reported as invalid and nothing is sent, so a key never reaches project config, a config file or version control. Generate key returns the key once, in a `no-store` response, and stores nothing.
- **Nothing private is sent.** The report carries status values only: no content, users, file paths, keys or environment values.
- **A strict HTTP client.** The push uses its own Guzzle client and ignores `config/guzzle.php`. Certificates are always verified, redirects are never followed, no cookies are kept and the response body is discarded unread. A `dashboardUrl` with a user name or password is refused.
- **Logs carry no secrets.** The key, the URL path or query, the report body and error details are never printed or logged; logs carry only a reason code, the key fingerprint and the status code.
- **Admin-only actions.** The control panel actions take no input and accept only an admin's `POST` with Craft's CSRF token, asking for JSON.
- **Accepted:** an admin can point `dashboardUrl` at any `https` host, including a private network address, because self-hosted dashboards often live there. Test connection shows only the response status.
