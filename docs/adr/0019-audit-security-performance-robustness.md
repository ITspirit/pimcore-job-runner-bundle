# ADR-0019: Audit fixes - security, performance, robustness

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-15 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

A second review before the first release (after ADR-0016) looked at the whole bundle. Its main
findings:

- **Security:** runs and logs showed the complete command line with the definition's fixed
  arguments to users without `job_runner_define`, although `/definitions` hides them. The
  state-changing API had no CSRF protection besides Studio's session cookie. Follow-up jobs started
  without checking the follow-up job's access list. `allowed_commands` matched command aliases, and
  a broad pattern could allow `job-runner:start` (starts any job without permission checks). The
  webhook log kept credentials in the URL and the beginning of the answer. Uploads belonged to no
  one and had no limit. Follow-ups were limited in depth only (a job following itself twice: 2^10
  runs).
- **Performance:** run list, counts, parallel limit and clean-up filtered on the JSON context of
  the engine's table (`JSON_EXTRACT(context, '$.definition')`), which no index covers - every
  reload read every run. Each element of a job class step wrote the run's context under a row lock.
  The run list reloaded with `setInterval` (overlapping requests) and counted all runs every time,
  the overview loaded 200 runs to count errors (wrong beyond 200 runs a day). Definitions were read
  one query each.
- **Robustness:** an exception after the end of a run was claimed (follow-ups, loggers) stopped the
  worker and the report was lost for good; maintenance stopped at the first failing run. Logs had no
  size limit and split lines at pipe chunk borders. A killed worker left its command running.

## Decision

**Security**
- The command line with arguments is returned only to definers and admins; others get the command
  name (`command` = `commandName`). The run log's start line names the command without arguments;
  the e-mail logger shows the command name.
- Requests of the API other than GET/HEAD must carry `X-Requested-With: XMLHttpRequest`
  (`RequestGuardSubscriber`, 403 otherwise). The plugin sends it; another site cannot without a
  CORS preflight.
- Follow-up jobs of a run with a starter start only if the starter may start them (`canExecute()`),
  otherwise the run's log says why. A chain stops after `MAX_DEPTH` (10) jobs in a row and after
  `MAX_CHAIN_RUNS` (100) runs in all; `next` lists each job once per "when", `followUps()` each job
  once.
- `allowed_commands` matches command names only (no aliases); `job-runner:start` is never allowed.
- Webhooks: the URL is logged as scheme, host, port and path; the answer only with `log_response:
  true` (its first 2000 characters, the rest is not read).
- Uploads note their uploader; a start with an upload the starter gave must be the starter's own.
  Executors upload only for a job they may start that has a file field (`?definition=`), definers
  also without one (default values); at most 50 uploads per user and day.
- `/definitions` also leaves out presets for non-definers (the start form gets them from `/form`).
- Optional `job_runner.email_domains`: e-mail loggers may only send there.
- Caps: 10,000 selected objects per start, 20 pages of input objects per start form, 5,000 runs per
  "delete runs" request (`more: true` - again for the rest).

**Performance**
- Own index table `job_runner_run` (id, definition, ownerId, created, chain) with indexes and a
  foreign key to the engine's table (`ON DELETE CASCADE`, like Studio's own tables). Written by
  `JobStarter` under the start lock, created and filled by the installer and by the migration
  `Version20261215000000` for existing installations. Lists, counts, the parallel limit,
  clean-up, the overview and chains use it.
- `GET /runs?count=0` leaves out the total - automatic reloads do not count; `GET /overview`
  returns counts and a few runs of each kind (no client-side counting).
- Job class elements share one `JobContext` per worker and run: progress is written at most once a
  second, warnings and results at the end of their element; the progress of a finished run is set
  complete when it ends. Warnings of commands are written with the next flush, too. Handlers read
  the run's state with one column instead of reloading the engine's entity. Pimcore's runtime cache
  is cleared after each element.
- Definitions are read in one query. Clean-up and deleting run in SQL per job, in chunks of 500,
  at most 2,000 runs per maintenance call.
- Frontend: reloads start after the previous one ended (`usePolling`), the run list aborts an
  outdated request, the log in the browser keeps the last 512 KB and renders only when it changes.

**Robustness**
- `RunNotifier::notify()` never throws: Studio message, follow-ups and every logger fail on their
  own. `WorkerSubscriber` catches errors. The maintenance task runs each part and each run on its
  own and reports ended runs of the last day whose end was not reported (5 minutes after their last
  change).
- `job_runner.max_log_size` (MB, default 100): a log stops there with a line saying so. Process
  output is written in whole lines (`LogLines`); polling sleeps 10 ms while the command writes.
- The watchdog stops a dead run's command if it still runs on the same host - only the process
  whose environment carries the run's id.
- The schedule tick moves its "checked" time after the starts; a repeated tick skips the jobs it
  already started.

## Rationale

- An own table is the only way to index the definition without changing the engine's table; the
  foreign key keeps it in step with deletions by the engine or Studio.
- A required header is the CSRF protection that needs no token handling in the plugin and keeps
  the API usable for scripts that set it.
- Containing every part of the report keeps workers alive; the maintenance task repairs what a
  crash between end and report left.

## Alternatives considered

- **Generated column on the engine's table:** changes a table the bundle does not own.
- **CSRF token:** Studio does not provide one for plugin APIs; the header is equivalent for
  browsers.
- **Selection ids in the engine's environment data instead of the context:** the context is no
  longer rewritten per element, so the ids cost little; reruns keep reading them from the context.
- **Caching the command list across requests:** saves little (not on a polling path) and would need
  invalidation on deployments.

## Consequences

- Updates of existing installations run `bin/console doctrine:migrations:migrate
  --prefix=Itspirit\\JobRunnerBundle`.
- Scripts calling the API with POST/PUT/DELETE must send `X-Requested-With: XMLHttpRequest`.
- Webhooks that relied on the answer in the log need `log_response: true`.
- Reruns by another user of a run that used an upload need a new upload.

## References

`src/Run/RunRepository.php`, `src/Migrations/Version20261215000000.php`,
`src/EventSubscriber/RequestGuardSubscriber.php`, `src/Execution/LogLines.php`,
`src/Execution/FollowUpStarter.php`, `src/Maintenance/MaintenanceTask.php`,
`assets/studio/js/src/shared.tsx` (`usePolling`, `REQUEST_HEADERS`).
