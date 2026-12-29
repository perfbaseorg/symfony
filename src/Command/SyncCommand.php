<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Command;

use Perfbase\Symfony\Buffer\BufferException;
use Perfbase\Symfony\Buffer\Sender;
use Perfbase\Symfony\Buffer\Sending;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SyncCommand extends Command
{
    private Sending $sending;

    public function __construct(Sending $sending)
    {
        parent::__construct();
        $this->sending = $sending;
    }

    protected function configure(): void
    {
        $this->setName('perfbase:sync')
            ->setDescription('Send the buffered traces to Perfbase')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what is waiting and send nothing');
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

        if ($input->getOption('dry-run')) {
            try {
                $output->writeln(sprintf('%d traces waiting (%d bytes).', $buffer->count(), $buffer->bytes()));
            } catch (BufferException $e) {
                $this->sending->log($e->getMessage());
                $output->writeln('<error>Perfbase: ' . $e->getMessage() . '</error>');

                return 1;
            }

            return 0;
        }

        $sender = new Sender($this->sending);
        if (!$sender->run($buffer)) {
            $output->writeln('<error>Perfbase: ' . $sender->error() . '</error>');

            return 1;
        }

        $output->writeln(sprintf('Sent %d traces.', $sender->sent()));

        return 0;
    }
}
