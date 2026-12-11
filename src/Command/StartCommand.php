<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Command;

use Itspirit\JobRunnerBundle\Definition\JobDefinition;
use Itspirit\JobRunnerBundle\Definition\JobDefinitionRepository;
use Itspirit\JobRunnerBundle\Execution\InvalidInput;
use Itspirit\JobRunnerBundle\Execution\JobStarter;
use Itspirit\JobRunnerBundle\Run\RunLog;
use Itspirit\JobRunnerBundle\Run\RunRepository;
use Pimcore\Model\DataObject;
use Pimcore\Model\User;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Starts a job from the console (cron of another system, deployment, scripts):
 * like the start dialog, without a user as the schedule does - or as --user,
 * with that user's permissions. --wait follows the log and returns 0 only for
 * a run that finished without errors.
 */
#[AsCommand(name: 'job-runner:start', description: 'Starts a Job Runner job')]
final class StartCommand extends Command
{
    private const int POLL_SECONDS = 2;

    public function __construct(
        private readonly JobDefinitionRepository $definitions,
        private readonly JobStarter $starter,
        private readonly RunRepository $runs,
        private readonly RunLog $log,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('job', InputArgument::REQUIRED, 'Id or name of the job')
            ->addOption('value', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Start value name=value (repeat a name for several values, "name" alone = checked)')
            ->addOption('input', null, InputOption::VALUE_REQUIRED, 'Input object (id or path) of a job with an input class')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Start as this user (permissions apply, runs show as theirs)')
            ->addOption('wait', null, InputOption::VALUE_NONE, 'Wait for the end of the run and print its log');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $job = (string) $input->getArgument('job');
        $definition = $this->definitions->get($job) ?? current(array_filter($this->definitions->all(), static fn (JobDefinition $d) => $d->name === $job)) ?: null;
        if (null === $definition) {
            $output->writeln(\sprintf('<error>No job "%s".</error>', $job));

            return self::FAILURE;
        }
        $user = null;
        if (null !== $input->getOption('user')) {
            $user = User::getByName((string) $input->getOption('user'));
            if (!$user instanceof User || !$user->isActive() || !$definition->canExecute($user)) {
                $output->writeln('<error>The user does not exist or may not start this job.</error>');

                return self::FAILURE;
            }
        }
        $object = null;
        if (null !== $reference = $input->getOption('input')) {
            $object = is_numeric($reference) ? DataObject\Concrete::getById((int) $reference) : DataObject\Concrete::getByPath((string) $reference);
            if (!$object instanceof DataObject\Concrete) {
                $output->writeln(\sprintf('<error>No object "%s".</error>', $reference));

                return self::FAILURE;
            }
        }

        try {
            $run = $this->starter->start($definition, $user?->getId(), self::values($input->getOption('value')), $object);
        } catch (InvalidInput $e) {
            $output->writeln('<error>'.$e->text($this->translator).'</error>');

            return self::FAILURE;
        }
        $output->writeln(\sprintf('Run %d of "%s" started.', $run, $definition->name));
        if (!$input->getOption('wait')) {
            return self::SUCCESS;
        }

        $offset = 0;
        do {
            sleep(self::POLL_SECONDS);
            $state = (string) ($this->runs->get($run)['state'] ?? 'failed');
            [$text, $offset] = $this->log->readFrom($run, $offset);
            $output->write($text, false, OutputInterface::OUTPUT_RAW);
        } while (!\in_array($state, JobDefinition::RUN_END_STATES, true));
        $output->writeln(\sprintf('Run %d: %s', $run, $state));

        return 'finished' === $state ? self::SUCCESS : self::FAILURE;
    }

    /**
     * "name=value" options as start values: a repeated name becomes a list,
     * a name without "=" is a checked flag.
     *
     * @param list<string> $options
     *
     * @return array<string, string|true|list<string>>
     */
    public static function values(array $options): array
    {
        $values = [];
        foreach ($options as $option) {
            if (!str_contains($option, '=')) {
                $values[$option] = true;
                continue;
            }
            [$name, $value] = explode('=', $option, 2);
            $values[$name] = \array_key_exists($name, $values) ? [...(array) $values[$name], $value] : $value;
        }

        return $values;
    }
}
