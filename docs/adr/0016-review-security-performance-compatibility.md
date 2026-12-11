# ADR-0016: Review fixes - security, performance, MariaDB

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-11 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

An independent review of the bundle before its publication looked at security, performance and
compatibility. Its main findings: start values could add options to a command, elements and folders
were resolved without a permission check, `RunRepository::report()` used MySQL-only JSON SQL, the
watchdog failed runs that were only waiting in the queue, the run list read every column (the
serialized job with all selected elements) and one error query per run, and the run name came from
a column (`jobName`) older Pimcore versions do not have. The bundle must run on MariaDB as well as
on MySQL 8.

## Decision

**Security**
- `CommandLine::build()` puts options first, then `--`, then the positional arguments;
  `--no-interaction` comes before the definition's arguments. A value starting with `-` stays a value.
- `JobStarter` checks `view` on elements and folders the starting user entered (not on the
  definition's own values, not for starts without a user - schedules, follow-ups).
- `canExecute()` also needs `job_runner_view` (the runs page needs it).
- `/definitions` leaves out `arguments`, parameter overrides, loggers and access lists for users
  without `job_runner_define`/`job_runner_admin` - the start form gets what it needs from `/form`.
- Webhook URLs are logged without their query.
- Not fixed, documented (README *Security notes*): parameters are not secret (stored in the run,
  visible on the command line); the run-ended Mercure message goes to Studio's common topic (ids
  and state only).

**Compatibility**
- `report()` reads the context `SELECT … FOR UPDATE` in a transaction and merges in PHP - no
  `CAST(? AS JSON)`/`JSON_ARRAY_APPEND` differences between MySQL and MariaDB. The remaining JSON
  SQL (`JSON_EXTRACT`, `JSON_UNQUOTE`, `JSON_SET`, `JSON_MERGE_PATCH`, `JSON_REMOVE`,
  `JSON_LENGTH`) exists in both; numbers are bound with `CAST(? AS SIGNED)`. Checked against MySQL
  8.4, MariaDB 10.11 and 11.4.
- The run name is stored in the context (`name`), the `jobName` column is not used.
- The API is registered below `%pimcore_studio_backend.url_prefix%`, the frontend uses
  `appConfig.apiPrefix` - a changed Studio API prefix keeps working.

**Robustness**
- Handlers count `handling` (+1/-1) in the context and set the heartbeat; the watchdog fails a run
  only if a worker handles it and its heartbeat is older than 5 minutes, or if no worker handled it
  for 24 hours (`LOST_AFTER`). A webhook moves the heartbeat ahead by its timeout (an hour without one).
- `definition`, `name`, `timeout` and `chainDepth` go into the engine job's environment data, which
  is stored before the first message is dispatched: handlers read the timeout from there,
  `RunNotifier` fills a missing definition from it (a run that ended before the starter wrote the
  context).
- Symfony Process keeps no copy of the command's output (`disableOutput()`); it goes to the log only.

**Performance**
- Run list and details read explicit columns, the context without the listing selection
  (`JSON_REMOVE`, only its count), and the errors of a page in one query.
- The run list pauses its auto reload while the browser tab is hidden and reloads at the end of a
  run (Mercure); the overview and the run details reload only when visible.
- Clean-up reads all ended runs in one query and groups them by job in PHP.
- The input object list of the start form pages through the listing until it has 500 objects the
  user may see.

**Clean-up and uploads**
- Logs and result folders whose run no longer exists (e.g. removed by the engine's own clean-up) are
  deleted by the maintenance task after a day.
- Uploads have no own size limit (PHP's `upload_max_filesize`/`post_max_size`) and are deleted after
  30 days, independent of `keep_days` (now only for runs of deleted jobs).

**Not fixable in the bundle, documented** (README *Operation*): the Generic Execution Engine stops
all messenger workers after a step run once (and on errors with `stop_on_first_error`) - workers
need an automatic restart; long job steps must report to keep their heartbeat; the parallel limit
and schedules need a shared lock store with workers on several hosts.

## Alternatives considered

- **Checking the database platform and keeping MySQL-specific SQL for MySQL:** two code paths to
  test; the row lock in `report()` costs little (one run, short transaction).
- **Own upload size limit:** not needed yet, PHP's limit applies anyway.
- **Encrypting parameter values:** they still end up on the command line; secrets belong in the
  environment or a credential store.
- **A Mercure topic per user:** Studio subscribes to its common topic only; the message carries no
  sensitive data.

## Consequences

- Command lines change from `cmd pos --opt` to `cmd --opt -- pos` - commands see the same input.
- Runs started before this change have no `name` in their context and show without a name.
- A run now fails 24 hours after it was queued if no worker picks it up.
