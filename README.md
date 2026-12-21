# Job Runner for Pimcore Studio

Define, start, schedule and monitor background jobs (Symfony console commands) from Pimcore Studio:
generated input forms, live progress, logs, result files, roles. A free (MIT) alternative to the
classic Process Manager, built on Pimcore's Generic Execution Engine.

**[1.0.0-rc.1](https://github.com/ITspirit/pimcore-job-runner-bundle/releases/tag/v1.0.0-rc.1)**
is the first release candidate. It is available for testing on
[Packagist](https://packagist.org/packages/itspirit/pimcore-job-runner-bundle).

Define jobs (console command, fixed arguments, start form
generated from the command or a DataObject class as input, presets), start them, follow runs with
progress, live log, warnings and result files, cancel them, run them again; schedules (cron),
parallel run limit, timeout, watchdog, clean-up, loggers at the end of a run (Studio notification,
e-mail summary, console, application logger, Monolog channels);
access per job, jobs in the configuration, export/import; typed start form fields
(`#[JobParameter]`), start from element context menus, browser event at the end of a run; job
classes with steps run inside the workers, steps for each element in parallel, started for the
objects selected in a data object listing; follow-up jobs
(chains), shell commands, webhooks and messenger messages from the configuration.

![Overview](docs/images/overview.png)

| | |
|---|---|
| ![Jobs, grouped](docs/images/jobs.png) | ![Run details with warnings, result files and live log](docs/images/run-details.png) |
| ![Start form generated from the command](docs/images/start-form.png) | ![Job editor](docs/images/job-editor.png) |

![Left sidebar menu with shortcut jobs by group](docs/images/menu.png)

## Requirements

- Pimcore Platform 2026.3+ with Pimcore Studio
- Pimcore's Generic Execution Engine (part of `pimcore/pimcore`) - enabled by the Job Runner bundle
  itself (and by Studio)
- MySQL 8 or MariaDB 10.11+ (tested with MySQL 8.4, MariaDB 10.11 and 11.4)
- Workers that are restarted when they stop (supervisord, systemd, ...) - see *Operation* below

## Installation

Run this command in your Pimcore project to install the release candidate without changing
the minimum stability for other packages.

```bash
composer require itspirit/pimcore-job-runner-bundle:1.0.0-rc.1
```

Register `Itspirit\JobRunnerBundle\JobRunnerBundle` in `config/bundles.php`, import its routes
(below Studio's API prefix) in `config/routes/job_runner.yaml`

```yaml
job_runner:
    resource: '@JobRunnerBundle/config/routes.yaml'
```

and install it:

```bash
bin/console pimcore:bundle:install JobRunnerBundle
```

Every run is a job run of the Generic Execution Engine and is executed by a worker of the
messenger transport `job_runner` (created by the bundle, `%pimcore.messenger.transport_dsn_prefix%job_runner`).
Run it on one host (e.g. with supervisord):

```bash
bin/console messenger:consume job_runner            # the jobs, one at a time per worker
bin/console messenger:consume scheduler_job_runner  # schedules: a tick per minute (own worker, so long jobs do not delay it)
```

`pimcore:maintenance` (task `job_runner`) fails runs whose worker died (watchdog) and deletes old
runs as each job's `cleanup` {states, days, keep} says (default: any state after 30 days, the newest
3 stay; ADR-0014). Job runner admins can delete ended runs by state, job and age in the run list. Schedules on several hosts need a shared lock store (`framework.lock`).

## Configuration

```yaml
job_runner:
    # Console commands a job may run (fnmatch patterns). Default: ['app:*']
    allowed_commands: ['app:*', 'job-runner:*']
    # Runs of deleted jobs older than this are deleted, 0 = keep. Default: 30
    # (runs of existing jobs: the job's "cleanup", default 30 days, newest 3 kept)
    keep_days: 30
    # Job Runner icons in Studio's sidebars (the menu in the main navigation stays). Default: on
    sidebar_icons: { left: true, right: true }
    # Jobs as code: read-only in Studio, same keys as an export (Studio: Jobs > Export);
    # users and roles by name, the scheduled input object by path.
    definitions:
        nightly-export:
            name: Nightly export
            command: app:export
            arguments: --all
            schedule: { cron: '0 3 * * *', enabled: true }
            loggers:
                - { type: notification, starter: true }
                - { type: email, states: [failed, finished_with_errors], to: [ops@example.com] }
            # only the lists "view" and "execute", users/roles by name; anything else (a misspelt
            # key here or anywhere in the definition, a plain value) is a configuration error
            access: { view: [editors], execute: [finance_admins] }
            next: [{ job: publish-export, when: success, passValues: false }]
    # Besides console commands and job classes - offered as "shell:<name>", "webhook:<name>",
    # "message:<name>"; only what is configured here, a job cannot change it.
    shell_commands:
        backup: { command: ['/usr/local/bin/backup.sh', '--full'], description: 'Backup' }
    webhooks:
        build-shop: { url: '%env(SHOP_BUILD_URL)%', method: POST, headers: { Authorization: 'Bearer %env(SHOP_TOKEN)%' }, body: '{"full":true}' }
    messages:
        reindex: { class: App\Message\Reindex, description: 'Rebuild the search index' }
    # A run's log stops at this size (MB) with a line saying so, 0 = no limit. Default: 100
    max_log_size: 100
    # E-mail loggers may only send to these domains (empty = any). Default: []
    # Checked when a job is saved and again before every mail.
    email_domains: ['example.com']
    # Largest file (MB) for a file parameter, 0 = PHP's limits only. Default: 100
    max_upload_size: 100
    # Space (MB) all kept uploads may take, 0 = no limit. Default: 5000
    uploads_total_size: 5000
    # Registers the demo commands and the demo job class. Default: false
    enable_demo_jobs: false
```

A webhook logs its answer only with `log_response: true` (its first 2000 characters):
`build-shop: { url: ..., log_response: true }`.

Per job (Studio): schedule (cron expression, preset or input object), max. parallel runs
(default 1, queued runs count), timeout in minutes, loggers, access (users/roles who may start or
see it; empty = everyone with the permission).

**Loggers** report the end of a run, as ordered blocks (ADR-0012). Each reacts to run end states
(`finished`, `finished_with_errors`, `failed`, `cancelled`; none = all) and a minimum level
(`info` = always, `warning`, `error`) and passes on the log lines of that level; `stop: true` skips
the blocks after it (only for the run end states in `stopStates`, if given). Types:
`notification` (`starter`, `recipients`: users/roles), `email` (`to`,
`subject`, `headline`, `text` with `{job}`, `{run}`, `{state}`, `{user}`), `console` (worker
output), `application_logger` (if `PimcoreApplicationLoggerBundle` is enabled), `monolog`
(`channel`; the bundle adds the channel `job_runner` - route it to a file in your Monolog config).
Without loggers the starter gets a Studio notification. The old `notify` setting is still read.

**Follow-up jobs** (chains): a job names jobs to start when one of its runs ends - on success
(finished), on errors (finished with errors, failed) or always; never after cancelling. They start
as the same user, optionally with the run's values for parameters of the same name; what happened
is in the ended run's log, the follow-up run links back to it (`previous`). A follow-up job starts
only if the user who started the run may start it. Chains stop after 10 jobs in a row and after 100
runs in all (a job may follow itself). For each run one follow-up run is created, also if a worker
dies while reporting the end - but a run can be repeated by a user, and a worker that dies in it
leaves its work half done: **a follow-up job that writes to other systems (exports, orders, ERP)
should be idempotent.**

**Shell commands** run as own process like console commands (log, cancel, timeout; no start
form). **Webhooks** send the configured request; the status is logged (the answer only with
`log_response`), a status other than 2xx fails the run. **Messages** are created from the start form - the
class's `#[JobParameter]` attributes, constructor arguments of the same name - and dispatched; the
run ends when the message is dispatched, its handler runs on its own transport.

Jobs move between systems by **Export** (JSON, users/roles by name, input object by path) and
**Import** (same id = replaced; recipients of loggers not found on the target system are left out
and listed). An import whose **access lists** name users or roles that do not exist is refused -
without them the job would be open to everyone. In `definitions` of the configuration such names
keep limiting the job (only the entries that exist are admitted, with none only definers and
admins; the log and the editor say what is missing) until they exist.

`job-runner:demo` (`--seconds=5`, `--warn`, `--fail`) is a demo command for trying it out. The
demos (`job-runner:demo`, `job-runner:demo-parameters`, `job-runner:demo-job`) are only registered
with `job_runner.enable_demo_jobs: true` - not meant for production.

## How it works

- The left sidebar (below the search) has a Job Runner menu for users with `job_runner_view`: the
  pages and the shortcut jobs by group (ADR-0015); the same menu is in the main navigation under
  *Job Runner*. The pages are one tab with *Overview* (running and waiting runs, errors of the last 24 hours, next
  scheduled runs), *Jobs* and *Runs*. An icon in the right sidebar (above the logo) opens the
  overview. The run list is paged (`GET /runs?limit=&offset=` returns `{runs, total}`) and reloads
  itself every 5 s by default (manual or 5/10/30/60 s, kept in the browser).
- The job list can be shown grouped, alphabetically, by next scheduled run or by dependencies
  (follow-up jobs indented below the job that starts them).
- A definition can belong to a `group` (jobs of a group are listed together) and be a `shortcut`:
  then it is offered in the Job Runner menu (> group; ungrouped ones in *Others* when there are
  groups) to everyone who may start it, and opens its start dialog.
- `active: false` pauses a job: it is not started at all (by hand, schedule, shortcut, context
  menu, selection, follow-up); settings and runs are kept (ADR-0013).

- Job definitions are stored in Pimcore's settings store (scope `job_runner_definition`).
- A run executes `bin/console <command> <arguments> --no-interaction` as its own process; the output
  goes line by line with time stamps into `var/log/job-runner/<run id>.log` (stderr lines marked `!`).
- Exit code 0 finishes the run, anything else fails it. Cancelling stops the process.
- The start form is generated from the command's arguments and options; a definition can relabel
  them, preset values or fix them (fixed without value = never passed). Presets are named value sets.
- Instead of the form, a definition can name a DataObject class: the user picks or creates an
  object of it (in `/Job Runner/<job>/`, edited in the object editor) and starts the job with it -
  also from the object editor's "..." menu (*Start job*). Fields named like an option are passed on
  the command line; all values are available through `JobContext`:

```php
use Itspirit\JobRunnerBundle\JobContext;

public function __construct(private readonly JobContext $job) { parent::__construct(); }

protected function execute(InputInterface $input, OutputInterface $output): int
{
    $languages = $this->job->input()['languages'] ?? ['en']; // input object / start form values
    $this->job->total(count($ids));                           // progress bar
    foreach ($ids as $id) {
        $this->job->message("Product $id");                   // what it does right now
        // ...
        $this->job->advance();
    }
    $this->job->warning('3 products skipped');  // logged, listed; run ends "finished with errors"
    $this->job->addFile($csvPath, 'export.csv'); // download in Studio
    $this->job->addElement($asset);             // "open" link in Studio
    return Command::SUCCESS;
}
```

`input()` is what the user entered (or the fields of the input object).
`effectiveParameters()` is what the command really got - the same for commands and job classes:
defaults and fixed values of the definition applied, elements as id, folders as path, uploads as
path of the file.

Outside the Job Runner (plain CLI) all `JobContext` calls do nothing.

### Start form fields: `#[JobParameter]`

Without attributes every value is a text field (flags: checkbox, arrays: list). Attributes on the
command class refine a parameter - the command stays an ordinary console command:

```php
use Itspirit\JobRunnerBundle\Attribute\JobParameter;

#[AsCommand('app:export')]
#[JobParameter('mode', type: JobParameter::SELECT, label: 'Mode', options: ['full' => 'Full', 'delta' => 'Changes only'], required: true)]
#[JobParameter('since', type: JobParameter::DATE)]                              // --since=2026-12-31
#[JobParameter('limit', type: JobParameter::NUMBER, min: 1, max: 1000)]
#[JobParameter('product', type: JobParameter::ELEMENT, classes: ['Product'])] // --product=<id>
#[JobParameter('folder', type: JobParameter::FOLDER, elementType: 'asset')]    // --folder=/path
#[JobParameter('class', type: JobParameter::CLASS_NAME)]
#[JobParameter('language', type: JobParameter::LANGUAGE)]                      // array option: several
#[JobParameter('file', type: JobParameter::FILE)]                              // --file=<path of the upload>
#[JobParameter('code', pattern: '^[A-Z]{3}$')]
final class ExportCommand extends Command { /* ... */ }
```

Select options can come from a service instead: `provider: MyOptions::class` with `MyOptions`
implementing `ParameterOptions` (autoconfigured). Values are checked on the server before the
start. `job-runner:demo-parameters` shows every type.

### Starting from the console

```bash
bin/console job-runner:start <job id or name> --value=seconds=5 --value=tag=a --value=tag=b --value=dry-run
bin/console job-runner:start import --input=/Job\ Runner/import/Daily   # job with an input class: object id or path
bin/console job-runner:start export --user=jane --wait                   # as a user (their permissions), wait for the end
```

`--value` takes `name=value` (a repeated name gives several values, a name alone is a checked
flag). Without `--user` the job starts like a scheduled one, without a user and without permission
checks - whoever can run the console may start any job. An inactive job is not started. `--wait`
prints the run's log and exits with 0 only if the run finished without errors (cron jobs and scripts
of other systems). A REST API with tokens is not part of the bundle yet.

### Context menu and end of runs

A definition can offer the job under *Start job* in the context menu (tree and editor) of data
objects (optionally of some classes), assets or documents: it starts at once with the element's id
in the chosen parameter and the default values. Jobs with an input class are offered for objects
of that class.

At the end of a run, the Studio pages of the user who started it get the Mercure message
`job-runner.run-ended` on that user's own topic (runs without a starter - schedules - send none);
the plugin passes it on as browser event (ids and state only):

```js
window.addEventListener('job-runner:run-ended', (e) => console.log(e.detail)) // {run, definition, state, owner}
```

### Job classes: steps and elements in parallel

Instead of a console command, a job can be a PHP class. Its steps run inside the `job_runner`
workers (no process per run); a step *for each element* becomes one message per element, so
several workers share the elements. Start more `job-runner-worker` processes for more parallelism.

```php
use Itspirit\JobRunnerBundle\Attribute\{AsJob, JobParameter, JobStep};
use Itspirit\JobRunnerBundle\Job\JobInterface;
use Itspirit\JobRunnerBundle\JobContext;
use Pimcore\Model\DataObject\Product;
use Pimcore\Model\Element\{ElementDescriptor, ElementInterface};

#[AsJob('app:translate-products', description: 'Translates the products of a folder')]
#[JobParameter('folder', type: JobParameter::FOLDER, required: true)]
#[JobParameter('languages', type: JobParameter::LANGUAGE, multiple: true)]
final class TranslateProducts implements JobInterface
{
    public function elements(array $values): iterable  // when the job starts: ids, not objects
    {
        $products = new Product\Listing();
        $products->setCondition('path LIKE ?', [rtrim($values['folder'], '/').'/%']);

        return array_map(static fn ($id) => new ElementDescriptor('object', (int) $id), $products->loadIdList());
    }

    #[JobStep]
    public function prepare(JobContext $job): void { /* once, before the elements */ }

    #[JobStep(forEachElement: true)]
    public function translate(ElementInterface $product, JobContext $job): void
    {
        $languages = $job->input()['languages'] ?? [];
        // ... an exception here becomes a warning; the other elements go on
    }

    #[JobStep]
    public function finish(JobContext $job): void { $job->addFile(/* ... */); }
}
```

- The class is a service (autoconfigured) and is offered in the job definition like an allowed
  command - registering it is the permission, `allowed_commands` does not apply.
- Parameters are its `#[JobParameter]` attributes (`multiple`, `default`, `description`, type
  `bool` = checkbox); values arrive through `$job->input()`, elements as id, folders as path,
  uploads as file path.
- Steps run in the order of the methods. Progress is counted by the Job Runner (one per step
  call); `message()`, `log()`, `warning()`, `addFile()`, `addElement()` work as in commands, the
  calls of all workers are added up. A step run once that throws fails the run.
- A definition of a job class can offer it for the objects selected in a data object listing
  (`selection`: enabled, classes): *Start job* in the listing's toolbar or in a row's context menu
  opens the start dialog, the selected objects replace `elements()` (ADR-0011).
- A command still running when its worker is stopped (SIGTERM/SIGINT, e.g. a deployment) is
  stopped and its run fails - Symfony would end it with exit code 0.
- Long steps should check `$job->cancelled()` and report something (`message()`) at least every
  few minutes - the watchdog takes runs without a sign of life for 5 minutes as dead. The timeout
  is checked before each step call.
- `job-runner:demo-job` is an example.

## Operation

- **Workers must be restarted automatically.** Pimcore's Generic Execution Engine stops all
  messenger workers (`messenger:stop-workers`) when a step runs once or `stop_on_first_error` is set
  and the step fails - with supervisord's `autorestart` they come back at once. The Job Runner cannot
  prevent this.
- **Watchdog** (maintenance task): a run a worker is handling but that gave no sign of life for
  5 minutes fails - commands send a heartbeat by themselves, job class steps with every report
  (`message()`, `advance()`, ...), so long steps should report at least every few minutes. A webhook
  may wait as long as the job's timeout (an hour without one). A run no worker handled for 24 hours
  (queued behind others or between steps, message lost) fails too.
- **Several hosts:** the parallel limit (`maxParallel`), schedules, chains of follow-up jobs and
  the upload quota count under a Symfony lock -
  with workers on more than one host configure a shared lock store (`framework.lock`, e.g. Redis or
  the database).
- **Updates:** after updating the bundle run its database migrations:
  `bin/console doctrine:migrations:migrate --prefix='Itspirit\JobRunnerBundle'` (1.0: the run index
  table `job_runner_run`, filled from the existing runs, and the table of uploads). New installations get it from
  `pimcore:bundle:install`.
- **Uploads** for file parameters are limited by `max_upload_size` (and PHP's
  `upload_max_filesize`, `post_max_size`), `uploads_total_size` for all of them and 50 per user
  and day; they are deleted after 30 days. An upload belongs to its uploader. A field can restrict
  the type: `#[JobParameter('file', type: JobParameter::FILE, fileTypes: ['csv', 'xlsx'])]`.
  `var/job-runner` needs no execute permission for files and must be outside the document root
  (it is, in a standard Pimcore project).
- **Maintenance** deletes at most 2000 runs per call (the rest next time). It also finishes
  reports of a run's end (Studio message, follow-up jobs, loggers) that were not completed -
  because the worker died or a part failed, e.g. a mail server that was not reachable: what
  succeeded is not repeated, what failed is tried again after 10 minutes, 3 attempts in all. A
  mail may arrive twice if the worker died while sending it. The run shows in Studio what is
  missing; after the last attempt its log says so. This holds for runs that ended within the last
  30 days, however long they ran. If the watchdog fails a run whose command still runs on the same host, it stops that
  command.
- **Logs** stop at `max_log_size` (100 MB by default); lines are written whole.
- **Logs and files** of runs deleted otherwise (e.g. by the engine's own clean-up) are removed by
  the maintenance task after a day.

## Security notes

- Start values are passed as `--option=value` before `--`, positional arguments after it: a value
  starting with `-` cannot add options (e.g. `--env`) to the command.
- Elements and folders a user enters must be visible to the user (`view`). Scheduled starts and
  follow-up jobs use the job's own values.
- **Parameters are not secret.** Values are stored in the run, shown in its details and passed on
  the command line (visible to `ps` on the host). Keep secrets in the environment or a credential
  store the command reads - not in job parameters. Users without `job_runner_define` do not get the
  fixed arguments, parameter overrides, loggers and access lists of a job.
- Webhooks are logged as scheme, host and path (no credentials, no query string); headers and body
  are never logged, the answer only with `log_response`.
- Users without `job_runner_define` see a run's command without its arguments. The log names a
  shell command by its configured name, never its command line.
- **Starting a job is not a right on the elements it touches.** A job runs with the rights of the
  worker. Elements and folders a user *enters* are checked against the user's permissions; what
  the command or job class reads below them is not. Grant the right to start a job like the right
  to see what it processes and writes to its log, or let the job ask:
  `$job->starterMay($element)` (also `'publish'`, `'delete'`, ...) and `$job->starter()` in
  `JobContext` - scheduled runs have no starter and act as the system. `starterMay()` is `false`
  whenever it cannot decide: the starter was deleted or deactivated, or the run cannot be found.
- Requests that change something (POST, PUT, DELETE) must send `X-Requested-With: XMLHttpRequest`
  (CSRF protection; Studio does). Scripts calling the API must send it, too.
- `allowed_commands` matches command names, not aliases; `job-runner:start` is never allowed
  (it starts jobs without the permissions of Studio).
- Follow-up jobs start only if the run's starter may start them.
- With `email_domains`, e-mail loggers cannot send run logs outside the organisation.
- Personal data: runs store the starter's user id and the values entered; logs and result files
  may contain whatever the command writes. Clean-up (`keep_days`, the job's clean-up) deletes them.
- Vulnerabilities: see [SECURITY.md](SECURITY.md) (reporting, support until 31 December 2029).
  Releases are signed tags, verified before publishing; they carry SBOMs (CycloneDX), a VEX
  document and build provenance attestations. SECURITY.md says how to verify a release.
- The end of a run is published to the starter's own Studio Mercure topic only (run id, job id,
  state, owner - no output or values).

## Storage

- Logs: `var/log/job-runner/<run id>.log`, result files: `var/job-runner/<run id>/`.
- Both must be shared by the worker host and the hosts serving Studio and survive deployments.
- Studio: one *Job Runner* tab (sub tabs *Overview*, *Jobs*, *Runs*), opened from the left
  sidebar below the search; API under `<Studio API prefix>/job-runner` (`/pimcore-studio/api/job-runner` by default).

## Architecture decisions

See [docs/adr](docs/adr/README.md).

## Permissions

| Permission | Allows |
|---|---|
| `job_runner_view` | see the Job Runner, own runs and jobs (with their runs) not limited to others |
| `job_runner_execute` | start jobs not limited to others, cancel own runs |
| `job_runner_define` | create, edit, export and import jobs; see all jobs and runs |
| `job_runner_admin` | everything, incl. starting every job and cancelling runs of others |

Per job, *Access* limits who may start it and who sees it (and its runs) to users and roles.

Admins have all permissions. Grant them to roles under *System > Users & Roles*.

## Development

The tests run inside a Pimcore skeleton app with this bundle as path repository
([tests/ci/setup-app.sh](tests/ci/setup-app.sh)), the same in the CI
([.github/workflows/ci.yml](.github/workflows/ci.yml): PHP 8.4/8.5 against MySQL 8.4, MariaDB 10.11
and 11.4) and locally with Docker:

```bash
# a registered Pimcore product (https://license.pimcore.com/register) - passed on, never stored
export PIMCORE_ENCRYPTION_SECRET=... PIMCORE_INSTANCE_IDENTIFIER=... PIMCORE_PRODUCT_KEY=...
tests/ci/run-local.sh mariadb:11.4               # code style, phpstan, all tests
tests/ci/run-local.sh mysql:8.4 --filter JobRunTest
PIMCORE_MINOR=2026.4 tests/ci/run-local.sh mysql:8.4   # a certain minor version of Pimcore and Studio
```

Without a product key only code style, phpstan and the unit tests can run - the CI skips the
functional tests then (e.g. pull requests from forks).

Build the Studio plugin with `tools/build-plugin.sh` (requires Docker and unzip). It uses a pinned
container and a fixed path for reproducible archives. Commit `build-dist/`,
`docs/security/studio-runtime-packages.json`, `THIRD_PARTY_LICENSES.md` and
`THIRD_PARTY_NOTICES.txt`. CI rebuilds and compares these files byte for byte with
`tools/build-plugin.sh --verify` (ADR-0024). Use `npm run build` in `assets/studio` for local
development only.

The CI tests the PHP side with every supported Pimcore minor version. The plugin is built once,
against the oldest supported Studio (`@pimcore/studio-ui-bundle` in `assets/studio/package.json`),
and no test opens it in a browser: **before a release, open the Job Runner in the Studio of each
supported minor version** (overview, starting a job with parameters, a run's log).

## License

MIT, see [LICENSE](LICENSE). © SP Consult GmbH

See [third-party licenses](THIRD_PARTY_LICENSES.md) and [full notices](THIRD_PARTY_NOTICES.txt)
for the Studio plugin.
