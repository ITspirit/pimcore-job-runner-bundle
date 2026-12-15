# Security policy

## Reporting a vulnerability

Please report vulnerabilities **privately** through GitHub:
[Report a vulnerability](https://github.com/itspirit/pimcore-job-runner-bundle/security/advisories/new)
(repository *Security* tab > *Report a vulnerability*). Do not open a public issue.

Please include the affected version, a description, steps to reproduce and the impact you expect.

What happens then:

- We confirm the report within **5 working days** and keep you informed.
- We assess it and aim to publish a fix within **30 days** for high and critical severity, sooner
  if it is actively exploited.
- Fixed vulnerabilities are published as a GitHub security advisory (with a CVE identifier) and in
  the *Security* section of the [changelog](CHANGELOG.md). We credit reporters who wish to be named.

## Supported versions

| Version | Security fixes |
|---|---|
| latest minor of the latest major version | yes |
| previous major version | 12 months after the next major version was released |
| older | no |

Each version supports the Pimcore, PHP and Symfony versions its `composer.json` allows.

## Supply chain

- Dependencies are monitored by Dependabot; the CI runs `composer audit` and `npm audit`.
- The Studio plugin archive (`build-dist/`) is built from the sources in `assets/studio` and checked
  by the CI; [THIRD_PARTY_LICENSES.md](THIRD_PARTY_LICENSES.md) lists the code bundled into it.
- Releases are signed tags. Each GitHub release carries CycloneDX SBOMs of the Composer and npm
  dependencies and build provenance attestations, verifiable with
  `gh attestation verify <file> --repo itspirit/pimcore-job-runner-bundle`.

## Hardening an installation

See *Security notes* and *Operation* in the [README](README.md): restrict `allowed_commands`, grant
`job_runner_define` only to trusted users, set `email_domains`, run workers with the least
privileges needed, and keep `var/log/job-runner` and `var/job-runner` out of the web root.
