<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Command;

use Itspirit\JobRunnerBundle\Attribute\JobParameter;
use Itspirit\JobRunnerBundle\JobContext;
use Pimcore\Model\DataObject;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Demo of the start form field types (#[JobParameter]) - prints what it got;
 * with "element" as context parameter it can be started from the data object
 * tree.
 */
#[AsCommand(name: 'job-runner:demo-parameters', description: 'Demo job: start form field types, prints the values it got')]
#[JobParameter('mode', type: JobParameter::SELECT, label: 'Mode', options: ['full' => 'Full export', 'delta' => 'Changes only'], required: true)]
#[JobParameter('limit', type: JobParameter::NUMBER, label: 'Limit', min: 1, max: 1000)]
#[JobParameter('since', type: JobParameter::DATE, label: 'Changed since')]
#[JobParameter('code', type: JobParameter::TEXT, label: 'Code (3 capital letters)', pattern: '^[A-Z]{3}$')]
#[JobParameter('element', type: JobParameter::ELEMENT, label: 'Data object')]
#[JobParameter('folder', type: JobParameter::FOLDER, label: 'Asset folder', elementType: 'asset')]
#[JobParameter('class', type: JobParameter::CLASS_NAME, label: 'Class')]
#[JobParameter('language', type: JobParameter::LANGUAGE, label: 'Languages')]
#[JobParameter('file', type: JobParameter::FILE, label: 'File', fileTypes: ['csv', 'txt'])]
final class DemoParametersCommand extends Command
{
    private const array OPTIONS = ['mode', 'limit', 'since', 'code', 'element', 'folder', 'class', 'language', 'file'];

    public function __construct(private readonly JobContext $job)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        foreach (self::OPTIONS as $name) {
            $this->addOption($name, null, 'language' === $name ? InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY : InputOption::VALUE_REQUIRED);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach (self::OPTIONS as $name) {
            $value = $input->getOption($name);
            if (null !== $value && [] !== $value) {
                $output->writeln(\sprintf('%s: %s', $name, \is_array($value) ? implode(', ', $value) : (string) $value));
            }
        }
        if (null !== $id = $input->getOption('element')) {
            $object = DataObject::getById((int) $id);
            if (null !== $object) {
                $this->job->addElement($object);
            }
        }
        if (null !== $file = $input->getOption('file')) {
            $output->writeln(\sprintf('File size: %d bytes', filesize((string) $file)));
        }

        return Command::SUCCESS;
    }
}
