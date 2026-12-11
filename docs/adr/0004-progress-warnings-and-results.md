# ADR-0004: Progress, warnings and results of runs

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Stage 3 gives clear information while and after a job runs: how far it is, what it is doing, what
went wrong without stopping it, and what it produced. Without any change a command still works
(exit code + log); with a small API it can report more.

## Decision

- **`JobContext`** (service, injected into the command; the command runs as own process and finds
  its run through `JOB_RUNNER_RUN_ID`): `total()`, `advance()`, `message()`, `warning()`,
  `addFile()`, `addElement()`, besides `input()` / `inputObject()` (ADR-0003). Outside the Job
  Runner every call does nothing, so commands stay usable on the CLI.
- Everything is stored in the **run's context** (`progress {total, done}`, `message`, `warnings` -
  the first 100 -, `warningCount`, `artifacts`), written with `JSON_MERGE_PATCH` in one statement:
  starter, handler (pid, host, exit code) and the command write concurrently, each its own keys.
  The starter therefore no longer sets the whole context after the start. Progress and message
  are written at most once per second (and when the total is reached); warnings and results at once;
  the rest when the command ends.
- The GEE's own `totalElements` / `processedElementsForStep` are **not** used: the engine counts
  them itself to decide when a step is complete.
- **Warnings** are written to the log (`!` line) and listed in Studio. A run that ends with exit
  code 0 but reported warnings becomes **finished with errors**: the worker subscriber changes
  `finished` to `finished_with_errors` after the engine finished the run (the engine itself only
  knows failed steps). A failing exit code stays *failed*.
- **Result files** are copied to `var/job-runner/<run id>/` (safe, unique names; not public) and
  downloaded through the Studio API (`job_runner_view`); **elements** are linked by type and id and
  opened in Studio.
- **Live log by polling**: the run details fetch only the part of the log written since the last
  call (`?since=<byte offset>`, complete lines) every 2 seconds while the run is running, and
  follow the end unless the user scrolled up. Error lines are red. The run list shows a progress
  bar per run.

## Rationale

- One context per run, merged per key, needs no own table and no locking.
- Polling a few hundred bytes every 2 seconds is cheap and works everywhere.

## Alternatives considered

- **Live log over Mercure** (as planned in the concept) - Studio's Mercure subscriptions are
  authorized per topic by Studio; own topics would need their own subscriber authorization. Can
  be added later without changing the API.
- **GEE progress columns** - control the engine's flow (see above).
- **Result files in a public folder or as assets** - would make every result public or put
  temporary files into the asset tree; the user decides by `addElement()` what becomes an asset.

## Consequences

- `var/job-runner/` (like `var/log/job-runner/`) must be shared by the worker host and the hosts
  serving Studio, and kept across deployments. Clean-up of old files follows with the retention
  rules of a later stage.

## References

`src/JobContext.php`, `src/Run/{RunRepository,RunLog,RunFiles}.php`,
`src/EventSubscriber/WorkerSubscriber.php`, `src/Command/DemoCommand.php`,
`assets/studio/js/src/{runs-page,shared}.tsx`.
