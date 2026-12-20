# ADR-0027: Release pipeline with separated permissions; checks that cannot pass on missing input; key rotation and old releases

| | |
|---|---|
| **Status** | Accepted - extends [ADR-0024](0024-verified-releases-signed-tags-sboms-vex.md); supersedes its sentence "the old key stays listed (with `valid-before`) so that old tags still verify" |
| **Date** | 2026-12-19 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

A second external review of ADR-0024 found:

- **The VEX check passed on a failed audit.** With the registry unreachable, `npm audit --json`
  printed an error object; `|| true` and `audit.vulnerabilities ?? {}` turned it into "0 advisories,
  all assessed".
- **The verify job would fail in a private repository:** it fetched the tag object after a checkout
  without persisted credentials.
- **The release job had every permission while it built:** it installed npm and Composer
  dependencies and ran the build with the rights to write to the repository and to sign
  attestations.
- **Rotation and verification contradicted each other:** `ssh-keygen` checks `valid-before` against
  the current time, so a tag signed by a since retired key no longer verified - the opposite of
  what `SECURITY.md` said.
- The VEX statements named the bundle without a version.
- The CI tested only the Pimcore version Composer resolves; the reference SBOM already showed
  Pimcore 2026.4 while the plugin is built against Studio 2026.3.

## Decision

**A check must fail if its input is not what it expects.** `tools/check-vulnerabilities.mjs`
accepts only a complete npm audit report (format version 2, the vulnerabilities map, the metadata
with counts that match, at least one audited dependency); an error object, an empty or cut-off
report and anything that is no JSON fail. `tools/check-vulnerabilities.test.mjs` covers: no
advisories, assessed advisories, an unknown advisory, a wrong "not present", registry errors,
incomplete reports, invalid JSON. The CI runs these tests.

**Five release jobs, each with the least permissions:**

| Job | Permissions | Runs code of the repository / dependencies |
|---|---|---|
| `verify` | `contents: read` | the verification script of the default branch |
| `ci` | `contents: read` | yes |
| `build` | `contents: read` | yes - archive, SBOMs, VEX; uploads the files as an artifact |
| `attest` | `id-token: write`, `attestations: write` | no - downloads the artifact, attests it |
| `publish` | `contents: write`, environment `release` | no - downloads the artifact, creates the release |

- **One commit:** `verify` outputs the commit behind the tag and requires it to be the commit the
  run was started for; `build` checks out exactly that commit; `attest` and `publish` take the
  files only if their digest is the one `build` reported and the commit recorded with them is the
  verified one; `publish` asks GitHub whether the tag still points to it.
- **Private repository:** the checkout of the tagged sources in `verify` keeps its (read-only)
  token for the fetch of the tag object. No tagged code runs in that job.

**Two kinds of verification** (`tools/verify-release-tag.sh`):
- **releasing** (default, the pipeline): the signer's key must be valid *now*;
- **`--historical`:** valid *at the date of the tag* (`verify-time`), for checking a release
  published earlier with a key that has been retired since.
- **Revocation overrides both** - nobody knows since when a compromised key was in other hands.
- The tag's date is the signer's statement; the GitHub release and the attestation of its files
  (timestamped by GitHub, in a public transparency log) are the evidence of when it existed.

**VEX per release:** `tools/release-vex.mjs` writes the released document with the product
`pkg:composer/itspirit/pimcore-job-runner-bundle@<version>` and the date of the tagged commit. The
document in the repository stays without a version: it is the assessment of the current state.

**Test matrix:** the PHP jobs run for each supported Pimcore minor version (2026.3, 2026.4) -
`PIMCORE_MINOR` in `tests/ci/setup-app.sh`. The Studio plugin is built once against the oldest
supported Studio; that it loads in a newer Studio is checked by hand before a release (README:
Development), because the CI has no browser test.

## Rationale

The first three findings are one mistake in three places: a step that proves something must be
unable to succeed without having looked. For the pipeline that means: the job that can sign or
publish must not be the job that executes a dependency tree.

## Alternatives considered

- **`npm audit` without `|| true`:** it exits 1 for any advisory, also assessed ones - the reason
  for the VEX check. The exit code cannot tell "advisories" from "error", the report can.
- **Verifying with the objects checkout already fetched:** checkout replaces an annotated tag by a
  lightweight one; the signature is in the tag object, which has to be fetched.
- **Keeping retired keys valid forever instead of `valid-before`:** then retiring a key means
  nothing; a retired, later stolen key could sign new releases.
- **A trusted timestamp inside the tag:** git has none; the attestation log gives one outside.
- **Browser tests of the plugin in Studio in the CI:** worth having, but a project of its own
  (a running Studio with login); not part of this decision.

## Consequences

- The CI has twice as many PHP jobs.
- A release needs the artifact actions (pinned by commit like the others).
- Artifact attestations in a **private** repository need a GitHub plan that includes them; in a
  public repository they are free. Until then the `attest` job fails and nothing is published.
- A new Pimcore minor version is added to the matrix when it is released; the plugin is checked in
  its Studio by hand.

## References

`.github/workflows/release.yml`, `.github/workflows/ci.yml`, `tools/check-vulnerabilities.mjs`,
`tools/check-vulnerabilities.test.mjs`, `tools/verify-release-tag.sh`, `tools/release-vex.mjs`,
`tests/ci/setup-app.sh`, `SECURITY.md` ("Releases", "Signing keys").
