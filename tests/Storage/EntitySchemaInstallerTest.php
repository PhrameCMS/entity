<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Storage;

use PHPUnit\Framework\TestCase;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;

final class EntitySchemaInstallerTest extends TestCase
{
    public function testInstallsEntitiesAndRevisionsTablesIdempotently(): void
    {
        $connection = new InMemoryConnection();
        $installer = new EntitySchemaInstaller($connection);

        self::assertSame('phrame_entities', $installer->entitiesTable());
        self::assertSame('phrame_entity_revisions', $installer->revisionsTable());
        self::assertFalse($installer->isInstalled());

        $installer->install();
        self::assertTrue($installer->isInstalled());

        $schema = $connection->schema();
        self::assertTrue($schema->hasTable('phrame_entities'));
        self::assertTrue($schema->hasTable('phrame_entity_revisions'));

        foreach (['id', 'entity_type', 'bundle', 'revision_id', 'state', 'fields', 'created_at', 'updated_at', 'created_by', 'updated_by'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entities', $col), sprintf('Missing column %s on phrame_entities', $col));
        }

        foreach (['seq', 'revision_id', 'entity_id', 'entity_type', 'bundle', 'state', 'fields', 'log_message', 'actor_id', 'actor_type', 'created_at'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entity_revisions', $col), sprintf('Missing column %s on phrame_entity_revisions', $col));
        }

        // Idempotent second call succeeds without error and ensureSchema caches ensured state
        $installer->install();
        $installer->ensureSchema();
        self::assertTrue($installer->isInstalled());

        // Partial installation reports false for isInstalled()
        $partialConnection = new InMemoryConnection();
        $partialConnection->schema()->createTable('phrame_entities', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });
        $partialInstaller = new EntitySchemaInstaller($partialConnection);
        self::assertFalse($partialInstaller->isInstalled());
        $partialInstaller->install();
        self::assertTrue($partialInstaller->isInstalled());

        // Custom SchemaBuilderInterface spy verifies ensureSchema() runs install() only once
        $spyConnection = new InMemoryConnection();
        $innerSchema = $spyConnection->schema();
        $spySchema = new class ($innerSchema) implements SchemaBuilderInterface {
            public int $hasTableCalls = 0;

            public function __construct(private readonly SchemaBuilderInterface $inner) {}

            public function createTable(string $name, callable $callback): void
            {
                $this->inner->createTable($name, $callback);
            }

            public function alterTable(string $name, callable $callback): void
            {
                $this->inner->alterTable($name, $callback);
            }

            public function dropTableIfExists(string $name): void
            {
                $this->inner->dropTableIfExists($name);
            }

            public function hasTable(string $name): bool
            {
                $this->hasTableCalls++;

                return $this->inner->hasTable($name);
            }

            public function hasColumn(string $table, string $column): bool
            {
                return $this->inner->hasColumn($table, $column);
            }
        };

        $cachedInstaller = new EntitySchemaInstaller($spyConnection, $spySchema);
        $cachedInstaller->ensureSchema();
        $callsAfterFirst = $spySchema->hasTableCalls;
        $cachedInstaller->ensureSchema();
        self::assertSame(2, $callsAfterFirst);
        self::assertSame($callsAfterFirst, $spySchema->hasTableCalls);
    }

    public function testSupportsCustomTableNamesAndRejectsInvalidOrDuplicateNames(): void
    {
        $connection = new InMemoryConnection();
        $installer = new EntitySchemaInstaller($connection, null, 'custom_entities', 'custom_revisions');
        $installer->install();

        self::assertTrue($connection->schema()->hasTable('custom_entities'));
        self::assertTrue($connection->schema()->hasTable('custom_revisions'));

        try {
            new EntitySchemaInstaller($connection, null, 'same_table', 'same_table');
            self::fail('Expected EntityException for identical table names.');
        } catch (EntityException $e) {
            self::assertStringContainsString('distinct names', $e->getMessage());
        }

        $this->expectException(EntityException::class);
        new EntitySchemaInstaller($connection, null, 'invalid-table', 'valid_revisions');
    }
}
