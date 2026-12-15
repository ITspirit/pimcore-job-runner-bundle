<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Run;

/**
 * Result files of runs (JobContext::addFile()), copied to
 * var/job-runner/<run id>/ - not public, downloaded through the Studio API.
 */
final class RunFiles
{
    /** Who uploaded a file (user id), next to the file - its name cannot be one of an upload (leading dot). */
    private const string OWNER_FILE = '.owner';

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
     * the parameter's value, the command gets uploadPath(token). The uploader
     * is noted: only they can start a job with it (ADR-0019).
     */
    public function storeUpload(string $source, string $name, ?int $owner = null): string
    {
        $folder = bin2hex(random_bytes(8));
        $name = self::safeName($name);
        @mkdir($this->dir.'/uploads/'.$folder, 0775, true);
        if (!copy($source, $this->dir.'/uploads/'.$folder.'/'.$name)) {
            throw new \RuntimeException('The uploaded file could not be stored.');
        }
        if (null !== $owner) {
            file_put_contents($this->dir.'/uploads/'.$folder.'/'.self::OWNER_FILE, (string) $owner);
        }

        return $folder.'/'.$name;
    }

    /**
     * Path of the uploaded file, null if there is none - or, with $owner, if
     * someone else uploaded it.
     */
    public function uploadPath(string $token, ?int $owner = null): ?string
    {
        $parts = explode('/', $token);
        $path = $this->dir.'/uploads/'.$token;
        if (2 !== \count($parts) || 1 !== preg_match('/^[0-9a-f]{16}$/', $parts[0]) || $parts[1] !== self::safeName($parts[1]) || self::OWNER_FILE === $parts[1] || !is_file($path)) {
            return null;
        }
        if (null !== $owner && (string) $owner !== @file_get_contents($this->dir.'/uploads/'.$parts[0].'/'.self::OWNER_FILE)) {
            return null;
        }

        return $path;
    }

    /** Number of uploads of the user since $since (timestamp). */
    public function uploadsSince(int $owner, int $since): int
    {
        $count = 0;
        foreach (glob($this->dir.'/uploads/*/'.self::OWNER_FILE) ?: [] as $file) {
            if (filemtime($file) >= $since && (string) $owner === file_get_contents($file)) {
                ++$count;
            }
        }

        return $count;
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
                array_map('unlink', [...(glob($dir.'/*') ?: []), ...(glob($dir.'/'.self::OWNER_FILE) ?: [])]);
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
