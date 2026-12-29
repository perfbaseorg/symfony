<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Command;

use Perfbase\Symfony\Buffer\BufferException;
use Perfbase\Symfony\Buffer\Sending;
use Perfbase\Symfony\Buffer\TraceBuffer;
use Perfbase\Symfony\Profiling\AbstractProfiler;
use Perfbase\Symfony\Support\TraceText;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class ShowCommand extends Command
{
    private Sending $sending;

    public function __construct(Sending $sending)
    {
        parent::__construct();
        $this->sending = $sending;
    }

    protected function configure(): void
    {
        $this->setName('perfbase:show')
            ->setDescription('Print what a trace holds, without sending it')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'Run this command, print its trace and send nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!function_exists('perfbase_decode')) {
            $output->writeln('<error>The installed Perfbase extension cannot print traces. Update it, then try again.</error>');

            return 1;
        }

        $command = $input->getOption('run');

        if (!is_string($command) || $command === '') {
            return $this->showNewest($output);
        }

        $status = 0;
        $failure = null;
        $traces = AbstractProfiler::capture(function () use ($command, $input, $output, &$status, &$failure): void {
            try {
                $status = $this->runCommand($command, $input, $output);
            } catch (Throwable $e) {
                // Thrown again below, once the trace of the failed run is printed.
                $failure = $e;
            }
        });

        if ($traces === [] && $failure === null) {
            $output->writeln('<error>Nothing was recorded. See "enabled", "include" and "exclude" in config/packages/perfbase.yaml.</error>');

            return 1;
        }

        $printed = $this->printTraces($traces, $output);
        if ($failure !== null) {
            throw $failure;
        }

        return $printed ? $status : 1;
    }

    /**
     * As bin/console runs it, with its events, which is where it is profiled.
     */
    private function runCommand(string $command, InputInterface $input, OutputInterface $output): int
    {
        $application = $this->getApplication();
        if ($application === null) {
            throw new \LogicException('perfbase:show has no console application.');
        }

        $run = new StringInput($command);
        $run->setInteractive($input->isInteractive() && !$run->hasParameterOption(['--no-interaction', '-n'], true));

        return $application->doRun($run, $output);
    }

    private function showNewest(OutputInterface $output): int
    {
        $buffer = $this->sending->buffer();

        if ($buffer === null) {
            $output->writeln($this->sending->mode() !== Sending::SYNC
                ? '<error>Perfbase: the sending mode cannot be used, the log says why.</error>'
                : '<error>Traces are sent at once, so none is waiting. Name a command: perfbase:show --run="..."</error>');

            return 1;
        }

        try {
            $newest = $buffer->newest();
        } catch (Throwable $e) {
            $message = 'the waiting traces could not be read (' . TraceBuffer::reason($e) . ').';
            $this->sending->log($message);
            $output->writeln('<error>Perfbase: ' . $message . '</error>');

            return 1;
        }

        if ($newest === null) {
            $output->writeln('No trace is waiting.');

            return 0;
        }

        return $this->printTraces([$newest], $output) ? 0 : 1;
    }

    /**
     * @param array<int, string> $traces
     */
    private function printTraces(array $traces, OutputInterface $output): bool
    {
        foreach ($traces as $payload) {
            $trace = perfbase_decode($payload);
            if ($trace === false) {
                $output->writeln('<error>The trace is damaged.</error>');

                return false;
            }
            foreach (TraceText::lines($trace) as $line) {
                // Raw: a trace may hold what looks like a colour tag.
                $output->writeln($line, OutputInterface::OUTPUT_RAW);
            }
        }

        return true;
    }
}
