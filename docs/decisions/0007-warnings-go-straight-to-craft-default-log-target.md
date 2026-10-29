# 7. Warnings go straight to Craft's default log target

Accepted, October 2026.

## Context

When a warning is logged through `Craft::warning()` in a web or queue request, Craft's log target adds the request context (`$_SERVER`, cookies, session) when it exports its messages. Craft redacts values whose names contain words such as `key` or `password`, but the dashboard URL variable and other environment values are not redacted. A site that replaces Craft's targets may add that context with no redaction at all.

## Decision

`CraftAgentLog` writes each warning directly to the logger of Craft's enabled default target (`web`, `console` or `queue`), in the `watchkeeper` category, as one line of a reason code and identifiers. When none of Craft's default targets is present and enabled, the agent writes no warnings.

## Consequences

- Agent warnings never carry or trigger the request context, and never include the key, the URL path or query, the report body or exception text.
- On a site with custom log targets the agent is silent; `status` shows `Warnings: not logged`.
- Warnings logged by other code on the site still make Craft add the redacted request context, so the README says to keep secrets out of the dashboard URL.
