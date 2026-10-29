# 8. Site traffic queues a job instead of sending

Accepted, October 2026.

## Context

Not every site can add a cron line, so site traffic must also be able to trigger a report. Building a report can start Craft's update check, and sending it waits on the network. Neither may slow down or break a visitor's request.

## Decision

The plugin listens for the web response's after-send event, so the check runs once the response has gone. When `webTrigger` is on, it reads the schedule with one cache read. Only when a report is due and no push holds the lock does it add a `watchkeeper.queued` marker (expiring after `pushInterval`) and push one `PushJob` onto Craft's queue. It never builds or sends a report itself. The job carries no properties, clears the marker when it starts, runs through the same claim as cron, and never throws. Any failure is caught and logged once as `web_trigger_failed`.

## Consequences

- A visitor never waits on a report, and a failure never reaches them.
- The report is sent the next time Craft runs its queue, not from the same page.
- At most one push job waits in the queue, however long the queue goes unrun. A rare duplicate is harmless, because the job goes through the claim.
- The web trigger adds one row to Craft's `queue` table, a side effect listed in the README. Sites that want no work in web requests set `webTrigger` to `false` and use cron.
