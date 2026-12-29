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
    private string $table;
    private \Closure $connection;

    public function __construct(Sending $sending, string $table, \Closure $connection)
    {
        $this->sending = $sending;
        $this->table = $table;
        $this->connection = $connection;
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        if (
            $this->sending->mode() === Sending::DATABASE
            && $event->getEntityManager()->getConnection() === ($this->connection)()
            && !$event->getSchema()->hasTable($this->table)
        ) {
            DatabaseBuffer::defineTable($event->getSchema(), $this->table);
        }
    }
}
