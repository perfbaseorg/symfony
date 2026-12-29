<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Command;

use Perfbase\Symfony\Buffer\BufferException;
use Perfbase\Symfony\Buffer\Sending;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class ClearCommand extends Command
{
    private Sending $sending;

    public function __construct(Sending $sending)
    {
        parent::__construct();
        $this->sending = $sending;
    }

    protected function configure(): void
    {
        $this->setName('perfbase:clear')
            ->setDescription('Delete the buffered traces without sending them')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Do not ask first');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $buffer = $this->sending->buffer();

        if ($buffer === null) {
            // A mode that cannot be used must not look like success to cron.
            if ($this->sending->mode() !== Sending::SYNC) {
                $output->writeln('<error>Perfbase: the sending mode cannot be used, the log says why.</error>');

                return 1;
            }

            $output->writeln('Traces are sent at once (sending mode "sync"), nothing is buffered.');

            return 0;
        }

        try {
            $waiting = $buffer->count();
        } catch (BufferException $e) {
            $this->sending->log($e->getMessage());
            $output->writeln('<error>Perfbase: ' . $e->getMessage() . '</error>');

            return 1;
        }
        $style = new SymfonyStyle($input, $output);

        if (
            $waiting === 0
            || (!$input->getOption('force') && !$style->confirm("Delete $waiting waiting traces unsent?", false))
        ) {
            $output->writeln('Nothing was deleted.');

            return 0;
        }

        $output->writeln(sprintf('Deleted %d traces.', $buffer->clear()));
        $buffer->renewCachedBytes();

        return 0;
    }
}
