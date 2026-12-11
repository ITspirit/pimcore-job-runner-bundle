<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Attribute;

/**
 * A step of a job class, in the order of the methods. A step for each element
 * gets one message per element of JobInterface::elements() - processed in
 * parallel by all workers - and is called as method(ElementInterface, JobContext);
 * other steps run once as method(JobContext).
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class JobStep
{
    public function __construct(public bool $forEachElement = false)
    {
    }
}
