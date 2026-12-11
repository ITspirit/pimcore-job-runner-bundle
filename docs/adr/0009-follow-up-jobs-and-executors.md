# ADR-0009: Follow-up jobs, shell commands, webhooks and messages

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Stage 7b: jobs should form pipelines (B starts after A, depending on A's result), and besides
console commands (ADR-0002) and job classes (ADR-0008) run other programs, call other systems
(webhooks, e.g. a CI build) and dispatch messenger messages.

## Decision

- **Follow-up jobs**: a definition lists `next` entries `{job, when, passValues}`; `when` is
  `success` (finished), `error` (finished with errors, failed) or `always` - never after
  cancelling. They are started where the end of a run is reported once (`RunNotifier::notify()`,
  claimed per run), by `FollowUpStarter`: as the owner of the ended run, with its values (start
  form or input object fields) for parameters of the same name if `passValues`, else the defaults.
  The follow-up run stores `previous` and `chainDepth`; chains stop at 10. Errors (job missing,
  limit reached, input missing) are written to the ended run's log. No permission check: whoever
  may define the job decided it.
- **Executors from the configuration only**: `job_runner.shell_commands` (argv list),
  `job_runner.webhooks` (url, method, headers, body; secrets via `%env()%`) and
  `job_runner.messages` (class), offered as `shell:<name>`, `webhook:<name>`, `message:<name>` next
  to the commands. A definition cannot change them (no arguments for shell commands).
- **Shell commands** run like console commands in `RunCommandHandler` (process, log, cancel,
  timeout).
- **Webhooks and messages** run in `RunActionHandler` (one GEE step). A webhook logs status and the
  beginning of the answer; a status other than 2xx fails the run; the timeout of the definition
  limits the request. A message is created from the start form values - parameters are the
  `#[JobParameter]` attributes of the message class, constructor arguments of the same name
  (int/float/bool converted) - and dispatched on the default bus; the run ends when it is
  dispatched.

## Rationale

- Running programs and calling URLs from settings that Studio users edit would let them run
  anything or reach internal systems; the configuration is code, reviewed and deployed.
- Starting follow-ups where the end of a run is reported reuses the "exactly once" claim and
  covers every way a run ends (worker, watchdog).
- A message's outcome belongs to its own handler and transport; tracking it would couple the Job
  Runner to foreign handlers.

## Alternatives considered

- **Shell command lines / URLs in the definition** - see rationale; rejected for security.
- **Chains as own entity (pipeline with branches)** - more UI and state; a list per job covers
  "then" and "on error".
- **Waiting for a message's handler** - not possible in general (async transports, several
  handlers).

## Consequences

- Follow-up jobs with an input class need an input object and are not started (logged).
- A follow-up job is started even if its owner may no longer start it.

## References

`src/Execution/{FollowUpStarter,RunActionHandler,RunActionMessage,RunCommandHandler,CommandCatalog,JobStarter}.php`,
`src/Definition/JobDefinition.php` (`next`, `followUps()`), `src/Run/RunNotifier.php`,
`src/DependencyInjection/Configuration.php`.
