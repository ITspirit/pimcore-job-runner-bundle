<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Run;

/**
 * A run as the API returns it: the fields listed here and no others, so a
 * field added to the run's data is not published by accident (ADR-0021).
 *
 * The command line with its arguments - fixed arguments and values of the
 * definition - is only for who defines jobs; everyone else gets the command's
 * name (ADR-0019).
 */
final class RunView
{
    /** Fields of RunRepository's run every viewer gets as they are. */
    private const array FIELDS = [
        'id', 'name', 'definition', 'commandName', 'state', 'error', 'exitCode', 'values', 'progress', 'message', 'warnings',
        'warningCount', 'artifacts', 'scheduled', 'element', 'selection', 'previous', 'reportFailed', 'input', 'ownerId', 'owner', 'created', 'modified',
    ];

    /**
     * @param array<string, mixed> $run     RunRepository::get() / list()
     * @param bool                 $defines whether the viewer defines jobs (job_runner_define or job_runner_admin)
     *
     * @return array<string, mixed>
     */
    public static function of(array $run, bool $defines): array
    {
        $view = [];
        foreach (self::FIELDS as $field) {
            $view[$field] = $run[$field] ?? null;
        }
        $view['command'] = $defines ? ($run['command'] ?? '') : ($run['commandName'] ?? '');

        return $view;
    }
}
