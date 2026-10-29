# 9. Craft's update check is bounded by the agent's timeout

Accepted, October 2026.

## Context

The report includes available updates, which Craft reads from its cache. When the cache has no update information, Craft asks its update server. Craft's own client sets only a 15 second connect timeout, so a server that accepts the connection and never answers would hang the report. Sites may also configure Craft's API client with their own handler or middleware.

## Decision

When the update entry is missing, the agent gives Craft's `api` component a copy of the site's API client, built from `Client::getConfig()` with `connect_timeout` and `timeout` set to the agent's `timeout` setting, calls `getUpdates(true)`, and puts the original client back afterwards. The report always reads the raw cache entry once, keeping only the keys Craft's models declare. A check that fails or runs out of time is reported as `updates.checkSucceeded: false`, and update information that cannot be read at all as `null`; either way the report carries no update counts or packages.

## Consequences

- A report cannot hang on Craft's update server for longer than the `timeout` setting.
- The site's client handler and middleware still apply to Craft's own request.
- The dashboard never reads a failed check as "no updates".
- `Client::getConfig()` is deprecated for Guzzle 8; it is the only way to copy a client's options in Guzzle 7, and needs revisiting when Craft moves to Guzzle 8.
