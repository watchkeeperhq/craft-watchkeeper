# Changelog

All notable changes are recorded here. The format follows Keep a Changelog and the project follows semantic versioning.

## Unreleased

### Changed

- The minimum `pushInterval` is 900 seconds (15 minutes, matching the cron cadence), was 60. The protocol rejects reports with a shorter interval, so a lower setting is now reported as invalid instead of making every push fail.
- `dashboardUrl` is checked with the protocol's canonical endpoint rules (`Envelope\Endpoint`). A URL with a user name or password, a backslash, an encoded `/`, `\` or NUL, an escaped unreserved character, a host with an underscore, an IPv6 address or a malformed numeric address, or a port with a leading zero or an empty port is now invalid. Remaining escapes are sent in uppercase and repeated slashes in the base path are collapsed.
- The push signs and sends to the host, path and URL given by the protocol's `Envelope\Endpoint`, and takes the method, endpoint path, body cap, accepted status and content type from `Envelope\Transport`.
- Report patterns and limits come from the protocol's `Schema\Patterns` and `Schema\Limits` instead of copies in the plugin.
- Requires the protocol package's moved `Envelope\RandomRequestIdGenerator`.
