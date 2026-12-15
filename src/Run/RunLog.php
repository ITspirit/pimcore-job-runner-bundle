<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Run;

/**
 * Output of a run as log file in Pimcore's log directory
 * (var/log/job-runner/<run id>.log), every line with a time stamp; lines
 * from stderr are marked "!". A log stops growing at $maxBytes
 * (job_runner.max_log_size; 0 = no limit) with a last line that says so
 * (ADR-0019).
 */
final class RunLog
{
    public function __construct(private readonly string $logDir, private readonly int $maxBytes = 0)
    {
    }

    public function append(int $runId, string $output, bool $error = false): void
    {
        $lines = preg_split('/\R/', rtrim($output, "\r\n")) ?: [];
        $prefix = date('Y-m-d H:i:s').($error ? ' ! ' : ' | ');
        $text = implode('', array_map(static fn (string $line) => $prefix.$line."\n", $lines));
        if (!is_dir($this->dir())) {
            @mkdir($this->dir(), 0775, true);
        }
        $path = $this->path($runId);
        if ($this->maxBytes > 0) {
            clearstatcache(true, $path);
            $size = is_file($path) ? (int) filesize($path) : 0;
            if ($size >= $this->maxBytes) {
                return; // full: the line saying so is already there
            }
            if ($size + \strlen($text) > $this->maxBytes) {
                $text = mb_strcut($text, 0, $this->maxBytes - $size, 'UTF-8');
                $text .= ('' === $text || str_ends_with($text, "\n") ? '' : "\n")
                    .date('Y-m-d H:i:s').\sprintf(' ! Log truncated: it reached %d MB (job_runner.max_log_size) - further output is dropped.', intdiv($this->maxBytes, 1024 * 1024))."\n";
            }
        }
        file_put_contents($path, $text, \FILE_APPEND | \LOCK_EX);
    }

    /**
     * What was written since $offset (bytes), at most $maxBytes; and the
     * offset to continue from - for following a running log.
     *
     * @return array{string, int}
     */
    public function readFrom(int $runId, int $offset, int $maxBytes = 512 * 1024): array
    {
        $path = $this->path($runId);
        $size = is_file($path) ? (int) filesize($path) : 0;
        if ($offset >= $size) {
            return ['', $size];
        }
        if ($size - $offset > $maxBytes) {
            // Too much: the end only, from a line start.
            $tail = (string) file_get_contents($path, false, null, $size - $maxBytes);
            $offset = $size - $maxBytes + (int) strpos($tail, "\n") + 1;
        }
        $text = (string) file_get_contents($path, false, null, $offset, $size - $offset);
        // Only complete lines - the rest follows with the next call.
        $end = strrpos($text, "\n");
        $text = false === $end ? '' : substr($text, 0, $end + 1);

        return [$text, $offset + \strlen($text)];
    }

    /**
     * Runs that have a log, last written before $before.
     *
     * @return list<int>
     */
    public function runIds(int $before): array
    {
        $ids = [];
        foreach (glob($this->dir().'/*.log') ?: [] as $file) {
            if (ctype_digit(basename($file, '.log')) && filemtime($file) < $before) {
                $ids[] = (int) basename($file, '.log');
            }
        }

        return $ids;
    }

    public function path(int $runId): string
    {
        return $this->dir().'/'.$runId.'.log';
    }

    private function dir(): string
    {
        return $this->logDir.'/job-runner';
    }
}
