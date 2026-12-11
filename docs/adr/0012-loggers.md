# ADR-0012: Loggers instead of the notification setting

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-11 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

Supersedes the notification part (`notify`) of [ADR-0005](0005-schedules-limits-and-notifications.md).

## Context

ADR-0005 gave a job one notification setting: when (errors / always / never), Studio users and
roles, e-mail addresses and an application logger entry; the starter was always notified. In use
more was wanted: different reactions for different outcomes (e.g. an e-mail only on errors, a log
file always), own e-mail texts, logging into the application's log files, and a way to stop after
the first matching reaction.

## Decision

- **Definition `loggers`**: an ordered list of blocks, run at the end of a run (where the
  notification ran - once per run, `RunNotifier`). Each block has:
  - `states`: run end states it reacts to (`finished`, `finished_with_errors`, `failed`,
    `cancelled`; none = all),
  - `level`: minimum level (`info`, `warning`, `error`): the block reacts only if the run has
    entries of at least that level (info: always) and passes on the log lines of that level and
    above (the last 200). Levels of log lines: `!` = error, `! Warning: ` = warning, other lines
    info; a failed run counts as error, warnings make it warning;
  - `stop` and `stopStates`: when the block reacted and the run ended in one of `stopStates`
    (none = any end), the blocks after it do not run - e.g. an e-mail on errors that ends the list
    only for failed runs.
- **Types**: `notification` (Studio: the starter and/or users and roles), `email` (to, subject,
  headline, text with placeholders `{job}`, `{run}`, `{state}`, `{user}`, then summary, command and
  log lines), `console` (the worker's output), `application_logger` (one entry with summary and
  lines, if the bundle is enabled), `monolog` (a channel: summary at the run's level, every line at
  its level).
- **No own file logger**: Monolog channels instead - where they write (file, rotation, other
  handlers) is application configuration. The bundle adds its own channel `job_runner`; a compiler
  pass collects all `monolog.logger.*` services for the notifier and the editor.
- **Compatibility**: definitions with `notify` and without `loggers` (stored, configured,
  exported) are read as loggers: the starter's notification, plus - unless `never` - recipients,
  e-mails and the application logger for the old `when` (errors = finished with errors / failed).
  No logger configured at all = the starter's notification, as before.
- **Studio**: follow-up jobs move to the *Execution* tab; a new tab *Loggers* after it with the
  blocks (drag by the handle or arrows to reorder, add by type).

## Rationale

- One list with conditions covers the old cases and the new ones without special fields per case;
  the order plus `stop` expresses "first matching wins".
- Running the loggers at the end keeps one place that knows the final state and all lines; writing
  live would have to hook every writer (handler, job steps, commands in child processes).
- Log files belong to the application's logging setup; Monolog channels give that for free and stay
  overridable per environment.

## Alternatives considered

- **A file logger with a path in the definition** - rejected, storage location, rotation and
  permissions are operations matters; a Monolog channel does it.
- **Live logging during the run** - not now; the end-of-run summary covers the wanted reports.
- **Keep `notify` next to the loggers** - rejected, two places for the same thing.

## Consequences

- The definition key `notify` is no longer written; old data keeps working when read.
- Console and channel loggers write once at the end of a run, not while it runs.
