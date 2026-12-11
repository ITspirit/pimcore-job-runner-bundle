# ADR-0017: Starting jobs from the console, end of runs only to the starter

| | |
|---|---|
| **Status** | Accepted |
| **Date** | 2026-12-11 |
| **Decided by** | Michael Frank (SP Consult GmbH) |

## Context

Jobs could only be started in Studio, by their schedule or as follow-up jobs - not by the cron of
another system, a deployment or a script. The concept planned a REST API with tokens for later;
Studio's personal access tokens only cover its MCP endpoint.

The Mercure message `job-runner.run-ended` was published to Studio's common topic, which every
Studio client subscribes to (ADR-0016 documented it). Users expected it to reach only those
concerned, like the Studio notifications of the loggers.

## Decision

- Console command `job-runner:start <job id or name>` with `--value name=value` (repeatable, a name
  alone = checked flag), `--input` (object id or path), `--user` (starts as the user, only if
  active and `canExecute()`) and `--wait` (prints the log, exit code 0 only for `finished`). It uses
  `JobStarter::start()` like Studio: values are checked the same way, inactive jobs are rejected.
  Without `--user` it starts without a user like the schedule - console access is trusted.
- `RunNotifier` publishes `job-runner.run-ended` to the starter's own topic
  (`UserTopicServiceInterface::getUserTopic()`, as Studio sends its own "job finished" messages);
  runs without a starter send none. Other users' run lists reload by their interval.
- The REST API stays for later.

## Alternatives considered

- **Removing the Mercure message:** the run list would no longer reload at once for the starter,
  own scripts would lose the browser event.
- **Sending it to the recipients of the notification loggers as well:** they get the Studio
  notification anyway; the message is technical.
- **A REST API now:** needs an own token authentication (Studio offers none for its API besides
  the session); not needed for the first release.

## Consequences

- `UserTopicServiceInterface` is marked `@internal` in Studio - check it after Studio updates.
- Scheduled runs no longer trigger an immediate reload anywhere; the run list reloads by its
  interval (default 5 s).
