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
        self::assertSame('phrame_entity_references', $installer->referencesTable());
        self::assertFalse($installer->isInstalled());

        $installer->install();
        self::assertTrue($installer->isInstalled());

        $schema = $connection->schema();
        self::assertTrue($schema->hasTable('phrame_entities'));
        self::assertTrue($schema->hasTable('phrame_entity_revisions'));
        self::assertTrue($schema->hasTable('phrame_entity_references'));

        foreach (['id', 'entity_type', 'bundle', 'revision_id', 'state', 'fields', 'created_at', 'updated_at', 'created_by', 'updated_by'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entities', $col), sprintf('Missing column %s on phrame_entities', $col));
        }

        foreach (['seq', 'revision_id', 'entity_id', 'entity_type', 'bundle', 'state', 'fields', 'log_message', 'actor_id', 'actor_type', 'created_at'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entity_revisions', $col), sprintf('Missing column %s on phrame_entity_revisions', $col));
        }

        foreach (['source_id', 'source_entity_type', 'source_bundle', 'field_name', 'delta', 'target_id'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entity_references', $col), sprintf('Missing column %s on phrame_entity_references', $col));
        }

        // Idempotent second call succeeds without error and ensureSchema caches ensured state
        $installer->install();
        $installer->ensureSchema();
        self::assertTrue($installer->isInstalled());

        // Partial installation (missing revisions and references) reports false for isInstalled()
        $partialConnection = new InMemoryConnection();
        $partialConnection->schema()->createTable('phrame_entities', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });
        $partialInstaller = new EntitySchemaInstaller($partialConnection);
        self::assertFalse($partialInstaller->isInstalled());
        $partialInstaller->install();
        self::assertTrue($partialInstaller->isInstalled());

        // Partial installation (missing only references) also reports false for isInstalled()
        $missingRefsConnection = new InMemoryConnection();
        $missingRefsConnection->schema()->createTable('phrame_entities', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });
        $missingRefsConnection->schema()->createTable('phrame_entity_revisions', static function (TableBlueprint $table): void {
            $table->column('seq', ColumnType::Integer, autoIncrement: true);
            $table->primaryKey('seq');
        });
        $missingRefsInstaller = new EntitySchemaInstaller($missingRefsConnection);
        self::assertFalse($missingRefsInstaller->isInstalled());
        $missingRefsInstaller->install();
        self::assertTrue($missingRefsInstaller->isInstalled());
        self::assertTrue($missingRefsConnection->schema()->hasTable('phrame_entity_references'));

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
        self::assertSame(3, $callsAfterFirst);
        self::assertSame($callsAfterFirst, $spySchema->hasTableCalls);
    }

    public function testSupportsCustomTableNamesAndRejectsInvalidOrDuplicateNames(): void
    {
        $connection = new InMemoryConnection();
        $installer = new EntitySchemaInstaller($connection, null, 'custom_entities', 'custom_revisions', 'custom_references');
        $installer->install();

        self::assertTrue($connection->schema()->hasTable('custom_entities'));
        self::assertTrue($connection->schema()->hasTable('custom_revisions'));
        self::assertTrue($connection->schema()->hasTable('custom_references'));
        self::assertSame('custom_references', $installer->referencesTable());

        foreach ([
            ['same_table', 'same_table', 'distinct_refs'],
            ['same_table', 'distinct_revs', 'same_table'],
            ['distinct_ents', 'same_table', 'same_table'],
        ] as [$ents, $revs, $refs]) {
            try {
                new EntitySchemaInstaller($connection, null, $ents, $revs, $refs);
                self::fail(sprintf('Expected EntityException for duplicate table names (%s, %s, %s).', $ents, $revs, $refs));
            } catch (EntityException $e) {
                self::assertStringContainsString('distinct names', $e->getMessage());
            }
        }

        try {
            new EntitySchemaInstaller($connection, null, 'valid_entities', 'valid_revisions', 'invalid-refs');
            self::fail('Expected EntityException for invalid references table name.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(EntityException::class);
        new EntitySchemaInstaller($connection, null, 'invalid-table', 'valid_revisions');
    }
}
