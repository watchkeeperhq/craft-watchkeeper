# Decisions

Short records of choices a reader could not work out from the code alone. Each one gives the context, the decision and what follows from it. A record is never edited once accepted; a later record replaces it and says so.

1. [Settings come only from the config file and environment](0001-settings-come-only-from-the-config-file-and-environment.md)
2. [The push uses its own Guzzle client](0002-the-push-uses-its-own-guzzle-client.md)
3. [Craft's mutex guards the push claim](0003-craft-mutex-guards-the-push-claim.md)
4. [Read-only is enforced by tests](0004-read-only-is-enforced-by-tests.md)
5. [Pint instead of Craft's ECS rules](0005-pint-instead-of-craft-ecs.md)
6. [Failed runs back off to 24 hours](0006-failed-runs-back-off-to-24-hours.md)
7. [Warnings go straight to Craft's default log target](0007-warnings-go-straight-to-craft-default-log-target.md)
8. [Site traffic queues a job instead of sending](0008-site-traffic-queues-a-job-instead-of-sending.md)
9. [Craft's update check is bounded by the agent's timeout](0009-craft-update-check-is-bounded-by-the-agent-timeout.md)
