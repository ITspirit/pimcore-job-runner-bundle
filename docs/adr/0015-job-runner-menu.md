# ADR-0015: One Job Runner menu in the left sidebar and the main navigation

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-11 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

Supersedes the left sidebar and main navigation part of
[ADR-0010](0010-navigation-groups-and-shortcuts.md).

## Context

ADR-0010: the left sidebar icon opened the Job Runner tab (like the right sidebar icon), the main
navigation had a "Job Runner" entry only when shortcut jobs existed, with ungrouped shortcuts next
to the group submenus. Users expected the left icon to be a menu - go straight to a page, start a
shortcut job - and groups and loose jobs mixed on one level looked untidy.

## Decision

- The left sidebar icon opens a menu: *Overview*, *Jobs*, *Runs* (each opens the tab on that
  page), then the shortcut jobs the user may start, by group. When there are groups, ungrouped
  shortcuts go into the group *Others* (last); without groups the jobs follow the pages directly.
- The main navigation shows the same menu under *Job Runner* for everyone with `job_runner_view`
  (no longer only when there are shortcuts).
- The right sidebar icon keeps opening the overview directly.
- Both sidebar icons can be switched off in the configuration (`job_runner.sidebar_icons.left` /
  `.right`, default on, passed to Studio with `GET /definitions`); the menu in the main navigation
  always stays.

## Alternatives considered

- **Keep loose jobs next to the groups** - rejected, one level of either groups or jobs is easier to
  scan.
