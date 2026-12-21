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

| Major version | First release | Pimcore | Maintenance and security updates until | Upgrade path |
|---|---|---|---|---|
| 1.x | not yet released | 2026.3 and later 2026.x (see `composer.json`) | **31 December 2029** | - |

- Fixes are released for the latest minor version of a supported major version; updating within a
  major version needs no changes besides the database migrations named in the changelog.
- A new major version is announced in the changelog with its migration steps; this table then
  names the end of support of the previous one (not before the date above).
- Each version supports the Pimcore, PHP and Symfony versions its `composer.json` allows. Support
  for a Pimcore version ends when Pimcore's own support for it ends.

The bundle is free software (MIT), published by SP Consult GmbH without charge and without a paid
edition.

## Releases

A release is a **signed, annotated git tag** `v<version>` on the default branch. Composer installs
the bundle from that tag; the GitHub release adds the evidence.

**What the release pipeline verifies** (`.github/workflows/release.yml`) before it publishes:

1. The tag is annotated and carries an SSH signature that is valid for a signer in
   [`.github/security/allowed_signers`](.github/security/allowed_signers) whose key is
   not in [`revoked_keys`](.github/security/revoked_keys); its commit is on the default
   branch; its version is the plugin's. The script and both files are read from the default
   branch, not from the tag.
2. The whole CI passes for the tagged commit.
3. The Studio plugin archive in `build-dist/`, rebuilt from the sources in a pinned container, is
   byte for byte the committed one.

The pipeline runs in five jobs, each with only the permissions it needs: verifying, testing and
building can only read; the job that signs the attestations runs no code of the repository or its
dependencies; the job that publishes takes over exactly the files that were built and attested,
in a protected environment. All of them work on the one commit the verified tag points to, and
the release is refused if the tag was moved meanwhile.

**What a release carries** (all with GitHub build provenance attestations):

| File | Content |
|---|---|
| `build-<id>.zip` | the Studio plugin archive, identical to the one in the tag |
| `job-runner-studio-runtime.cdx.json` | SBOM: npm packages whose code is in the archive |
| `job-runner-studio-build.cdx.json` | SBOM: npm packages the archive was built with |
| `job-runner-bundle.cdx.json` | SBOM: PHP dependencies of a reference installation on the release day (yours are in your `composer.lock`) |
| `job-runner-bundle.openvex.json` | VEX: which known advisories of the dependencies affect **this version** of the bundle |

**Verifying a release yourself:**

```bash
# the tag's signature, with the signers of the default branch
git clone https://github.com/itspirit/pimcore-job-runner-bundle && cd pimcore-job-runner-bundle
tools/verify-release-tag.sh --historical v1.0.0 .github/security/allowed_signers .github/security/revoked_keys

# the attestation of a release file
gh attestation verify build-<id>.zip --repo itspirit/pimcore-job-runner-bundle

# the archive from the sources (needs Docker)
git checkout v1.0.0 && tools/build-plugin.sh --verify
```

### Signing keys

- Release tags are signed personally, with SSH keys (Ed25519) used for code signing only -
  separate from keys for authentication. Private keys stay on the signer's device; none is stored
  in this repository or in GitHub Actions.
- **Current signer:** Michael Frank, SP Consult GmbH (`mf@spconsult.gmbh`), key fingerprint
  `SHA256:pn6G5cwUNXkr2jD32N1AtfNbwDCcJPrXb1w7XTI5aUg`.
- **New signer or key:** a reviewed change of `allowed_signers` on the default branch, before the
  first release signed with it.
- **Rotation:** the new key is added and used from then on; the old key stays listed with
  `valid-before="<date>"`.
- **Revocation** (key lost or compromised): the public key is added to `revoked_keys` - tags signed
  with it are refused from then on, whenever they were made. Releases signed with it are reviewed;
  if there is any doubt they are replaced by a new patch release signed with a new key, and a
  security advisory says so.

Two questions are answered differently on purpose:

| Question | Check | The key must be valid |
|---|---|---|
| May this tag become a release **now**? (the pipeline) | `verify-release-tag.sh <tag> ...` | today |
| Was this **earlier** release signed by someone who was allowed to then? | `verify-release-tag.sh --historical <tag> ...` | at the date of the tag |

A retired key (`valid-before`) fails the first and passes the second; a revoked key fails both.
The date of a tag is its signer's own statement. That a release really existed at that time is
shown by evidence the signer does not control: the GitHub release and the attestation of its
files, which carry GitHub's timestamps and are recorded in a public transparency log
(`gh attestation verify`). A tag that claims a date before its key was retired but has no release
and attestation from that time deserves no trust.

### Repository settings required before the first release

The project has one maintainer. The maintainer reviews changes to `.github/` and `tools/`
and may approve their own release. Pull requests do not require independent approval or a
Code Owner review.

The maintainer must configure GitHub as follows before publishing a release.

- Require pull requests and passing CI on the default branch. Block force pushes and deletion.
- Restrict creation of `v*` tags to the release maintainer. Block updates and deletion.
- Restrict the `release` environment to `v*` tags and require manual approval.
- Enable private vulnerability reporting, Dependabot alerts and security updates.

## Dependencies

- Dependabot watches Composer, npm and GitHub Actions; the CI runs `composer audit` and `npm audit`.
- Every advisory npm reports for the plugin's dependency tree must be assessed in
  [`docs/security/vex.openvex.json`](docs/security/vex.openvex.json) - the CI fails until it is - and
  a statement "not present" is checked against what the build really bundled
  ([`docs/security/studio-runtime-packages.json`](docs/security/studio-runtime-packages.json)).
- [THIRD_PARTY_LICENSES.md](THIRD_PARTY_LICENSES.md) lists the code bundled into the archive.

## Hardening an installation

See *Security notes* and *Operation* in the [README](README.md): restrict `allowed_commands`, grant
`job_runner_define` only to trusted users, set `email_domains`, leave `enable_demo_jobs` off, run
workers with the least privileges needed, and keep `var/log/job-runner` and `var/job-runner` out of
the web root.
