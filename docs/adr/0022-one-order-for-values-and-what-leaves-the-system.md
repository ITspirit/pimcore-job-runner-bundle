# ADR-0022: One order for start values; what the bundle logs, mails and registers by default

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-19 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

The external review (see ADR-0021) found, besides the access rules:

- **Fixed file parameters did not work.** `JobStarter` resolved the values (element ids, folder
  paths, uploads to file paths), then `CommandLine` replaced a fixed parameter with the
  definition's raw value again - a fixed upload reached the command as its token, not as a path.
  The same happened to any fixed value that resolving changes.
- **`JobContext::input()` means different things:** for job classes the values that apply (resolved),
  for commands what the user entered. Commands had no way to read what applied.
- **Shell commands were logged with their whole command line** (ADR-0019 only shortened console
  commands). Configured command lines hold paths, hosts and sometimes credentials; the log is
  shown in Studio, downloadable and mailed.
- **`email_domains` was only checked when a definition was saved** - not for definitions of the
  configuration, older ones, or ones saved before the domains were set.
- **The demo command and job class were always registered.** The demo job reads the objects below
  a folder (unpublished ones too) and writes ids and paths to the log; only the folder is checked
  against the starter's permissions.

## Decision

- **One order for every kind of job** (`JobStarter::start()`): (1) the values that apply - defaults
  of the definition, what was given, fixed parameters (`CommandLine::withFixed()`: a fixed value
  replaces the given one, fixed without value removes it); (2) check and resolve them (what the
  starter gave must be visible to them; a fixed parameter is never "given"); (3) normalize. Only
  this result is passed on - as command line, to the job class, to the action - and stored with
  the run as `effective`.
- **`JobContext::effectiveParameters()`** returns these values for commands and job classes alike.
  `input()` stays what it was (what the user entered, or the input object's fields).
- **The start line of the log names a shell command by its configured name** (`shell:backup`),
  never its command line.
- **`EmailRecipientPolicy`** is the one place that knows `email_domains`. The controller asks it
  when a definition is saved, `RunNotifier` again right before sending: refused addresses get no
  mail, the run's log says that some were refused (without the addresses), the application log
  names them.
- **Demos are opt-in:** `job_runner.enable_demo_jobs` (default off) registers
  `job-runner:demo`, `job-runner:demo-parameters` and `job-runner:demo-job`.
- **Trust boundary, documented:** the right to start a job is not a right on the elements the job
  touches. Jobs run with the rights of the worker. What the starter *enters* (elements, folders)
  is checked against their permissions; what a job does below that is the job's responsibility.
  For job classes and commands that should respect the starter, `JobContext::starter()` and
  `JobContext::starterMay($element, $permission)` exist; the demo job uses the latter.

## Rationale

Checking one set of values and passing another is the root of the first finding; a single order
removes the class of error. Policies that are only enforced at one entry point do not hold for
data that came in another way - so the e-mail policy is enforced where the mail leaves.

## Alternatives considered

- **Resolving fixed values separately in `CommandLine`:** keeps two places that must agree.
- **Changing `input()` to return the effective values for commands:** breaks existing commands that
  read the input object's fields through it.
- **Removing the demos from the bundle:** they are the documentation by example and what the
  functional tests run; opt-in keeps both.
- **Checking every element a job touches automatically:** the bundle cannot know what a command
  reads; scheduled and system jobs legitimately process more than a user sees.

## Consequences

- Installations that used the demos set `enable_demo_jobs: true`.
- Logs of shell commands no longer show the command line; it is in the configuration.
- An e-mail logger with addresses outside `email_domains` sends to the allowed ones only.

## References

`src/Execution/JobStarter.php`, `src/Execution/CommandLine.php` (`withFixed()`),
`src/JobContext.php` (`effectiveParameters()`, `starter()`, `starterMay()`),
`src/Run/EmailRecipientPolicy.php`, `src/Run/RunNotifier.php` (`mail()`),
`src/Execution/RunCommandHandler.php`, `src/DependencyInjection/JobRunnerExtension.php`.
