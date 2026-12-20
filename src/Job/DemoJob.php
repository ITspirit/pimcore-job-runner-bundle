<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Job;

use Itspirit\JobRunnerBundle\Attribute\AsJob;
use Itspirit\JobRunnerBundle\Attribute\JobParameter;
use Itspirit\JobRunnerBundle\Attribute\JobStep;
use Itspirit\JobRunnerBundle\JobContext;
use Pimcore\Model\DataObject;
use Pimcore\Model\Element\ElementDescriptor;
use Pimcore\Model\Element\ElementInterface;

/**
 * Demo job class: the data objects in a folder, processed in parallel by all
 * workers - one warning for each object without key, as an example of an
 * element that fails.
 */
#[AsJob('job-runner:demo-job', description: 'Demo job class: visits the data objects of a folder in parallel')]
#[JobParameter('folder', type: JobParameter::FOLDER, label: 'Folder', required: true, default: '/')]
#[JobParameter('limit', type: JobParameter::NUMBER, label: 'At most', min: 1, max: 10000, default: '100')]
#[JobParameter('seconds', type: JobParameter::NUMBER, label: 'Seconds per object', min: 0, max: 10, default: '0')]
final class DemoJob implements JobInterface
{
    public function elements(array $values): iterable
    {
        $listing = new DataObject\Listing();
        $listing->setCondition('path LIKE ?', [rtrim((string) $values['folder'], '/').'/%']);
        $listing->setOrderKey('id');
        $listing->setLimit((int) ($values['limit'] ?? 100));
        $listing->setUnpublished(true);

        return array_map(static fn ($id) => new ElementDescriptor('object', (int) $id), $listing->loadIdList());
    }

    #[JobStep]
    public function prepare(JobContext $job): void
    {
        $job->message('Visiting the objects in '.$job->input()['folder']);
    }

    #[JobStep(forEachElement: true)]
    public function visit(ElementInterface $object, JobContext $job): void
    {
        usleep((int) (1_000_000 * (float) ($job->input()['seconds'] ?? 0)));
        if ('' === (string) $object->getKey()) {
            throw new \RuntimeException('no key');
        }
        // The right to start the job is not the right to see every object below the folder.
        if (!$job->starterMay($object)) {
            $job->warning(\sprintf('Object %d skipped: not visible to the user who started the job.', $object->getId()));

            return;
        }
        $job->log(\sprintf('Object %d: %s', $object->getId(), $object->getRealFullPath()));
    }

    #[JobStep]
    public function finish(JobContext $job): void
    {
        $job->message('Done');
    }
}
