# Changelog

All notable changes are recorded here. The format follows Keep a Changelog and the project follows semantic versioning.

## Unreleased

### Added

- Scheduled pushing. `watchkeeper/push` sends only when a report is due (`pushInterval` since the last attempt, longer after failures), and `--force` sends now. After a web response has been sent, site traffic queues one Craft queue job when a report is due and `webTrigger` is on; only one such job waits at a time. Cron and site traffic share one lock in the Craft cache, so one report is sent per interval.
- Back-off after failed runs: the wait doubles from the interval up to 24 hours.
- `status` shows whether warnings reach Craft's log.
- Tests that keep the plugin read-only: a token-based check of the source for shell, eval, filesystem, database, project config and URL-rule calls, web controllers and dependencies off the allowlist, and a runtime check of every command, the queued job and the web trigger against recorded HTTP, SQL, cache and file activity.

### Changed

- `watchkeeper/push` without `--force` no longer sends when a report is not due.
- The last attempt is saved when a run takes the lock, before the report is built, so runs refused for missing settings count too.
- Warnings are written straight to Craft's default log target, without the request context Craft adds in web and queue requests. They are not written when the site has replaced Craft's default log targets.
- The minimum `pushInterval` is 900 seconds (15 minutes, matching the cron cadence), was 60. The protocol rejects reports with a shorter interval, so a lower setting is now reported as invalid instead of making every push fail.
- `dashboardUrl` is checked with the protocol's canonical endpoint rules (`Envelope\Endpoint`). A URL with a user name or password, a backslash, an encoded `/`, `\` or NUL, an escaped unreserved character, a host with an underscore, an IPv6 address or a malformed numeric address, or a port with a leading zero or an empty port is now invalid. Remaining escapes are sent in uppercase and repeated slashes in the base path are collapsed.
- The push signs and sends to the host, path and URL given by the protocol's `Envelope\Endpoint`, and takes the method, endpoint path, body cap, accepted status and content type from `Envelope\Transport`.
- Report patterns and limits come from the protocol's `Schema\Patterns` and `Schema\Limits` instead of copies in the plugin.
- Requires the protocol package's moved `Envelope\RandomRequestIdGenerator`.
