<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Command;

use Itspirit\JobRunnerBundle\JobContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Demo and test job: a step per second with progress and message, optionally
 * a warning (-> finished with errors) or a failing exit code, a result file
 * at the end; its argument and options show every kind of start form field.
 * Allow it with job_runner.allowed_commands: ['job-runner:*'].
 */
#[AsCommand(name: 'job-runner:demo', description: 'Demo job: prints a line per second, optionally fails')]
final class DemoCommand extends Command
{
    public function __construct(private readonly JobContext $job)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('greeting', InputArgument::OPTIONAL, 'Text printed at the start', 'Hello')
            ->addOption('seconds', null, InputOption::VALUE_REQUIRED, 'How long the job runs', '5')
            ->addOption('tag', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tags printed at the start (several possible)')
            ->addOption('warn', null, InputOption::VALUE_NONE, 'Report a warning (run ends "finished with errors")')
            ->addOption('fail', null, InputOption::VALUE_NONE, 'End with an error (exit code 1)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln((string) $input->getArgument('greeting'));
        if ([] !== $tags = $input->getOption('tag')) {
            $output->writeln('Tags: '.implode(', ', $tags));
        }
        $seconds = max(0, (int) $input->getOption('seconds'));
        $this->job->total($seconds);
        for ($i = 1; $i <= $seconds; ++$i) {
            $this->job->message(\sprintf('Step %d of %d', $i, $seconds));
            $output->writeln(\sprintf('Step %d of %d', $i, $seconds));
            sleep(1);
            $this->job->advance();
        }
        if ($input->getOption('warn')) {
            $this->job->warning('Demo warning: something was skipped.');
        }
        if ($input->getOption('fail')) {
            ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln('Demo error: the job was asked to fail.');

            return Command::FAILURE;
        }
        $result = (string) tempnam(sys_get_temp_dir(), 'job-runner-demo');
        file_put_contents($result, \sprintf("Demo result\nGreeting: %s\nSteps: %d\n", $input->getArgument('greeting'), $seconds));
        $this->job->addFile($result, 'demo-result.txt');
        unlink($result);
        $this->job->message('Done');
        $output->writeln('Done.');

        return Command::SUCCESS;
    }
}
