<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle;

use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Itspirit\JobRunnerBundle\Run\RunFiles;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Model\User;

/**
 * For commands started by the Job Runner: input, progress, messages,
 * warnings and results of the run. Outside the Job Runner (plain CLI)
 * runId() is null, input() is empty and everything else does nothing - the
 * command works the same.
 *
 *     public function __construct(private JobContext $job) { parent::__construct(); }
 *
 *     $this->job->total(count($ids));
 *     foreach ($ids as $id) {
 *         $this->job->message("Product $id");
 *         // ...
 *         $this->job->advance();
 *     }
 *     $this->job->warning('3 products skipped');   // run ends "finished with errors"
 *     $this->job->addFile($csv, 'export.csv');     // download in Studio
 *     $this->job->addElement($asset);              // "open" link in Studio
 */
final class JobContext
{
    /** Environment variable the Job Runner sets for the command's process. */
    public const string RUN_ID_VARIABLE = 'JOB_RUNNER_RUN_ID';

    /** Warnings kept in the run (all are counted and written to the log). */
    public const int MAX_WARNINGS = 100;

    /** Progress and message are written at most this often (seconds). */
    private const float FLUSH_INTERVAL = 1.0;

    private int $total = 0;

    private int $done = 0;

    /** Not yet written: a new total, steps done, message, warnings, results. */
    private ?int $newTotal = null;

    private int $advanced = 0;

    private ?string $message = null;

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<array<string, mixed>> */
    private array $artifacts = [];

    private bool $dirty = false;

    private float $flushed = 0.0;

    public function __construct(
        private readonly RunRepository $runs,
        private readonly RunLog $log,
        private readonly RunFiles $files,
        private readonly ?int $boundRunId = null,
        /** @var array<string, mixed>|null */
        private readonly ?array $boundValues = null,
    ) {
    }

    public function __destruct()
    {
        $this->flush();
    }

    /**
     * A context for the run - for job classes, which run inside the worker
     * (ADR-0008); $values are what input() returns.
     *
     * @param array<string, mixed>|null $values
     */
    public function forRun(int $runId, ?array $values = null): self
    {
        return new self($this->runs, $this->log, $this->files, $runId, $values);
    }

    public function runId(): ?int
    {
        if (null !== $this->boundRunId) {
            return $this->boundRunId;
        }
        $id = getenv(self::RUN_ID_VARIABLE);

        return false === $id || '' === $id ? null : (int) $id;
    }

    /**
     * Field values of the input object as they were at the start, normalized
     * like Pimcore's normalizer does (relations as {type, id}, localized
     * fields by language); the start form values for jobs without input class;
     * for job classes the values that apply (defaults, fixed values, element
     * ids, paths of uploads).
     *
     * @return array<string, mixed>
     */
    public function input(): array
    {
        if (null !== $this->boundValues) {
            return $this->boundValues;
        }
        $context = $this->context();

        return $context['input']['values'] ?? $context['values'] ?? [];
    }

    /**
     * The parameters as they reached the command, job class or action - the
     * same for all of them: defaults and fixed values of the definition
     * applied, elements as id, folders as path, uploads as path of the file,
     * normalized like on the command line (flags true, lists as lists; what
     * was not given is missing). input() is what the user entered.
     *
     * @return array<string, bool|string|list<string>>
     */
    public function effectiveParameters(): array
    {
        return $this->boundValues ?? $this->context()['effective'] ?? [];
    }

    /** The user who started the run; null for scheduled runs, console starts without --user and outside a run. */
    public function starter(): ?User
    {
        $id = null === $this->runId() ? null : ($this->runs->get($this->runId())['ownerId'] ?? null);

        return null === $id || $id <= 0 ? null : User::getById($id);
    }

    /**
     * Whether the starter of the run has the permission on the element. The
     * right to start a job says nothing about the elements it touches: a job
     * that should respect the starter's element permissions asks here (ADR-0022).
     *
     * - outside a run (a command called on the console): true - nobody started it through the Job Runner
     * - a run of the system (schedule, console start without --user: owner 0): true
     * - a run of a user: whether that user is active and has the permission
     * - anything else - the run or its owner cannot be found, the user was deleted: false (ADR-0025)
     */
    public function starterMay(ElementInterface $element, string $permission = 'view'): bool
    {
        if (null === $this->runId()) {
            return true;
        }
        $ownerId = $this->runs->get($this->runId())['ownerId'] ?? null;
        if (null === $ownerId || $ownerId < 0) {
            return false;
        }
        if (JobStarter::SYSTEM_USER === $ownerId) {
            return true;
        }
        // Read from the database, not from Pimcore's runtime cache: a worker lives long, and a user
        // deactivated since it started must not pass as active.
        try {
            $starter = new User();
            $starter->getDao()->getById($ownerId);
        } catch (\Throwable) {
            return false;
        }

        return $starter->isActive() && $element->isAllowed($permission, $starter);
    }

    /** The input object itself (current state), null without one. */
    public function inputObject(): ?Concrete
    {
        $id = $this->context()['input']['id'] ?? null;
        $object = null === $id ? null : Concrete::getById($id);

        return $object instanceof Concrete ? $object : null;
    }

    /** Whether the run was cancelled - long steps of job classes should stop then. */
    public function cancelled(): bool
    {
        return null !== $this->runId() && 'cancelled' === $this->runs->state($this->runId());
    }

    /** Number of steps; resets the progress (progress bar in Studio). */
    public function total(int $total): void
    {
        $this->total = $this->newTotal = max(0, $total);
        $this->done = $this->advanced = 0;
        $this->changed();
    }

    public function advance(int $steps = 1): void
    {
        $this->done += $steps;
        $this->advanced += $steps;
        $this->changed($this->total > 0 && $this->done >= $this->total);
    }

    /** What the job is doing right now (shown above the progress bar). */
    public function message(string $message): void
    {
        $this->message = $message;
        $this->changed();
    }

    /** A line in the run's log (commands can simply write to their output). */
    public function log(string $line): void
    {
        if (null !== $this->runId()) {
            $this->log->append($this->runId(), $line);
        }
    }

    /**
     * Something went wrong but the job goes on: written to the log, listed in
     * Studio, and the run ends as "finished with errors" instead of
     * "finished" (a failing exit code still makes it "failed").
     */
    public function warning(string $warning): void
    {
        if (null === $this->runId()) {
            return;
        }
        $this->warnings[] = $warning;
        $this->log->append($this->runId(), 'Warning: '.$warning, true);
        // written with the next flush (at the latest when the command or the job step ends) - many warnings, few writes
        $this->changed();
    }

    /** Offers a copy of the file as download of the run. */
    public function addFile(string $path, ?string $name = null, ?string $label = null): void
    {
        if (null === $this->runId()) {
            return;
        }
        $stored = $this->files->store($this->runId(), $path, $name);
        $this->artifacts[] = ['type' => 'file', 'name' => $stored, 'label' => $label ?? $stored, 'size' => (int) filesize($path)];
        $this->changed(true);
    }

    /** Links an element (e.g. a created asset) to the run, opened from Studio. */
    public function addElement(ElementInterface $element, ?string $label = null): void
    {
        if (null === $this->runId()) {
            return;
        }
        $this->artifacts[] = [
            'type' => ElementService::getElementType($element),
            'id' => (int) $element->getId(),
            'label' => $label ?? $element->getRealFullPath(),
        ];
        $this->changed(true);
    }

    /**
     * Writes what is pending (also on destruction) - adding to what others
     * wrote, several workers report on the same run (RunRepository::report()).
     */
    public function flush(): void
    {
        if (!$this->dirty || null === $this->runId()) {
            return;
        }
        $this->runs->report($this->runId(), $this->newTotal, $this->advanced, $this->message, $this->warnings, $this->artifacts, self::MAX_WARNINGS);
        $this->newTotal = $this->message = null;
        $this->advanced = 0;
        $this->warnings = $this->artifacts = [];
        $this->dirty = false;
        $this->flushed = microtime(true);
    }

    /**
     * Writes what is pending if warnings or results wait, or if the last
     * write is FLUSH_INTERVAL ago - for job class steps, whose context lives
     * as long as the worker handles messages of the run (ADR-0019).
     */
    public function flushIfDue(): void
    {
        if ([] !== $this->warnings || [] !== $this->artifacts || microtime(true) - $this->flushed >= self::FLUSH_INTERVAL) {
            $this->flush();
        }
    }

    private function changed(bool $now = false): void
    {
        $this->dirty = true;
        if ($now || microtime(true) - $this->flushed >= self::FLUSH_INTERVAL) {
            $this->flush();
        }
    }

    /** @return array<string, mixed> */
    private function context(): array
    {
        return null === $this->runId() ? [] : ($this->runs->context($this->runId()) ?? []);
    }
}
