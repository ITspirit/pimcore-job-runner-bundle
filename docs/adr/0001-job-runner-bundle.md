# ADR-0001: Job Runner - open-source bundle for background jobs in Pimcore Studio

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

For background jobs (exports, imports, clean-ups, any console command) Pimcore had the *Process
Manager* (`elements/process-manager-bundle`, ExtJS, GPL-3.0). It is not developed any further; its
Studio successor *Job Manager* is only available commercially in the Pimcore Store. A free
alternative is wanted: an appealing Studio UI, clear information about every run, simple
configuration, roles - and no hand-written UI "callbacks" per job, the most laborious part of the
old bundle.

## Decision

- A new bundle **Job Runner**: composer package `itspirit/pimcore-job-runner-bundle`, namespace
  `Itspirit\JobRunnerBundle`, license **MIT**, publisher **SP Consult GmbH** (GitHub organisation
  *itspirit*). Written from scratch, no code of the Process Manager.
- **Neutral names** with no reference to a company or project: bundle class `JobRunnerBundle`
  (config key `job_runner`, assets `/bundles/jobrunner`), permissions `job_runner_view`,
  `job_runner_execute`, `job_runner_define`, `job_runner_admin` (category "Job Runner", created by
  the bundle's installer), translation keys `job-runner.*`; code, README and ADRs in English.
- **Foundation is Pimcore's Generic Execution Engine (GEE)**: a run is a GEE job run.
- **Job definitions in Pimcore's settings store**, so they can be moved between systems like other
  settings store entries.
- First executor: **console commands**; later PHP job classes with steps, shell processes,
  HTTP/webhooks, messenger messages and job chains.
- Input forms are **generated**: from the arguments and options of the command and from a
  **DataObject class** (presets as objects).
- Own **main menu "Job Runner"** in Studio (overview, jobs, runs).
- Built in stages; this ADR covers stage 0: bundle, installer with permissions, Studio menu.

## Rationale

- The GEE already provides runs, states, progress, cancelling and Studio's display of background
  jobs - no need to rebuild them.
- Settings store instead of an own table: definitions are few, small records.
- Generated forms avoid UI code per job.
- MIT allows free use in commercial projects; neutral names keep the bundle independent of the
  project it was started in.

## Alternatives considered

- **Buying the Job Manager** - not free, cannot be published.
- **Porting the Process Manager** - Studio has no ExtJS; GPL-3.0 would fix the license.
- **Own run table and messenger instead of the GEE** - more independent of Pimcore internals, but
  no integration into Studio's background jobs and more code.
- **Doctrine entity for definitions** - only if the settings store turns out to be insufficient.
- **Menu below *System*** - the Job Runner is also meant for editors.

## Consequences

- Parts of the GEE are not a documented public API: keep the dependency narrow and check it after
  Pimcore updates.
- A worker for the Job Runner's queue is needed (from stage 1, ADR-0002).

## References

`src/JobRunnerBundle.php`, `src/Installer.php`, `assets/studio/`, `README.md`.
