<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Attribute;

/**
 * Options of a select parameter computed at runtime - name the service in
 * #[JobParameter(provider: ...)]; services implementing it are found
 * automatically (autoconfigure).
 */
interface ParameterOptions
{
    /** @return array<int|string, string> value => label */
    public function options(string $command, string $parameter): array;
}
