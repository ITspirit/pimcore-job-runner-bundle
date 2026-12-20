# Architecture Decision Records

Decisions about the Job Runner bundle. Copy [0000-template.md](0000-template.md) to the next free
number and add it here, in the same commit as its implementation. An accepted ADR is never
rewritten - a new one supersedes it.

| ADR | Title | Status | Date |
|---|---|---|---|
| [0001](0001-job-runner-bundle.md) | Job Runner: open-source bundle for background jobs in Pimcore Studio | Accepted | 2026-12-10 |
| [0002](0002-console-command-execution.md) | Running console commands | Accepted | 2026-12-10 |
| [0003](0003-parameters-and-input-objects.md) | Start parameters, presets and DataObject classes as input | Accepted | 2026-12-10 |
| [0004](0004-progress-warnings-and-results.md) | Progress, warnings and results of runs | Accepted | 2026-12-10 |
| [0005](0005-schedules-limits-and-notifications.md) | Schedules, limits, watchdog and notifications | Accepted | 2026-12-10 |
| [0006](0006-access-configuration-and-transfer.md) | Access per job, jobs in the configuration, export and import | Accepted | 2026-12-10 |
| [0007](0007-typed-parameters-and-element-context.md) | Typed start form fields, element context menu, event at the end of runs | Accepted | 2026-12-10 |
| [0008](0008-job-classes.md) | Job classes - steps inside the workers, elements in parallel | Accepted | 2026-12-10 |
| [0009](0009-follow-up-jobs-and-executors.md) | Follow-up jobs, shell commands, webhooks and messages | Accepted | 2026-12-10 |
| [0010](0010-navigation-groups-and-shortcuts.md) | One tab from the left sidebar, groups and navigation shortcuts | Accepted | 2026-12-10 |
| [0011](0011-start-for-selected-objects.md) | Start job classes for the objects selected in a listing | Accepted | 2026-12-10 |
| [0012](0012-loggers.md) | Loggers instead of the notification setting | Accepted | 2026-12-11 |
| [0013](0013-active-jobs.md) | Active and inactive jobs | Accepted | 2026-12-11 |
| [0014](0014-run-cleanup-per-job.md) | Run clean-up per job, deleting runs by hand | Accepted | 2026-12-11 |
| [0015](0015-job-runner-menu.md) | One Job Runner menu in the left sidebar and the main navigation | Accepted | 2026-12-11 |
| [0016](0016-review-security-performance-compatibility.md) | Review fixes: security, performance, MariaDB | Accepted | 2026-12-11 |
| [0017](0017-console-start-and-run-end-per-user.md) | Starting jobs from the console, end of runs only to the starter | Accepted | 2026-12-11 |
| [0018](0018-own-repository-tests-and-ci.md) | Own repository, tests in the bundle, CI matrix | Accepted | 2026-12-11 |
| [0019](0019-audit-security-performance-robustness.md) | Audit fixes - security, performance, robustness | Accepted | 2026-12-15 |
| [0020](0020-vulnerability-handling-and-supply-chain.md) | Vulnerability handling, supported versions and supply chain | Accepted, in part superseded by 0024 | 2026-12-15 |
| [0021](0021-access-lists-fail-closed-and-run-view.md) | Access lists fail closed, runs are returned through an explicit view | Accepted | 2026-12-19 |
| [0022](0022-one-order-for-values-and-what-leaves-the-system.md) | One order for start values; what the bundle logs, mails and registers by default | Accepted | 2026-12-19 |
| [0023](0023-resumable-run-reports-chain-lock-upload-quota.md) | Reports of a run's end can be resumed; chain limit under a lock; upload quota | Accepted, in part superseded by 0026 | 2026-12-19 |
| [0024](0024-verified-releases-signed-tags-sboms-vex.md) | Verified releases - reproducible plugin archive, signed tags, three SBOMs, VEX | Accepted | 2026-12-19 |
| [0025](0025-strict-access-schema-upload-names-starter-check.md) | A strict schema for access lists; bounded upload names; `starterMay()` denies what it cannot decide | Accepted | 2026-12-19 |
| [0026](0026-report-guarantees-as-they-are.md) | The report of a run's end - guarantees as they are, retries for failed parts, no limit by start time | Accepted | 2026-12-19 |
| [0027](0027-release-pipeline-least-privilege-and-checked-inputs.md) | Release pipeline with separated permissions; checks that cannot pass on missing input; key rotation and old releases | Accepted | 2026-12-19 |
