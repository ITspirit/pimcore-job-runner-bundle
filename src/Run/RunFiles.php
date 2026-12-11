<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Run;

/**
 * Result files of runs (JobContext::addFile()), copied to
 * var/job-runner/<run id>/ - not public, downloaded through the Studio API.
 */
final class RunFiles
{
    public function __construct(private readonly string $dir)
    {
    }

    /** Copies $source into the run's folder; returns the stored name (unique within the run). */
    public function store(int $runId, string $source, ?string $name = null): string
    {
        if (!is_file($source)) {
            throw new \InvalidArgumentException(\sprintf('File "%s" does not exist.', $source));
        }
        $dir = $this->dir.'/'.$runId;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $name = self::safeName($name ?? basename($source));
        $stored = $name;
        for ($i = 2; file_exists($dir.'/'.$stored); ++$i) {
            $stored = pathinfo($name, \PATHINFO_FILENAME).'-'.$i.(pathinfo($name, \PATHINFO_EXTENSION) ? '.'.pathinfo($name, \PATHINFO_EXTENSION) : '');
        }
        if (!copy($source, $dir.'/'.$stored)) {
            throw new \RuntimeException(\sprintf('File "%s" could not be stored.', $source));
        }

        return $stored;
    }

    /** Path of a stored file, null if there is none (names are never paths). */
    public function path(int $runId, string $name): ?string
    {
        $path = $this->dir.'/'.$runId.'/'.$name;

        return $name === self::safeName($name) && is_file($path) ? $path : null;
    }

    /** Removes the files of the run. */
    public function delete(int $runId): void
    {
        $dir = $this->dir.'/'.$runId;
        array_map('unlink', glob($dir.'/*') ?: []);
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }

    /**
     * Keeps a file uploaded for a "file" parameter; the token (folder/name) is
     * the parameter's value, the command gets uploadPath(token).
     */
    public function storeUpload(string $source, string $name): string
    {
        $folder = bin2hex(random_bytes(8));
        $name = self::safeName($name);
        @mkdir($this->dir.'/uploads/'.$folder, 0775, true);
        if (!copy($source, $this->dir.'/uploads/'.$folder.'/'.$name)) {
            throw new \RuntimeException('The uploaded file could not be stored.');
        }

        return $folder.'/'.$name;
    }

    public function uploadPath(string $token): ?string
    {
        $parts = explode('/', $token);
        $path = $this->dir.'/uploads/'.$token;

        return 2 === \count($parts) && 1 === preg_match('/^[0-9a-f]{16}$/', $parts[0]) && $parts[1] === self::safeName($parts[1]) && is_file($path) ? $path : null;
    }

    /**
     * Runs that have a folder of files, last changed before $before.
     *
     * @return list<int>
     */
    public function runIds(int $before): array
    {
        $ids = [];
        foreach (glob($this->dir.'/*', \GLOB_ONLYDIR) ?: [] as $dir) {
            if (ctype_digit(basename($dir)) && filemtime($dir) < $before) {
                $ids[] = (int) basename($dir);
            }
        }

        return $ids;
    }

    /** Removes uploads older than $before (timestamp). */
    public function deleteUploadsBefore(int $before): void
    {
        foreach (glob($this->dir.'/uploads/*', \GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < $before) {
                array_map('unlink', glob($dir.'/*') ?: []);
                rmdir($dir);
            }
        }
    }

    private static function safeName(string $name): string
    {
        $name = trim(preg_replace('/[^\w.\- ]+/u', '_', basename($name)) ?? '', ' .');

        return '' === $name ? 'file' : $name;
    }
}
