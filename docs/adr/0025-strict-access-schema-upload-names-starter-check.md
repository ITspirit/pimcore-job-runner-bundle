# ADR-0025: A strict schema for access lists; bounded upload names; `starterMay()` denies what it cannot decide

| | |
|---|---|
| **Status** | Accepted - extends [ADR-0021](0021-access-lists-fail-closed-and-run-view.md), [ADR-0022](0022-one-order-for-values-and-what-leaves-the-system.md) and [ADR-0023](0023-resumable-run-reports-chain-lock-upload-quota.md) |
| **Date** | 2026-12-19 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

A second external review confirmed ADR-0021 to ADR-0023 and found three places where they still
decided "allowed" for input they did not understand:

- **Access lists of the wrong shape.** ADR-0021 made lists fail closed whose *entries* do not
  exist. A list that is not a list did not get that far: `access: editors`, a misspelt
  `access: { execut: [editors] }` or a misspelt `acess:` were read as "no access list" - the job was
  open to everyone with the global permission. The configuration tree accepted any key below a
  definition. The same held for an import, and for an API call that sent names where ids belong.
- **Upload names without a limit.** The token of an upload (`<16 hex>/<name>`) is the key of the
  quota table (190 characters); the name was not bounded. A long name was stored as a file, the row
  for it failed - an error for the user, and a file outside the quota.
- **`JobContext::starterMay()`** answered "yes" if the run or its owner could not be found.

## Decision

**One schema for `access`, checked wherever a definition comes in.**
`JobDefinition::accessError()`: `access` is absent or a map with nothing but `view` and `execute`,
each a list of names or ids of users/roles.
- **Configuration:** a violation is an `InvalidConfigurationException` naming the job - the
  container does not build. The same for **any key a definition does not have**
  (`JobDefinition::KEYS`): a misspelt `acess` or `activ` is as dangerous as a misspelt list.
- **Import:** refused as a whole (`job-runner.error.access-invalid`,
  `job-runner.error.import-keys-unknown`).
- **Studio API (save):** refused; ids only.
- **`JobDefinition::fromArray()`** - whatever reaches it anyway, e.g. stored data: a malformed
  value locks the job (entry `(invalid access list)` in `accessUnresolved`), an entry that is no id
  stays as an unresolved name. Neither is dropped.

**Upload names** are cut to 120 bytes, the extension kept (`RunFiles::NAME_BYTES`; bytes, because
file systems count bytes, and never in the middle of a character). If the row of the quota table
cannot be written, the stored file is removed again.

**`starterMay()`** has a contract: outside a run `true` (nobody started the command through the Job
Runner); the system (owner 0: schedules, console starts without `--user`) `true`; a user: active
and permitted; everything else - run not found, no owner, user deleted - `false`. The user is read
from the database, not from Pimcore's runtime cache: a worker lives long, and a user deactivated
since it started must not pass as active.

## Rationale

The rule of ADR-0021 was "a list that lost entries must not become everyone". The general rule
behind it: **what restricts access must never be optional to understand.** Lenient parsing is fine
for a description, not for an access list. A configuration error at deploy time is the cheapest
place to find a typo.

## Alternatives considered

- **Describing every key of a definition in the configuration tree:** the definition's structure
  (parameters, loggers, follow-ups) would exist twice; `fromArray()` normalises it already. Checking
  the key names and the one security-relevant structure gives the protection without the copy.
- **Only logging an error for a malformed configured access list** (as ADR-0021 does for unknown
  names): an unknown role can appear later (deploy order), a misspelt key never becomes right.
- **A random id as token, the name in its own column:** cleaner, but changes the tokens stored in
  runs and presets; bounding the name solves the conflict.
- **`starterMay()` returning false outside a run:** breaks commands that are also called by hand.

## Consequences

- A configuration with an unknown key below `job_runner.definitions.<id>` no longer boots - an
  upgrade note for whoever kept own keys there.
- An export of a newer version with new keys cannot be imported into an older one.
- Stored upload names longer than 120 bytes (before this version) stay valid.

## References

`src/Definition/JobDefinition.php` (`accessError()`, `unknownKeys()`, `fromArray()`),
`src/DependencyInjection/Configuration.php`, `src/Controller/JobRunnerController.php`
(`saveDefinition()`, `importDefinitions()`, `upload()`), `src/Run/RunFiles.php`, `src/JobContext.php`,
`tests/Unit/JobDefinitionTest.php`, `tests/Unit/JobRunnerExtensionTest.php`.
