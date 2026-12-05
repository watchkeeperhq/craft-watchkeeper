# Changelog

All notable changes are recorded here. The format follows Keep a Changelog and the project follows semantic versioning.

## Unreleased

### Added

- Released under the MIT licence, copyright Mike Stephens, as the Craft Plugin Store requires of a free plugin.
- The Craft 5 plugin `watchkeeper`, with Pint, PHPStan at level max, Pest, CI on PHP 8.2 and 8.4, Renovate and package manifest tests.
- `watchkeeper/keygen` creates the site's key pair and prints the `WATCHKEEPER_PRIVATE_KEY=` line, the public key and its fingerprint. It refuses when the variable is already set, unless `--force` is given, and writes nothing.
- A Craft 5 integration test suite that installs the plugin into a real Craft on Postgres.
- The report: Craft version, edition, environment and maintenance mode; PHP version, OPcache, memory limit and maximum execution time; five Craft config flags; available updates with criticality; installed plugins with licence status; and health (queue job counts, deprecation warnings and pending project config changes). It is built from read-only Craft adapters and checked against the protocol schema before it is used. A value that cannot be read is sent as `null` and logged once as `reason=probe_failed probe=<name>`.
- `watchkeeper/preview` prints the exact report a push would send, and `watchkeeper/status` prints the transport, dashboard host, key fingerprint, settings and the last attempt and success.
- Settings `dashboardUrl`, `privateKey`, `pushInterval`, `webTrigger` and `timeout`.
- `watchkeeper/push` signs the report and sends it to `<dashboardUrl>/api/v1/reports`. Only `202` counts as success; every failure is logged once with a reason code.
- Scheduled pushing. `watchkeeper/push` sends only when a report is due (`pushInterval` since the last attempt, longer after failures), and `--force` sends now. After a web response has been sent, site traffic queues one Craft queue job when a report is due and `webTrigger` is on; only one such job waits at a time. Cron and site traffic share one lock in the Craft cache, so one report is sent per interval.
- Back-off after failed runs: the wait doubles from the interval up to 24 hours.
- `status` shows whether warnings reach Craft's log.
- Tests that keep the plugin read-only: a token-based check of the source for shell, eval, filesystem, database, project config and URL-rule calls, web controllers and dependencies off the allowlist, and a runtime check of every command, the queued job and the web trigger against recorded HTTP, SQL, cache and file activity.
- An operator's guide in `README.md`: requirements, install from the private repositories, verification, the clock requirement, troubleshooting by reason code and uninstall.
- `composer.json` authors, homepage, support links and the plugin's developer URL.
- Setup in the control panel. The plugin's settings page is an onboarding wizard (choose the dashboard, generate a key, point to the key's environment variable, add the site to the dashboard, test the connection) and, once the settings are valid, shows the status and the preview. The hosted dashboard is shown as coming soon.
- Generate key and Test connection control panel actions, for admins only, by `POST` with CSRF, including where `allowAdminChanges` is `false`. Generate key returns the key once in a `no-store` response and stores nothing; Test connection runs the `push --force` path.
- Request tests through Craft's web application for visitors who are not signed in, non-admins, `GET`, a missing CSRF token and the front-end `/actions/` URL, and runtime checks of the control panel paths.

### Changed

- Craft's update check, when the report starts one, is bounded by the `timeout` setting, using a copy of the site's API client. A failed check reports no update counts or packages, so the dashboard never reads it as "no updates".
- The report reads Craft's update information and plugin licence information from the cache once per build, so a long-running process sees later checks.
- `watchkeeper/push` without `--force` no longer sends when a report is not due.
- The last attempt is saved when a run takes the lock, before the report is built, so runs refused for missing settings count too.
- Warnings are written straight to Craft's default log target, without the request context Craft adds in web and queue requests. They are not written when the site has replaced Craft's default log targets.
- The minimum `pushInterval` is 900 seconds (15 minutes, matching the cron cadence), was 60. The protocol rejects reports with a shorter interval, so a lower setting is now reported as invalid instead of making every push fail.
- `dashboardUrl` is checked with the protocol's canonical endpoint rules (`Envelope\Endpoint`). A URL with a backslash, an encoded `/`, `\` or NUL, an escaped unreserved character, a host with an underscore, an IPv6 address or a malformed numeric address, or a port with a leading zero or an empty port is now invalid. Remaining escapes are sent in uppercase and repeated slashes in the base path are collapsed.
- The push signs and sends to the host, path and URL given by the protocol's `Envelope\Endpoint`, and takes the method, endpoint path, body cap, accepted status and content type from `Envelope\Transport`.
- Report patterns and limits come from the protocol's `Schema\Patterns` and `Schema\Limits` instead of copies in the plugin.
- Requires the protocol package's moved `Envelope\RandomRequestIdGenerator`.
- Requires the protocol package as `^0.1@dev` instead of the unbound `@dev`.
- Settings are Craft's standard plugin settings, saved by an admin through Craft's own plugin-settings save into project config, with `config/watchkeeper.php` taking precedence. A setting the config file gives is shown disabled without its value and is never saved. Saves are checked with the console's rules.
- `privateKey` accepts only a `$NAME` environment variable reference; `${NAME}` is no longer accepted for it, and nor is a name that is itself a valid key. Sites that use `'${WATCHKEEPER_PRIVATE_KEY}'` must change it to `'$WATCHKEEPER_PRIVATE_KEY'`, or pushes stop with `bad_settings`.
- An environment reference must be a whole setting value. References and aliases inside a value are no longer expanded.
- Plugin settings in `config/app.php` count as overrides, like `config/watchkeeper.php`.

### Security

- `privateKey` must be an environment variable reference from every source. A literal key is refused when saved, and from `config/watchkeeper.php` or project config it is reported as invalid and nothing is sent, so a private key never reaches project config.
- The settings page lists environment variable names but never their values, and never sends a refused literal key back to the browser.
- The push uses its own Guzzle client and ignores `config/guzzle.php`: certificates are always verified, redirects are never followed, no cookies are kept and the response body is discarded unread.
- A `dashboardUrl` with a user name or password is refused.
- The key, the URL path or query, the report body and error details are never printed or logged; logs carry only a reason code, the key fingerprint and the status code.
- Craft's mutex makes the push lock atomic on Craft's default file cache.
