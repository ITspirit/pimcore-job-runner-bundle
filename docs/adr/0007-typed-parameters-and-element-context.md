# ADR-0007: Typed start form fields, element context menu, event at the end of runs

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Stage 6: the form generated from a command's arguments and options (ADR-0003) only knows text,
checkbox and list. Jobs often need a choice from fixed values, a date, an element, a folder, a
class, languages or an uploaded file, and should be startable right from an element. Scripts in
Studio may want to react when a run ends (the old process manager's "JS callback").

## Decision

- **`#[JobParameter]`** (repeatable, on the command class) refines a parameter by name: type
  `text`, `select` (static options or a `ParameterOptions` service), `number` (min/max), `date`
  (`Y-m-d`), `element` (id; element type, allowed classes), `folder` (path), `class`, `language`,
  `file`; label, required, pattern. The command stays a plain console command: values arrive as
  ordinary arguments/options (element → id, folder → path, file → path of the upload).
- **Server-side checks**: options, number range, date, pattern in `CommandLine`; element exists
  (and its class fits), folder is a folder, upload exists in `JobStarter`.
- **Uploads** go to `var/job-runner/uploads/<random>/<name>`; the token is the parameter value (kept
  in the run's values, so "run again" works while the upload exists); the clean-up deletes uploads
  after `keep_days`.
- **Element context**: a definition may name element types (objects optionally of classes,
  assets, documents) and the parameter that gets the element's id. Studio offers *Start job* in the
  tree context menus and the editors' "..." menus; the job starts at once with the default values
  (no dialog: a menu entry cannot open the start form). The run records the element (*Started
  for*). Jobs with an input class are offered in the same menu for objects of that class.
- **End of a run**: `RunNotifier` sends the Mercure message `job-runner.run-ended` (run, definition,
  state, owner - no names) on Studio's topic; the plugin dispatches the browser event
  `job-runner:run-ended`.

## Rationale

- Attributes keep the form next to the command and need no Studio code.
- Starting at once from a menu is the common case (one element, defaults); jobs that need more
  input are started from the Jobs page.
- Studio's topic reaches every open Studio page; ids and state only, so jobs limited to some users
  (ADR-0006) reveal nothing.

## Alternatives considered

- **Field types only in the definition (Studio)** - the command author knows the meaning of a
  parameter; definitions can still relabel and preset.
- **Opening the start form from the context menu** - Studio's menu items cannot render a dialog;
  would need an own modal host.
- **Per-job JavaScript in the definition** - code in settings; the browser event serves the same.

## Consequences

- Element/folder values are ids/paths of the system they were chosen on: presets with them do not
  move between systems.
- Uploaded files are readable by commands of the system for `keep_days`.

## References

`src/Attribute/{JobParameter,ParameterOptions}.php`, `src/Execution/{CommandCatalog,CommandLine,JobStarter}.php`,
`src/Run/{RunFiles,RunNotifier}.php`, `src/Command/DemoParametersCommand.php`,
`assets/studio/js/src/{parameter-input,context-menu}.tsx`, `assets/studio/js/src/run-ended-handler.ts`.
