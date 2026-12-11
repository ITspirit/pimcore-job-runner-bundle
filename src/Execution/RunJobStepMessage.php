<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Pimcore\Bundle\GenericExecutionEngineBundle\Messenger\Messages\AbstractExecutionEngineMessage;

/** A step of a job class for one element or once (RunJobStepHandler). */
final class RunJobStepMessage extends AbstractExecutionEngineMessage
{
}
