# ADR-0002: Running console commands

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Stage 1 makes the bundle usable: define jobs, start, follow and cancel them - first for console
commands with fixed arguments.

## Decision

- **Definition** = name, command, fixed arguments (one line; whitespace separates, double quotes
  group), description; JSON in the settings store, scope `job_runner_definition`, random id.
- **Allow list** `job_runner.allowed_commands` (fnmatch patterns, default `app:*`): only these
  commands can be defined and started - checked again on every start.
- **Start** = GEE job with one step `RunCommandMessage`, execution context `job_runner` (stop on
  first error). The run keeps definition, command and arguments in its context, so later changes
  of the definition do not change it. Runs started without a user belong to Pimcore's system user
  (id 0) - the GEE needs an owner.
- **Own messenger transport `job_runner`** (`%pimcore.messenger.transport_dsn_prefix%job_runner`, no
  retries), configured by the bundle via prepend, with **its own worker**
  (`messenger:consume job_runner`): long jobs do not block Pimcore's queues; one job at a time per
  worker.
- **Execution** as own process `bin/console <command> <arguments> --no-interaction` (Symfony
  Process, no time limit; env `JOB_RUNNER_RUN_ID`). Output line by line with time stamp into
  `var/log/job-runner/<run id>.log` (stderr marked `!`). Exit code ≠ 0 fails the run (message in
  the GEE error log). Process id, host and exit code are stored in the run's context.
- **Cancel** sets the GEE state `cancelled`; the handler checks it every 2 seconds and stops the
  process (SIGTERM, SIGKILL after 10 s). Users with `job_runner_execute` cancel their own runs,
  `job_runner_admin` any run.
- **Studio API** below `/pimcore-studio/api/job-runner`; **pages** *Jobs* (list, start, create,
  edit, delete) and *Runs* (list, details with log, refreshed every 3 s while a run is running).
- Demo command `job-runner:demo` for trying it out.

## Rationale

- An own process instead of running the command inside the worker: memory, fatal errors and
  `exit()` of a command do not hit the worker; cancelling is a signal.
- Log file instead of the GEE log (text column in the database): output of any length without
  database load, next to Pimcore's other logs.
- The allow list prevents users who may define jobs from running arbitrary commands
  (`doctrine:*`, `cache:*`, …).

## Alternatives considered

- **Sharing Pimcore's transport `pimcore_generic_execution_engine`** - a long job would hold up
  Studio's own background jobs.
- **Running the command in the worker process** (`Application::run()`) - no clean cancel; memory
  leaks and crashes would hit the worker.

## Consequences

- Every installation needs a worker `messenger:consume job_runner`, otherwise runs stay *running*.
- Log files grow with the runs; clean-up follows with the retention rules of a later stage.

## References

`src/{Definition,Execution,Run,Controller,Command}/`, `src/DependencyInjection/`,
`assets/studio/js/src/{jobs-page,runs-page,shared}.tsx`.
