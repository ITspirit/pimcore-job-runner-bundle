<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Attribute\JobParameter;

/** A message a job dispatches (ChainsAndActionsTest). */
#[JobParameter('limit', type: JobParameter::NUMBER, required: true)]
#[JobParameter('full', type: JobParameter::BOOL)]
final readonly class TestMessage
{
    public function __construct(public int $limit, public bool $full = false)
    {
    }
}
