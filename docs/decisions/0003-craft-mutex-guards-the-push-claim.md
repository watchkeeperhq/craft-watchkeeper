# 3. Craft's mutex guards the push claim

Accepted, October 2026.

## Context

Cron and site traffic can both start a push. To send one report per interval, a run must check that a report is due, take a lock and save the attempt time as one step. The lock is a cache entry with an expiry, added with the cache's `add()`. Craft's default cache is `FileCache`, whose `add()` checks for the entry and then writes it, so two processes can both succeed. Redis and Memcached add atomically, but the agent cannot require them.

## Decision

The claim (due check, lock add, attempt time) and the release of the lock run inside Craft's own `mutex` component, under the name `watchkeeper:push-claim`, acquired with a 2 second timeout. By default that is a database lock, which writes nothing. The cache entry stays the lock that carries the expiry (twice the `timeout` plus 60 seconds); the mutex only makes adding it atomic. The lock entry holds a random token and is deleted only by the run that holds that token.

## Consequences

- One report per interval holds on every cache backend, provided the site's mutex locks across processes. With `NullMutex`, or a mutex that locks only within one process, only the cache's own `add()` guards the claim.
- The read-only runtime test allows Craft's mutex calls on push paths.
- Servers that do not share one cache each keep their own schedule, so the README asks multi-server sites to use a shared cache.
