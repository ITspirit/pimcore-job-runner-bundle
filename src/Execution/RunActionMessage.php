<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Pimcore\Bundle\GenericExecutionEngineBundle\Messenger\Messages\AbstractExecutionEngineMessage;

/** A webhook to send or a message to dispatch (RunActionHandler, ADR-0009). */
final class RunActionMessage extends AbstractExecutionEngineMessage
{
}
