<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Pimcore\Bundle\GenericExecutionEngineBundle\Messenger\Messages\AbstractExecutionEngineMessage;

/** The step "run the console command" of a job run (transport job_runner). */
final class RunCommandMessage extends AbstractExecutionEngineMessage
{
}
