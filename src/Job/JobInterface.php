<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Job;

use Pimcore\Model\Element\ElementDescriptor;
use Pimcore\Model\Element\ElementInterface;

/**
 * A job class: steps (#[JobStep] methods) run inside the workers, steps for
 * each element in parallel; parameters are #[JobParameter] attributes of the
 * class, their values arrive through JobContext::input(). Register it with
 * #[AsJob] (ADR-0008).
 */
interface JobInterface
{
    /**
     * Elements the steps "for each element" process - determined when the
     * job starts.
     *
     * @param array<string, mixed> $values values of the parameters
     *
     * @return iterable<ElementInterface|ElementDescriptor>
     */
    public function elements(array $values): iterable;
}
