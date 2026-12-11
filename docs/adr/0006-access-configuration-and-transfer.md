# ADR-0006: Access per job, jobs in the configuration, export and import

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Stage 5: several teams share one system (not everyone may start or see every job), jobs that
belong to the code should be deployed with it, and jobs maintained in Studio should move between
systems (test → production).

## Decision

- **Access per definition**: `access.execute` and `access.view` (user and role ids). Rules:
  - start: `job_runner_execute` and - if anyone is listed to start - listed (directly or through a
    role); `job_runner_admin` may start every job;
  - see (job and its runs): `job_runner_define` / `job_runner_admin` always; otherwise
    `job_runner_view` and - if anyone is listed - listed to see or to start;
  - own runs stay visible; runs of deleted jobs only for definers and admins.
  The run list is filtered in SQL (own runs + runs of visible definitions), the run detail, log
  and file downloads, start, form, input objects and "run again" check the same rules.
- **Jobs in the configuration** (`job_runner.definitions`, by id): same keys as an export. They are
  merged into the definitions, win over a stored one with the same id, and are **read-only** in
  Studio (no edit, delete, presets, import over them) - marked *Configuration*.
- **Export / import** (`job_runner_define`): one job as JSON; import takes one or a list and
  replaces a job with the same id. Ids differ per system, so users/roles are written as **names**
  and the scheduled input object as **path**; import resolves them and lists what was not found
  (left out). The configuration accepts names/paths (and ids) the same way.

## Rationale

- Lists of users/roles per job are what Pimcore users know from element permissions; empty =
  no limit keeps existing jobs as they were.
- Configuration for jobs the code depends on (deployed, reviewed); settings store for jobs the
  customer maintains - both in one list.

## Alternatives considered

- **Own permission per job** (generated Pimcore permissions) - clutters the permission list.
- **Definitions only as YAML** - the customer could not maintain jobs in Studio.
- **Transfer via the settings store / a fixtures tool only** - ids of users, roles and objects
  would not match on the target system.

## Consequences

- Definers see all jobs: the permission to define jobs is the one to give carefully.
- A configured job's presets come from the configuration only.

## References

`src/Definition/{JobDefinition,JobDefinitionRepository,DefinitionTransfer}.php`,
`src/Controller/JobRunnerController.php`, `src/Run/RunRepository.php`,
`assets/studio/js/src/{jobs-page,definition-modal}.tsx`.
