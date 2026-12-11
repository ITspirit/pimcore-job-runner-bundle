# ADR-0003: Start parameters, presets and DataObject classes as input

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Jobs need input at start (a file, a limit, languages, a folder, …). The Process Manager needed a
hand-written ExtJS "callback" window per job for that. Stage 2 provides input without UI code.

## Decision

- **Start form generated from the command**: the arguments and options of its `InputDefinition`
  (without the console's global options) - flag → checkbox, array → tag input, otherwise text;
  required arguments are marked. No configuration needed.
- **Overrides in the definition** per parameter: label, value and *fixed*. Not fixed: the value is
  the default of the start form. Fixed: always passed, not shown; fixed without value = never passed
  (hides a parameter). Overrides of parameters the command no longer has are ignored.
- **Command line**: positional arguments in their order (a later one needs the earlier ones),
  then `--name=value`, `--name` for flags, arrays repeated; the fixed argument line of the definition
  comes first. Validated on the server (unknown parameter, required argument missing, invalid
  value) - errors are translation keys with parameters (`400 {message, params}`).
- **Presets** = named value sets stored in the definition (users with `job_runner_define` save and
  delete them in the start dialog).
- **DataObject class as input** (optional per definition, instead of the start form): the start
  dialog offers the objects of the class the user may see, and creates new ones (unpublished) in
  `/Job Runner/<job name>/`, opened in Studio's object editor; objects are presets too, with all
  field types, versions and workspace permissions. At start the saved object is checked for empty
  mandatory fields and its field values are normalized (Pimcore's `NormalizerInterface`, relations
  as `{type, id}`) into the run. Fields named like a parameter (case and `-`/`_` ignored) are passed
  on the command line (relations as ids); the command reads all values through
  `JobContext::input()` (`JobContext::inputObject()` for the object itself). The object editor's
  "..." menu offers *Start job* for objects of an input class.
- **Run again** starts the job of a run with the same values or input object (its current state)
  and the current definition.
- The run keeps values, input snapshot and the resulting command line in its context.
- **Queued steps of deleted runs are dropped** when the worker receives them
  (`OrphanedRunSubscriber`, logged as warning): the GEE throws after handling a message whose run
  no longer exists, which stops the worker - and the message stays queued, so it would stop every
  restarted worker again (seen when runs were deleted before the worker got to them).

## Rationale

- Commands stay plain Symfony commands, callable and testable on the CLI with the same options.
- Generated forms cover most jobs; the DataObject class covers complex input without any UI code
  and reuses what Pimcore offers (relations, select options, localized fields, versions).
- Mapping fields to options by name keeps commands independent of the Job Runner where possible.

## Alternatives considered

- **PHP attributes on the command** (`#[JobParameter]` with types like select or element) -
  planned for a later stage; the generated form and DataObject classes come first.
- **Presets as own settings store entries** - they belong to one definition; storing them inside
  it keeps export/import of a definition complete.
- **Passing the input as JSON file option** (`--job-input=<file>`) - would force an option onto
  every command; the run id in the environment (`JOB_RUNNER_RUN_ID`) is enough for `JobContext`.

## Consequences

- Changing a command's options can make presets or fixed values invalid; the start reports it.
- Input objects stay after the run (they are presets); deleting them is up to the users.

## References

`src/Execution/{CommandCatalog,CommandLine,InputObject,InvalidInput,JobStarter}.php`,
`src/JobContext.php`, `src/Controller/JobRunnerController.php`, `src/EventSubscriber/OrphanedRunSubscriber.php`,
`assets/studio/js/src/{definition-modal,start-modal,input-menu}.tsx`.
