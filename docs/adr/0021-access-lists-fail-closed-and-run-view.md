# ADR-0021: Access lists fail closed, runs are returned through an explicit view

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-19 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

An external review of the hardening of ADR-0019 found two ways around the access rules:

- **Access lists that lose their entries open the job.** An empty access list means "everyone with
  the permission" (ADR-0006). Definitions of the configuration and imports name users and roles
  by name; names that do not exist on the system were dropped. `access: { execute: [finance_admins] }`
  on a system without that role became `execute: []` - a job limited to one role was open to all
  executors. The configuration did not even report it, and the import saved the definition before
  the user saw the warning. The export had the same effect for users and roles deleted after the
  definition was saved: their ids were left out.
- **The command line was not masked.** ADR-0019 returns the command line with its arguments only
  to definers. The implementation put the masked value before a spread of the run
  (`['command' => $name, ...$run]`), so the run's own `command` replaced it again. The functional
  test that asserts the masking existed but had never run (no registered Pimcore locally).

## Decision

- **Unresolved names stay with the definition.** `DefinitionTransfer::import()` returns what it
  could not resolve in access lists separately and keeps it as `accessUnresolved` (per list). Ids
  are checked too (`#<id>` if there is no such user or role). An access list **limits** the job if
  it has ids *or* unresolved names; unresolved names admit nobody. "Everyone" is only a list that
  was empty as written.
- **Configured definitions** (YAML) keep working: the list admits the entries that exist, with
  none left only definers and job runner admins see and start the job. The schedule goes on - a
  missing role must not stop a nightly job. The repository logs an error (once per process and
  definition) and the editor shows a warning with the names. As soon as the names exist, the limit
  resolves by itself.
- **Imports are refused as a whole** if any access list names something unknown
  (`job-runner.error.import-access-unknown` with the names); all entries of a file are validated
  before the first one is saved. Unknown recipients of loggers and an unknown input object stay a
  warning - they open nothing.
- **Exports keep the limit:** ids without a user or role are written as `#<id>`, unresolved names
  as they are. Importing such a file is refused until it is corrected.
- **Runs leave the API through `RunView`:** an explicit list of fields, the command line by the
  viewer's right to define jobs. A field added to the run's data is not published unless it is
  added there. A unit test covers the masking, so it is checked without a Pimcore installation.
- Local runs of the functional tests are possible now (registered test instance, see
  `tests/ci/run-local.sh`); a change is done when they pass, not when only the unit tests do.

## Rationale

An access rule must not get weaker because data is missing. The cheapest correct model keeps the
missing entries instead of guessing the intent, and treats "there was something here" as a limit.

## Alternatives considered

- **Deactivating a configured job with unresolved names** (the review's proposal): also stops its
  schedule; a role that is created a deployment later would silently pause production jobs.
  Limiting access is enough to close the hole.
- **Importing with the job limited to definers:** leaves definitions in the store that look
  restricted for reasons nobody sees later; refusing keeps the store free of unresolved names.
- **A separate "restricted" flag** instead of keeping the names: loses the information needed to
  resolve the limit automatically and to show what is missing.

## Consequences

- Deployments that configure access by role name must create the roles; until then the affected
  jobs are limited and the log says so.
- Imports between systems need the users and roles of the access lists on the target system (or
  an edited file).
- New fields of a run reach the UI only through `RunView::FIELDS`.

## References

`src/Definition/DefinitionTransfer.php`, `src/Definition/JobDefinition.php` (`limits()`),
`src/Definition/JobDefinitionRepository.php`, `src/Run/RunView.php`,
`src/Controller/JobRunnerController.php` (`importDefinitions()`, `forUser()`),
`tests/Unit/RunViewTest.php`, `tests/Functional/JobRunnerControllerTest.php`.
