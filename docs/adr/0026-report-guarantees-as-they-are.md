# ADR-0026: The report of a run's end - guarantees as they are, retries for failed parts, no limit by start time

| | |
|---|---|
| **Status** | Accepted - supersedes in [ADR-0023](0023-resumable-run-reports-chain-lock-upload-quota.md) the statements "follow-up jobs are started exactly once", "a part is noted also if it failed" and the 24-hour window |
| **Date** | 2026-12-19 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

A second external review of ADR-0023 found:

- **"Exactly once" for follow-up jobs was too strong.** The check "did this run start that job
  already" read the index row, which the starter writes *after* the engine created the run. A
  process dying in between left a follow-up run nobody knew of; the resumed report started another
  one. That matters for follow-up jobs that export, order, pay or write to an ERP.
- **Reports were only taken up again for runs *started* within 24 hours.** A run of two days whose
  worker died while reporting, or a maintenance task that did not run for a day, lost the report.
- **A part that failed was noted as done** ("repeating it would fail again"). That is wrong for
  what fails most often: a mail server or Mercure hub that is not reachable for a moment.

## Decision

**What a follow-up run follows is stored with the run itself.** `previous` goes into the job's
environment data, which the engine writes in the statement that creates the run.
`RunRepository::followUpStarted()` asks the index row first and, without one, the runs created
after the previous run that have no row or no `previous` (`JSON_EXTRACT` on `serializedJob`); a run
found this way gets its row. There is no moment any more in which a follow-up run exists and
cannot be found.

**The guarantee, stated as it is:** for each run and follow-up job, **one follow-up run is
created**. Not guaranteed is that its command *takes effect* once: a worker that dies in it leaves
its work half done, and a user may repeat the run.
**Follow-up jobs that write to other systems should be idempotent** (README).

**A failed part is tried again.** `RunNotifier` notes a part only when it succeeded. If a part
failed, the report stays open and the maintenance task takes it up after 10 minutes, at most
`REPORT_ATTEMPTS` (3) times in all; parts that succeeded are not repeated. What failed is stored
with the run (`reportFailed`) and shown in Studio; when the attempts are used up, the run's log and
the application log say so, and `reportFailed` stays. The states of a part:

| State | Seen as |
|---|---|
| succeeded | noted in `reportParts`, never repeated |
| failed, to be tried again | named in `reportFailed`, report open |
| given up | `reportFailed` stays, line in the run's log, `reportDone = 0` |
| refused by policy (e.g. `email_domains`) | no failure: a line in the log (ADR-0022) |

There is no button to report again by hand in version 1.

**Open reports are found by the end of the run:** `unreported()` and `abandonedReports()` no longer
look at when the run was created, but at its report state and when the run last changed, within
`REPORT_MAX_AGE` (30 days). So that this does not report an installation's history, the rows
written for existing runs (installation, migration) count as reported if the run ended more than
a day ago.

## Rationale

The check must read what is written atomically with the thing it checks for - anything written
later leaves a gap, however small. Stating the guarantee one level lower ("created once") is what
the bundle can keep; "takes effect once" is a property only the job itself can have.

Three attempts in half an hour cover a restart of a mail server; a longer outage is an incident
somebody has to look at anyway, and then the run says what is missing.

## Alternatives considered

- **Reserving the follow-up before starting it** (row first, then the run): turns "possibly twice"
  into "possibly never" - worse for a chain.
- **A unique idempotency key in the engine's table:** the table belongs to Pimcore.
- **Retrying failed parts with backoff for hours, distinguishing temporary from permanent errors:**
  loggers throw what their transports throw; classifying that reliably is a project of its own.
  Permanent failures cost two more attempts.
- **No age limit for open reports at all:** an old, forgotten report would send mails about a run
  from months ago after a long outage.

## Consequences

- A logger may now be called up to three times for a run if it fails - it must tolerate that.
- The fallback query is a range scan on the engine's table (runs created after the previous run
  that have no index row or no previous run) at each start of a follow-up job.
- `Run` in the API has the field `reportFailed`.

## References

`src/Run/RunRepository.php` (`followUpStarted()`, `unreported()`, `abandonedReports()`,
`backfillSql()`), `src/Run/RunNotifier.php` (`part()`, `complete()`), `src/Execution/JobStarter.php`,
`src/Maintenance/MaintenanceTask.php`, `tests/Functional/RunReportTest.php`.
