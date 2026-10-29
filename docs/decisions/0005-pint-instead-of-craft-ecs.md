# 5. Pint instead of Craft's ECS rules

Accepted, October 2026.

## Context

Craft publishes coding guidelines and an Easy Coding Standard set (`craftcms/ecs`), and a PHPStan package (`craftcms/phpstan`). At the time of writing neither has a Craft 5 release; both are available only as `dev-main`. The agent declares stable dependencies only and uses one linter across all Watchkeeper repositories.

## Decision

Pint is the linter, with the `psr12` preset and the Craft guideline rules added in `pint.json`: strict types, trailing commas in multi-line arrays, arguments and parameters, no space in `function()`, one chained call per line, and visibility on constants, methods and properties. Craft does not follow PSR-12's multi-line argument layout, so that rule is relaxed. Static analysis is plain PHPStan at level max, reading Craft's own classes from the `craftcms/cms` development dependency.

## Consequences

- `composer lint` (`pint --test`) runs in CI and fails on any difference.
- Guideline rules Pint cannot express, such as docblock wording, are checked in review.
- If Craft releases a stable Craft 5 ECS set, this decision can be revisited by a new record.
