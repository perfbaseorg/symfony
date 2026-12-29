<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Buffer;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Throwable;

/**
 * One row per trace, through Doctrine DBAL. Every step is a single statement:
 * no transaction and no lock is held while a trace is sent.
 */
class DatabaseBuffer extends TraceBuffer
{
    /** How much payload is fetched at once: MySQL holds a whole result in memory. */
    private const FETCH_BYTES = 2097152;

    private const FREE = '(claim IS NULL OR claimed_until <= ?)';

    private Connection $connection;
    private string $table;

    public function __construct(Sending $sending, Connection $connection, string $table)
    {
        parent::__construct($sending);
        $this->connection = $connection;
        $this->table = $table;
    }

    /**
     * Add the table to a schema.
     */
    public static function defineTable(Schema $schema, string $name): void
    {
        $table = $schema->createTable($name);
        $table->addColumn('id', 'bigint', ['autoincrement' => true]);
        $table->addColumn('uuid', 'string', ['length' => 36]);
        // Text, because a MySQL BLOB holds only 64 kB and PostgreSQL returns streams.
        $table->addColumn('payload', 'text');
        $table->addColumn('extension_version', 'string', ['length' => 64]);
        $table->addColumn('wire_version', 'integer');
        $table->addColumn('created_at', 'string', ['length' => 20]);
        $table->addColumn('size', 'integer');
        $table->addColumn('claim', 'string', ['length' => 32, 'notnull' => false]);
        $table->addColumn('claimed_until', 'bigint', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $index = str_replace('.', '_', $name);
        // The order of sending.
        $table->addIndex(['created_at', 'id'], $index . '_order');
        $table->addIndex(['claim'], $index . '_claim');
    }

    /**
     * The statements that create the table.
     *
     * @return array<int, string>
     */
    public function schemaSql(): array
    {
        $schema = new Schema();
        self::defineTable($schema, $this->table);

        return $schema->toSql($this->connection->getDatabasePlatform());
    }

    /**
     * Create the table unless it is there.
     */
    public function createTable(): bool
    {
        $manager = method_exists($this->connection, 'createSchemaManager')
            ? $this->connection->createSchemaManager()
            : $this->connection->getSchemaManager(); // @phpstan-ignore-line DBAL 2
        if ($manager->tablesExist([$this->table])) {
            return false;
        }

        foreach ($this->schemaSql() as $sql) {
            $this->connection->executeStatement($sql);
        }

        return true;
    }

    protected function scope(): string
    {
        return 'database|' . $this->table;
    }

    protected function isolated(Closure $store): void
    {
        if (!$this->connection->isTransactionActive()) {
            $store();

            return;
        }

        // A savepoint: on PostgreSQL a failed statement would otherwise spoil the app's transaction.
        $this->connection->createSavepoint('perfbase_trace');
        try {
            $store();
        } catch (Throwable $e) {
            $this->connection->rollbackSavepoint('perfbase_trace');
            throw $e;
        }
        $this->connection->releaseSavepoint('perfbase_trace');
    }

    protected function write(array $header, string $payload): void
    {
        $this->connection->insert($this->table, [
            'uuid' => $header['id'],
            'payload' => base64_encode($payload),
            'extension_version' => $header['v'],
            'wire_version' => $header['w'],
            'created_at' => $header['t'],
            'size' => strlen($payload),
        ]);
    }

    public function count(): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$this->table}");
    }

    public function bytes(): int
    {
        return (int) $this->connection->fetchOne("SELECT COALESCE(SUM(size), 0) FROM {$this->table}");
    }

    public function newest(): ?string
    {
        $encoded = $this->connection->fetchOne($this->connection->getDatabasePlatform()->modifyLimitQuery(
            "SELECT payload FROM {$this->table} ORDER BY created_at DESC, id DESC",
            1
        ));
        $payload = is_string($encoded) ? base64_decode($encoded, true) : false;

        return $payload === false ? null : $payload;
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $candidates = $this->connection->fetchAllAssociative(
            $this->connection->getDatabasePlatform()->modifyLimitQuery(
                "SELECT id, size FROM {$this->table} WHERE " . self::FREE . ' ORDER BY created_at, id',
                self::BATCH_TRACES
            ),
            [$now]
        );

        if ($candidates === []) {
            return null;
        }

        $ids = [];
        $bytes = self::BODY_BYTES;
        $groups = [];
        $group = 0;
        $groupBytes = 0;
        foreach ($candidates as $row) {
            $size = (int) $row['size'];
            $bytes += self::bytesInRequest($size);
            if ($ids !== [] && $bytes > self::BATCH_BYTES) {
                break;
            }

            if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
                $group++;
                $groupBytes = 0;
            }
            $groupBytes += $size;
            $ids[] = $groups[$group][] = $row['id'];
        }

        // The condition is checked again on each row, so another run cannot claim it too.
        $this->connection->executeStatement(
            "UPDATE {$this->table} SET claim = ?, claimed_until = ? WHERE " . self::FREE
                . ' AND id IN (' . self::placeholders($ids) . ')',
            array_merge([$token, $now + self::CLAIM_SECONDS, $now], $ids)
        );

        $traces = [];
        $damaged = [];
        foreach ($groups as $group) {
            $rows = $this->connection->fetchAllAssociative(
                "SELECT * FROM {$this->table} WHERE claim = ? AND id IN (" . self::placeholders($group) . ')'
                    . ' ORDER BY created_at, id',
                array_merge([$token], $group)
            );

            // Each row is dropped once decoded, so no payload is held as text and bytes.
            while (($row = array_shift($rows)) !== null) {
                $payload = base64_decode((string) $row['payload'], true);
                $wireVersion = (int) $row['wire_version'];

                if (
                    $payload === false
                    || $payload === ''
                    || strlen($payload) !== (int) $row['size']
                    || !self::validHeader($row['uuid'], $wireVersion, $row['extension_version'], $row['created_at'])
                ) {
                    $damaged[] = $row['id'];
                    continue;
                }

                $traces[] = [
                    'key' => $row['id'],
                    'id' => (string) $row['uuid'],
                    'w' => $wireVersion,
                    'v' => (string) $row['extension_version'],
                    't' => (string) $row['created_at'],
                    'payload' => $payload,
                ];
            }
        }

        $this->delete($damaged);

        return ['traces' => $traces, 'damaged' => count($damaged)];
    }

    public function release(string $token): void
    {
        $this->connection->executeStatement(
            "UPDATE {$this->table} SET claim = NULL, claimed_until = NULL WHERE claim = ?",
            [$token]
        );
    }

    public function delete(array $keys): void
    {
        if ($keys !== []) {
            $this->connection->executeStatement(
                "DELETE FROM {$this->table} WHERE id IN (" . self::placeholders($keys) . ')',
                array_values($keys)
            );
        }
    }

    public function expire(int $before): int
    {
        return (int) $this->connection->executeStatement(
            "DELETE FROM {$this->table} WHERE " . self::FREE . ' AND created_at < ?',
            [time(), gmdate('Y-m-d\TH:i:s\Z', $before)]
        );
    }

    public function clear(): int
    {
        return (int) $this->connection->executeStatement("DELETE FROM {$this->table}");
    }

    /** @param array<mixed> $values */
    private static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
