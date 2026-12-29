<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Command;

use Perfbase\Symfony\Buffer\DatabaseBuffer;
use Perfbase\Symfony\Buffer\Sending;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SetupCommand extends Command
{
    private Sending $sending;

    public function __construct(Sending $sending)
    {
        parent::__construct();
        $this->sending = $sending;
    }

    protected function configure(): void
    {
        $this->setName('perfbase:setup')
            ->setDescription('Create the table for the "database" sending mode')
            ->addOption('dump-sql', null, InputOption::VALUE_NONE, 'Show the statements, for your own migration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $buffer = $this->sending->buffer();

        if (!$buffer instanceof DatabaseBuffer) {
            $output->writeln('Only the sending mode "database" needs a table.');

            return 0;
        }

        if ($input->getOption('dump-sql')) {
            foreach ($buffer->schemaSql() as $sql) {
                $output->writeln($sql . ';', OutputInterface::OUTPUT_RAW);
            }

            return 0;
        }

        $output->writeln($buffer->createTable() ? 'The table was created.' : 'The table is there already.');

        return 0;
    }
}
