# ADR-0010: One tab from the left sidebar, groups and navigation shortcuts

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Stages 1-7b put the Job Runner into Studio's main navigation as its own section with three entries
(overview, jobs, runs), each opening its own tab. In use this felt cumbersome: the overview was
empty, switching between jobs and runs meant switching tabs, and the Job Runner was two clicks away.
Jobs that users start often had to be looked up in the job list every time, and a long job list
had no structure.

## Decision

- **Left sidebar entry** below Studio's search (slot `leftSidebar.slot`, priority 300) for users
  with `job_runner_view` - the entry asks `/definitions` and renders nothing if that is refused.
- **One tab** (widget `job-runner`) with the sub tabs *Overview*, *Jobs* and *Runs*. Other parts of
  the plugin open it at a sub tab or run (`useOpenJobRunner({tab, run})`; the request waits if the
  tab is not there yet).
- **Overview**: counts of running and waiting runs and of runs with errors in the last 24 hours,
  lists of the active runs, those errors and the next scheduled runs - computed in the browser from
  `/definitions` and `/runs`, refreshed while runs are active. A click goes to the run.
- **Definition `group`** (free text, '' = none): the job list is sorted by group, no group last,
  with a heading per group.
- **Definition `shortcut`**: the job is offered in the main navigation under *Job Runner* (> group)
  to users who may start it; a click opens its start dialog. The entries are registered at runtime
  (Studio's `MainNavRegistry`) from the definitions the sidebar entry loaded, and re-registered
  whenever the job list reloads them. Without shortcuts there is no *Job Runner* section in the
  main navigation.

## Rationale

- One tab with sub tabs keeps jobs and runs one click apart and gives deep links one target.
- Studio has no other place for "always there" entries than the left sidebar and the main
  navigation; the sidebar is one click, the navigation suits a few chosen jobs.
- Groups as free text need no separate administration; a group exists while a job uses it.
- The overview needs no new API: everything it shows is in `/definitions` and the latest runs.

## Alternatives considered

- **Keep the main navigation section** with the shortcuts added - rejected, the Job Runner itself
  should be one click away.
- **Groups as own entities** (order, icon, permissions) - not needed now; access stays per job
  (ADR-0006).
- **Server-side overview endpoint** with exact counts - not needed while the overview looks at the
  latest 200 runs; can be added if the numbers must cover more.

## Consequences

- Tabs of the old widgets (`job-runner-overview/jobs/runs`) saved in a user's layout are not
  restored anymore.
- The overview counts only within the latest 200 runs visible to the user.
- Shortcuts appear after the first load of the definitions (shortly after login), not at once.
