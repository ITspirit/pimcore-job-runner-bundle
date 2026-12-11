# ADR-0013: Active and inactive jobs

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-11 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

A job can be started in many ways: by hand, by its schedule, as shortcut, from a context menu, for
a listing selection, as a follow-up job, again from a run. Until now only the schedule could be
switched off ("Active" of the schedule, ADR-0005), which users read as "the job is active". To
pause a job completely it had to be deleted or every trigger cleared.

## Decision

- Definition `active` (default `true`, missing in old data = active), set in the editor's
  *General* tab below the group.
- An inactive job is not started at all: `JobStarter::start()` rejects it
  (`job-runner.error.inactive`) - this covers schedule and follow-up jobs; `canExecute()` is false,
  so Studio offers no start (button, shortcut, context menu, selection, run again); the schedule has
  no next run and is not due. Settings and runs are kept; the job list shows it faded with the tag
  *inactive*.
- The schedule keeps its own switch, now labelled *Schedule active*.
- Also in the editor: the cron expression is checked by the scheduler's parser (`GET /cron`, valid
  + next three times) when filled and after leaving the field, and its meaning is shown in words
  (library `cronstrue`, English/German); the schedule's preset choice explains what presets are and
  where they are created (start dialog, *Save as preset*).

## Rationale

- One switch that means what it says; checking it in the starter catches every way a run starts.

## Alternatives considered

- **Move the schedule's switch to General** - rejected, it would still let every other trigger
  start the job while looking like a job-wide switch.
- **Describe cron expressions on the server** - no maintained PHP library with German texts; the
  check itself stays on the server so it is exactly what the scheduler accepts.
