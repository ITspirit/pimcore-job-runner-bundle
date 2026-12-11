# ADR-0008: Job classes - steps inside the workers, elements in parallel

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Stage 7: the classic Process Manager split large jobs into child processes. A console command
(ADR-0002) is one process; processing thousands of elements in parallel needs something else.
Pimcore's Generic Execution Engine (GEE) already has steps run once or for each selected element,
one messenger message per element.

## Decision

- **Job class** = a service implementing `JobInterface`, registered with `#[AsJob(name)]`
  (autoconfigured, tag `job_runner.job`). It is listed with the allowed commands; registering it is
  the permission (`allowed_commands` applies to console commands only).
- **Parameters** are its `#[JobParameter]` attributes (ADR-0007) plus `multiple`, `default`,
  `description` and type `bool`; there is no InputDefinition. Values are checked and resolved like
  command values (`CommandLine::values()`) and stored in the step configuration.
- **Steps** are the public methods with `#[JobStep]`, in their order, each a GEE step with
  `RunJobStepMessage` on the `job_runner` transport. `forEachElement` steps use the GEE's
  `FOR_EACH` mode over the elements `elements()` returned at the start; other steps run `ONCE`.
- **Errors**: an exception for one element becomes a warning (run "finished with errors"), the
  other elements go on; an exception in a step run once fails the run (GEE: stop on first error).
- **Progress** is counted by the Job Runner: total = number of step calls, set at the start, each
  call advances by one. Because several workers report on one run at the same time, `JobContext`
  no longer writes its state but adds to it in one SQL statement (`RunRepository::report()`:
  progress added, warnings/results appended, counters summed).
- **End of run**: the worker subscriber applies warnings and notifies when the GEE has ended the
  run (after the last message), not after every message.
- **Timeout** is checked before each step call; **cancel** is honoured by the GEE between messages
  and by `JobContext::cancelled()` inside long steps; the watchdog uses the heartbeat every report
  writes.

## Rationale

- Uses what the GEE offers (element fan-out, counting, step states) instead of own child
  processes; parallelism scales with the number of workers.
- Attributes keep the job self-describing like commands (ADR-0007).
- Adding up in SQL avoids lost updates without locks.

## Alternatives considered

- **Child processes per batch from a command** - process management, output collection and
  limits again; workers already exist.
- **Batches of elements per message** - fewer messages, but uneven progress and a failing element
  would affect its batch; can be added later as an option.
- **Job classes need `allowed_commands` too** - classes are written for the Job Runner, a second
  list adds nothing.

## Consequences

- Job steps run in the long-running worker processes: memory and Doctrine/Pimcore caches have to be
  minded (the workers' memory/time limits restart them).
- A step running longer than 5 minutes without any report is taken as dead by the watchdog.
- `elements()` runs in the request (or scheduler tick) that starts the job.

## References

`src/Attribute/{AsJob,JobStep}.php`, `src/Job/{JobInterface,DemoJob}.php`,
`src/Execution/{JobStarter,RunJobStepHandler,RunJobStepMessage,CommandCatalog}.php`,
`src/JobContext.php`, `src/Run/RunRepository.php` (`report()`), `src/EventSubscriber/WorkerSubscriber.php`.
