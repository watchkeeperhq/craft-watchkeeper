# 6. Failed runs back off to 24 hours

Accepted, October 2026.

## Context

A site with a broken setup or a dashboard that keeps rejecting it would otherwise try again on every cron run and every eligible web request. The dashboard is specified to flag a site that has not reported for 3 times its interval, so one passing failure must not cause that alert, while a lasting failure should stop retrying quickly.

## Decision

After `n` consecutive failed runs, the next run is due `min(pushInterval × 2^(n − 1), 86400)` seconds after the last attempt. The first retry waits the normal interval, and each further failure doubles the wait up to 24 hours. A failed run is any run that took the lock and did not end with `Sent.`, including missing settings. One success resets the count. The count is the cache entry `watchkeeper.failures`, kept without expiry. The attempt time is saved when a run takes the lock, before the report is built, so every claimed run counts.

## Consequences

- A broken site sends at most one request per back-off step and queues at most one job per interval.
- After fixing a problem, an operator runs `php craft watchkeeper/push --force` instead of waiting.
- `--force` skips the due check and the back-off but still takes the lock.
