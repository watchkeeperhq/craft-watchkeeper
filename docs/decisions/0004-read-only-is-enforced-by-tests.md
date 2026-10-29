# 4. Read-only is enforced by tests

Accepted, October 2026.

## Context

The agent runs inside client sites and promises to be read-only: no shell or `eval`, no file, database, settings or project config writes, no inbound routes, and no dependencies beyond Craft, `ext-sodium` and the protocol package. Code review alone cannot keep that promise as the code changes.

## Decision

Two tests in the normal suite enforce it.

- A static architecture test (`tests/ArchitectureTest.php`) reads every file in `src/` as PHP tokens, not text, and fails on forbidden functions (including network functions and disguised forms such as callable strings), filesystem writes, Craft save, delete and set calls, project config writes, URL rules, control panel routes, web controllers and `composer.json` requirements off the allowlist. Each rule has fixtures that must fail, so a rule that stops matching breaks the build. Exceptions are named per file, and a test fails when an exception no longer matches any call.
- A runtime test (`tests/Integration/ReadOnlyRuntimeTest.php`) runs every command, the queued job and the web trigger in a fresh Craft process while recording HTTP requests, SQL statements, cache writes and file writes, and fails on anything outside the documented side effects.

## Consequences

- A change that adds a write, a route or a dependency fails CI with the call named.
- Tokens cannot tell types, so the write rule matches method names (`save*`, `delete*`, `set*` and similar) anywhere in `src/`. This is stricter than needed and sometimes needs a named exception.
- cURL calls to other hosts cannot be observed inside the process. The static rule forbids cURL, sockets and stream URLs in `src/`, which leaves the Guzzle transport as the only client.
