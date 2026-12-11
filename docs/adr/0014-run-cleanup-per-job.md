# ADR-0014: Run clean-up per job, deleting runs by hand

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-11 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

Supersedes the clean-up part of [ADR-0005](0005-schedules-limits-and-notifications.md)
(one `job_runner.keep_days` for all runs).

## Context

Ended runs (rows of the Generic Execution Engine's `generic_execution_engine_job_run`, plus log and
result files) were deleted after `job_runner.keep_days` (30) by the maintenance, the same for every
job. Jobs differ: a job running every minute fills the list, a monthly job would lose its last run;
failed runs are worth keeping longer than successful ones. Admins also want to clear the list by
hand.

## Decision

- Definition `cleanup` {states, days, keep}, default {[], 30, 3}: the maintenance deletes ended
  runs of the job in these states (none = all) last changed more than `days` ago (0 = never), but
  never the newest `keep` ended runs of the job (whatever their state). Editor tab *Execution*,
  section *Clean up runs*.
- `job_runner.keep_days` now applies to runs of jobs that no longer exist (and to uploads).
- *Delete runs* in the run list, for `job_runner_admin` only: ended runs by states (at least one),
  job (or all) and age (older than n days, 0 = any) - regardless of the jobs' settings
  (`POST /runs/delete`). Running and queued runs are never deleted.
- Deleting a run always removes its log and result files too.

## Alternatives considered

- **Keep one global setting with a "keep" count** - rejected, the needs differ per job.
- **Deleting single runs from the list** - not needed so far; the filtered delete covers clearing.
