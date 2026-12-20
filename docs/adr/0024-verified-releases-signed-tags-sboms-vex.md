# ADR-0024: Verified releases - reproducible plugin archive, signed tags, three SBOMs, VEX

| | |
|---|---|
| **Status** | Accepted, extended by [ADR-0027](0027-release-pipeline-least-privilege-and-checked-inputs.md) - supersedes the parts "Releases", "CI supply chain" (archive check) and "Support period" of [ADR-0020](0020-vulnerability-handling-and-supply-chain.md) |
| **Date** | 2026-12-19 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

An external review tested what ADR-0020 set up and found that parts of it did not hold:

- **The npm SBOM could not be created** (`npm sbom` fails without a `version` in `package.json`) -
  the release workflow had never run.
- **The check of the committed plugin archive checked nothing.** Pimcore's packager keeps an
  existing archive with the same build id (a hash of the sources) as it is, so "build, then `git
  status`" was always clean - whatever the archive contained. A build elsewhere gave other bytes:
  the bundler writes module ids that depend on the absolute path of the sources. Measured: two
  builds at the same path are identical byte for byte; at another path they are not.
- **`gh release create --verify-tag` does not verify a signature** - only that the tag exists. The
  signed tags `SECURITY.md` promised were not enforced.
- **The SBOM did not describe what is shipped:** `npm sbom --omit=dev` lists what Pimcore Studio
  provides at runtime (not in the archive) and leaves out runtime code of build tools (in it).
- **Known npm advisories** (moderate, in the dependency tree of `@pimcore/studio-ui-bundle` and of
  build tools) were neither assessed nor documented.
- `composer audit` in the CI covered the test app's development tools, which are no dependency of
  the bundle.

Requirements of the maintainer for signing: SSH signatures (Ed25519) by a person with the business
identity of SP Consult GmbH; a dedicated code signing key, separate from authentication; the public
key in the repository, in an extendable `allowed_signers` file with a revocation list; the pipeline
verifies the signature of the annotated tag and the signer's authorisation, on a trust base that
is protected independently of the tag; no private signing key in the repository or in GitHub
Actions; artifacts and SBOMs additionally signed by GitHub artifact attestations.

## Decision

**Reproducible archive.** `tools/build-plugin.sh` builds in a container of a fixed image (by
digest) with the repository at a fixed path - the one way the result is the same everywhere.
`--verify` deletes the committed archive, builds from scratch (`npm ci`) and fails unless the
result is, byte for byte, what is committed. The CI runs it for every change, the release again.
The archive stays in the repository: Composer installs the bundle from the tag, so the tag must
contain it; what Composer delivers is then exactly what was verified and attested.

**Signed tags, verified.** `tools/verify-release-tag.sh` accepts a tag only if it is an annotated
tag `v<version>` whose SSH signature is valid for a signer in
`.github/security/allowed_signers` (namespace `git`), whose key is not in
`.github/security/revoked_keys`, whose commit is on the default branch and whose version is
the plugin's. It calls `ssh-keygen` itself; no git configuration takes part.
- **Trust base:** the release workflow takes the script and both key files from the **default
  branch**, never from the tag it checks. The default branch is protected (pull request, review,
  code owners for `.github/` and `tools/`), so a tag cannot bring its own signer.
- **Keys:** personal, Ed25519, used for code signing only, private part on the signer's device
  (never in the repository or in GitHub). **Adding** a signer is a reviewed change of
  `allowed_signers` on the default branch before the first release with that key. **Rotation:** add
  the new key, sign releases with it; the old key stays listed (with `valid-before`) so that old
  tags still verify. **Revocation** (key lost or compromised): add the public key to `revoked_keys`
  - tags signed with it are refused from then on; releases signed with it are reviewed and, if in
  doubt, replaced by a new patch release signed with a new key, with a security advisory.
- The release runs in three jobs: `verify` (signature), `ci` (the whole CI for the tagged commit),
  `release` (in the protected environment `release`).

**Three bills of materials** (CycloneDX), attached to the release and attested:
- `job-runner-studio-runtime.cdx.json` - the npm packages whose code is in the plugin archive. The
  build writes them to `docs/security/studio-runtime-packages.json` from the bundler's module
  graph (committed and verified like the archive).
- `job-runner-studio-build.cdx.json` - the complete npm tree the archive was built with.
- `job-runner-bundle.cdx.json` - the PHP dependencies of a reference installation (the newest
  versions `composer.json` allows on the release day; an installation has those of its own lock
  file).

**VEX.** `docs/security/vex.openvex.json` states for each advisory npm reports whether the bundle
is affected. `tools/check-vulnerabilities.mjs` fails the CI if an advisory has no statement, if a
statement claims "component not present" for a package that is in the archive, or if
`THIRD_PARTY_LICENSES.md` misses a bundled package. So a new advisory needs a decision before the
next merge, and a wrong "not affected" cannot survive a build that starts bundling the package.

**Smaller points:** the plugin has a `version` (the release's; the tag must match it); the SBOMs
are created in every CI run; `composer audit --no-dev`.

**Support period:** version 1 gets maintenance and security updates until **31 December 2029**
(`SECURITY.md` has the table per major version).

## Rationale

A check is worth what it can fail on: the archive check now fails on any difference, the tag check
on any signature it cannot tie to an allowed, unrevoked key. Keeping the trust base outside the
thing verified is what makes the second one meaningful.

## Alternatives considered

- **Not committing the archive, building it only in the release:** Composer installs from the git
  tag, not from release assets - installations would have no plugin.
- **A CI job that commits the archive:** needs a bot with write access to protected branches; the
  byte comparison gives the same assurance without it.
- **Comparing unpacked files instead of bytes:** the build is not the same at another path at all
  (file names differ); fixing the path makes even the archive identical.
- **GPG or Sigstore gitsign for tags:** SSH signing needs no key server and no additional identity
  provider; GitHub shows SSH signatures as verified, and `ssh-keygen` verifies them offline.
- **Checking only GitHub's "verified" flag:** says the signature belongs to *some* key of a GitHub
  account, not that the signer may release.

## Consequences

- Frontend changes: `tools/build-plugin.sh`, then commit `build-dist/` and
  `docs/security/studio-runtime-packages.json`. Docker is needed for it.
- A new Node image digest (and Node version of the CI) is a deliberate change; the archive is
  rebuilt with it.
- A new npm advisory fails the CI until it is assessed in the VEX document (or fixed).
- Repository settings the workflow relies on (not expressible in the repository) are listed in
  `SECURITY.md`; without them the trust base is only as protected as the default branch is.
- Releases: bump `version` in `assets/studio/package.json`, rebuild, merge, then push the signed
  tag of that commit.

## References

`tools/build-plugin.sh`, `tools/verify-release-tag.sh`, `tools/studio-sbom.mjs`,
`tools/check-vulnerabilities.mjs`, `.github/security/`, `.github/workflows/ci.yml`,
`.github/workflows/release.yml`, `docs/security/`, `assets/studio/rsbuild.config.ts`
(`pluginRuntimePackages`), `SECURITY.md`, `THIRD_PARTY_LICENSES.md`.
