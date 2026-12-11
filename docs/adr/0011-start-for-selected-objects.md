# ADR-0011: Start job classes for the objects selected in a listing

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-10 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Users select objects in Studio's data object listing (the grid of a folder) and want to run a job
for exactly these objects - "apply to selection". Up to now a job class chose its elements itself
(`elements()`, ADR-0008), and the context menu (ADR-0007) passes one element into a parameter.

## Decision

- **Job classes only.** A selection is a list of elements, and only job classes have elements
  (their steps *for each element*). Commands, shell commands, webhooks and messages are not offered;
  saving such a definition with a selection is refused (`job-runner.error.selection-job-only`).
- **Own setting `selection`** {enabled, classes} in the definition (classes empty = all), not the
  context menu setting: there the element goes into a parameter, here the selection replaces the
  elements.
- **The selection replaces `elements()`**: the job's steps run for the selected objects, its
  `elements()` is not called. Parameter values come from the normal start dialog, which shows the
  number of selected objects.
- **Where:** Studio's own *Apply to Selection* menu has fixed entries and no extension point, so:
  - *Start job* in the toolbar of the data object listing (slot `dataObject.listing.toolbar.left`,
    right of *Apply to Selection*), a menu of the jobs offered for the listing's class; disabled
    without selected rows;
  - *Start job* in the context menu of a listing row (`dataObjectListGrid`): for the selected
    objects if the row is one of them, else for the row's object.
  Rows and class come from Studio's listing contexts (`useRowSelectionOptional`,
  `useClassDefinitionSelectionOptional`). Both open the start dialog through the browser event
  `job-runner:start` {id, selection}, handled once by the sidebar entry (like the shortcuts).
- **Server checks:** the user must see each selected object (others are left out), every object
  must be of an offered class, the selection must not be empty
  (`job-runner.error.selection-invalid`). The run keeps the ids (`selection` in its context); *Run
  again* uses them again, the run details show their number.

## Rationale

- Job classes already process elements step by step and in parallel; a selection is just another
  source of these elements, no new execution path is needed.
- Commands would have to get the ids as an argument whose form differs per command - nothing to
  decide generically.

## Alternatives considered

- **Reuse the context menu setting** - rejected, the meaning (one element into a parameter vs.
  elements of the job) differs and a job may want both.
- **Also commands, ids as a list parameter** - rejected for now, see above; a command can be
  wrapped in a job class.
- **An entry in *Apply to Selection*** - would mean patching Studio's built JavaScript; too
  fragile for a published bundle.

## Consequences

- Job classes started for a selection must not rely on `elements()` having run; values of their
  parameters still come from the start dialog (required parameters must be filled).
- Large selections are stored as id list in the run's context.
