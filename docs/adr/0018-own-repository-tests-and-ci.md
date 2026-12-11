# ADR-0018: Own repository, tests in the bundle, CI matrix

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-11 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

The bundle was developed inside the application that first used it; its tests lived there and ran
with that application's kernel, data model and configuration. For the publication as open source it
needs its own repository, tests that run without that application, and a CI that proves the
promised compatibility (MySQL 8 and MariaDB).

## Decision

- **Own repository** `itspirit/pimcore-job-runner-bundle`, started with a fresh first commit (no
  history of the host application); further development happens there. The decisions so far are in
  the ADRs 0001-0017.
- **Tests in the bundle** (`tests/Unit`, `tests/Functional`, namespace `Itspirit\JobRunnerBundle\Tests`),
  run with PHPUnit (`phpunit.xml.dist`) from a Pimcore app that has the bundle installed - the
  kernel is the app's (`KERNEL_CLASS=App\Kernel`). The data object class they need is created by
  the tests (`TestClass`, one mandatory field `code`).
- **Test app = Pimcore skeleton** (public on Packagist), created by `tests/ci/setup-app.sh`: the bundle
  as symlinked path repository, Doctrine messenger transport instead of RabbitMQ, OpenSearch for
  Studio's search index, server version from `DB_SERVER_VERSION`.
- **CI** (GitHub Actions): the Studio plugin (types, build, committed archive up to date) and a
  matrix PHP 8.4/8.5 x MySQL 8.4/MariaDB 10.11/MariaDB 11.4 with code style, phpstan (level 5), unit
  and functional tests. `tests/ci/run-local.sh <db image>` runs the same locally with Docker.
- **Product registration:** Pimcore 2026 does not boot without a registered product key bound to an
  instance identifier and encryption secret - there is no exception for tests. The CI reads the
  three values from repository secrets; without them (pull requests from forks) only code style,
  phpstan and unit tests run. Locally they are passed on from the environment, never stored.
- Assertions do not depend on the key order of JSON objects: MySQL sorts the keys of stored JSON,
  MariaDB keeps their order.

## Alternatives considered

- **Own minimal test kernel in the bundle:** a Pimcore kernel needs much configuration (Studio,
  search index, messenger, security); the skeleton is what users install anyway.
- **Unit tests and lint only in the CI:** the MariaDB promise would rest on manual checks.
- **Taking over the history (subtree split):** carries internal ticket numbers and commits of the
  host application; the ADRs keep the reasons.

## Consequences

- A contributor without a product key runs only the unit tests; the functional tests run in the CI
  of the repository.
- The host application no longer runs the bundle's tests in its own suite.
