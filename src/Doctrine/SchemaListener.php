<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Doctrine;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Perfbase\Symfony\Buffer\DatabaseBuffer;
use Perfbase\Symfony\Buffer\Sending;

/**
 * Makes the table known to Doctrine, so that `doctrine:migrations:diff` creates
 * it and never proposes to drop it.
 */
class SchemaListener
{
    private Sending $sending;
    private \Closure $connection;

    public function __construct(Sending $sending, \Closure $connection)
    {
        $this->sending = $sending;
        $this->connection = $connection;
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $table = $this->sending->table();

        if (
            $table !== null
            && $this->sending->mode() === Sending::DATABASE
            && $event->getEntityManager()->getConnection() === ($this->connection)()
            && !$event->getSchema()->hasTable($table)
        ) {
            DatabaseBuffer::defineTable($event->getSchema(), $table);
        }
    }
}
