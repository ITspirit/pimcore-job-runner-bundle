# Changelog

## [1.0.0-rc.1](https://github.com/ITspirit/pimcore-job-runner-bundle/releases/tag/v1.0.0-rc.1) - 2026-12-21

The first release candidate supports jobs defined by console commands and job classes.
It generates start forms from command input definitions and `#[JobParameter]` attributes.
Jobs support presets, input objects, schedules, parallel limits, timeouts, a watchdog,
clean-up, loggers, follow-up jobs, shell, webhook and message executors, and per-job access.
Users can start jobs from the Job Runner menu, context menus and listing selections in Studio
or from the console (`job-runner:start`). Jobs can be imported and exported as YAML and JSON.
Supported databases include MySQL 8 and MariaDB 10.11+.
See [docs/adr](docs/adr/README.md) for the decisions behind it.

### Security

Hardening before the first release (ADR-0019, ADR-0020):

- Run commands with their arguments only for definers; CSRF header required for changing requests.
- Access lists naming users or roles that do not exist never open a job to everyone: configured
  jobs stay limited, imports are refused (ADR-0021).
- Shell commands are logged by name; `email_domains` is enforced before every mail; the demo
  commands and job class are only registered with `enable_demo_jobs` (ADR-0022).
- `access` has a strict schema (only the lists `view` and `execute`); a misspelt key of a configured
  job is a configuration error, an import with one is refused. `starterMay()` denies what it cannot
  decide. Upload names are cut to 120 bytes (ADR-0025).
- Fixed parameters are applied before values are checked and resolved (a fixed upload reaches the
  command as its path); `JobContext::effectiveParameters()`, `starter()`, `starterMay()`.
- Follow-up jobs check the starter's permission; chains limited to 100 runs.
- `allowed_commands` without aliases, `job-runner:start` never allowed.
- Webhook URLs logged without credentials, answers only with `log_response`.
- Uploads belong to their uploader and to jobs with a file field, 50 per user and day.
- Limits for log size, selections, input objects and bulk deletion; optional `email_domains`.
- `SECURITY.md`, Dependabot, `composer audit`/`npm audit` in CI, actions pinned to commits.
- Releases (ADR-0024): signed tags verified against `allowed_signers`, plugin archive rebuilt and
  compared byte for byte, three SBOMs, VEX document, build provenance. Support until 31 Dec 2029.
- Release pipeline in five jobs with separated permissions; the vulnerability check fails on a
  failed audit; retired signing keys and old releases; VEX per version; CI for Pimcore 2026.3 and
  2026.4 (ADR-0027).

### Performance

- Run index table `job_runner_run` (migration for existing installations).
- `/overview` endpoint, run list without counting on reload, polling without overlap.
- Job class elements write the run's state at most once a second.

### Robustness

- The report of a run's end (Studio message, follow-up jobs, loggers) is resumed if its worker
  died or a part failed (3 attempts, shown with the run); one follow-up run is created per run and
  job, the limit of a chain holds for parallel workers; runs of any duration are covered
  (ADR-0023, ADR-0026).
- Upload limits: size of a file, space of all uploads, file types per field; counted atomically.
