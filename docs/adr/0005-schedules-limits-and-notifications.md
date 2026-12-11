# ADR-0005: Schedules, limits, watchdog and notifications

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Stage 4 replaces system cron entries and the mails of the old process manager: jobs start on a
schedule, do not pile up, do not run forever, dead runs are noticed, old runs disappear, and
people learn about the end of a run.

## Decision

- **Definition** gets `schedule` (cron expression, active, preset name or input object id),
  `maxParallel` (default 1, 0 = unlimited), `timeout` (minutes, 0 = none) and `notify` (`errors` |
  `always` | `never`, recipients = user/role ids, e-mail addresses, application logger flag).
- **Schedules**: the Symfony Scheduler `job_runner` sends **one tick per minute**
  (`scheduler_job_runner`, own worker). The tick handler starts every active definition whose cron
  expression had a time since the last tick (kept in Pimcore's TmpStore) - once, also after a
  longer pause (no catch-up of every missed time). Scheduled runs have no user (system), the
  preset's values or the input object, and are marked `scheduled`. The schedule carries a lock
  against ticking twice with several workers. Cron expressions: `dragonmantank/cron-expression`
  (as used by the Scheduler).
- **Parallel runs**: queued and running runs of the definition are counted under a lock per
  definition (Symfony Lock) before starting; at the limit the start is refused (manual: message;
  scheduled: logged, skipped).
- **Timeout**: the handler stops the process and fails the run (log line + error).
- **Watchdog**: the handler writes a heartbeat into the run's context every 60 s; the Pimcore
  maintenance task `job_runner` fails running runs without heartbeat for 5 minutes and reports
  them. Queued runs (no heartbeat yet) are not touched; their message is handled later.
- **Clean-up**: the same task deletes ended runs older than `job_runner.keep_days` (default 30)
  with log and result files.
- **Notifications** (`RunNotifier`, after the worker handled or failed the step, or from the
  watchdog; once per run - a flag set atomically in the context): the user who started the run
  always gets a Studio notification (linked to the input object); per `notify`, users and the
  members of roles get one, the e-mail addresses a mail with the end of the log, and the
  application logger an entry (component `job-runner`) if `PimcoreApplicationLoggerBundle` is
  enabled. Texts in the recipient's language (translations `job-runner.notification.*`).

## Rationale

- A single tick reads the definitions each minute: changed schedules apply at once, without
  restarting a worker - one Scheduler entry per definition would be fixed at worker start.
- An own scheduler worker: a long job in the job worker must not delay the tick.
- Counting runs in the database needs no own bookkeeping that could get out of step.

## Alternatives considered

- **One RecurringMessage per definition** - needs a worker restart after every change.
- **System cron / `pimcore:maintenance` for schedules** - not available in containers without
  cron, maintenance runs only every few minutes.
- **Mercure toast at the end** - Studio's notifications already reach the bell live.

## Consequences

- Hosts running the workers need the two consumers; with several hosts the lock store must be
  shared (`framework.lock`).
- The duration in notifications includes the time a run waited in the queue.
- A run whose worker dies before the first heartbeat stays running until its message is
  delivered again (transport's redeliver timeout).

## References

`src/Schedule/`, `src/Execution/{JobStarter,RunCommandHandler}.php`, `src/Run/RunNotifier.php`,
`src/Maintenance/MaintenanceTask.php`, `src/EventSubscriber/WorkerSubscriber.php`,
`assets/studio/js/src/definition-modal.tsx`.
