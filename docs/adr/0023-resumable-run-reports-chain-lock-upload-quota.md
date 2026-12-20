# ADR-0023: Reports of a run's end can be resumed; chain limit under a lock; upload quota

| | |
|---|---|
| **Status** | Accepted - superseded in part (guarantee for follow-up jobs, failed parts, 24-hour window) by [ADR-0026](0026-report-guarantees-as-they-are.md) |
| **Date** | 2026-12-19 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

The external review (see ADR-0021) found three weaknesses in what ADR-0019 built:

- **Reports could be lost.** The end of a run was claimed by setting `notified` in the run's
  context *before* anything was done. A worker that died after that - during the Studio message, a
  follow-up job, a mail - left a run that looked reported: follow-up jobs and loggers never ran,
  and the maintenance task, which only looks for unclaimed runs, never noticed. (ADR-0019 said the
  maintenance task repairs "what a crash between end and report left" - true only for a crash
  before the claim.)
- **The limit of 100 runs per chain was not atomic:** counting and starting were separate steps, so
  runs of one chain ending at the same time on several workers could pass it together.
- **Uploads:** the limit of 50 uploads per user and day was counted by reading every upload
  folder, and two parallel requests could both pass it. There was no limit for the size of a file
  besides PHP's, none for the space of all uploads, and no way to restrict the type of file.

## Decision

**Report state in the index table** (`job_runner_run`): `reportClaimed` (when the report was last
begun), `reportAttempts`, `reportParts` (parts done) and `reportDone`.
- `RunRepository::claimReport()` takes the report if the run has ended, the report is not complete
  and nobody began it within the last 10 minutes (`REPORT_RETRY_AFTER`); it returns the parts
  already done. One statement, so only one worker gets it.
- `RunNotifier::notify()` notes each part when it is through (the Studio message, each logger) -
  also if it failed with an exception, which is logged and would fail again. Then the report is
  marked complete.
- The maintenance task takes reports that were begun and not completed and does the missing parts;
  after 3 attempts (`REPORT_ATTEMPTS`) it gives up and says so in the run's log and the
  application log - a report that kills its worker every time must not do so forever.
- **Guarantees:** every part runs at least once. A mail may be sent twice if the worker died while
  sending it. **Follow-up jobs are started exactly once**: the index table stores the previous run
  of a run, and `FollowUpStarter` starts a follow-up job only if the run has not started that job
  yet.
- A run that ended before its starter wrote the index row (a fast worker) gets the row from
  `claimReport()`; the starter completes it.

**Chain lock:** `FollowUpStarter` counts the runs of the chain, checks "already started" and starts
the job under one Symfony lock per chain (`job-runner-chain-<first run>`).

**Uploads:**
- A table `job_runner_upload` (token, owner, size, time) for the quota: counting is one indexed
  query. Ownership stays with the upload's folder (ADR-0019).
- Counting and storing happen under a lock, so parallel requests cannot pass a limit together.
- `job_runner.max_upload_size` (MB, default 100) and `job_runner.uploads_total_size` (MB, default
  5000; uploads are deleted after 30 days); 50 uploads per user and day as before.
- `#[JobParameter(type: JobParameter::FILE, fileTypes: ['csv', 'xlsx'])]` restricts the file name
  extension. Checked when uploading for a job's field and again when the job starts.

**Migration** `Version20261219000000` adds the columns and the table to installations of the first
index table and takes over what the runs say (`notified`, `previous`), so nothing is reported
twice after the update.

## Rationale

"Claim, then work" loses work when the worker dies; "work, then mark" repeats it when two workers
come at once. A claim with a time limit plus per-part notes gives both: one worker at a time, and
unfinished work is visible and resumed. An outbox table of its own would hold the same four
values per run - the index table already has one row per run.

## Alternatives considered

- **A messenger message per report part** (the queue as outbox): at-least-once delivery too, but
  the bundle's transport has no retries by design (a job is not repeated automatically), and
  failures would be less visible than in the run's log.
- **A unique key (previous, definition) instead of the check under the lock:** the index row is
  written after the engine created the run; the key would refuse the row, not the run.
- **Per-user upload folders instead of a table:** makes the per-user count cheap but not the total
  size, and changes the tokens of existing uploads.

## Consequences

- Updates run the bundle's migrations (README: Operation).
- With workers on several hosts the lock store must be shared (as for the parallel limit).
- Uploads stored before this version are not counted for the quota.
- A logger must tolerate being called twice for a run in the rare case of a dying worker.

## References

`src/Run/RunRepository.php` (`claimReport()`, `reportPartDone()`, `unreported()`,
`followUpStarted()`, uploads), `src/Run/RunNotifier.php`, `src/Execution/FollowUpStarter.php`,
`src/Maintenance/MaintenanceTask.php`, `src/Migrations/Version20261219000000.php`,
`src/Controller/JobRunnerController.php` (`upload()`), `tests/Functional/RunReportTest.php`.
