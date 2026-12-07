<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Storage;

use PHPUnit\Framework\TestCase;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Database\Schema\TableBlueprint;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;

final class EntitySchemaInstallerTest extends TestCase
{
    public function testInstallsEntitiesRevisionsReferencesAndFieldIndexTablesIdempotently(): void
    {
        $connection = new InMemoryConnection();
        $installer = new EntitySchemaInstaller($connection);

        self::assertInstanceOf(SchemaInstallerInterface::class, $installer);
        self::assertSame(EntityModule::NAME, $installer->name());
        self::assertSame(
            [
                'phrame_entities',
                'phrame_entity_revisions',
                'phrame_entity_references',
                'phrame_entity_field_index',
                'phrame_entity_unique_values',
            ],
            $installer->tables(),
        );
        self::assertSame('phrame_entities', $installer->entitiesTable());
        self::assertSame('phrame_entity_revisions', $installer->revisionsTable());
        self::assertSame('phrame_entity_references', $installer->referencesTable());
        self::assertSame('phrame_entity_field_index', $installer->fieldIndexTable());
        self::assertSame('phrame_entity_unique_values', $installer->uniqueValuesTable());
        self::assertFalse($installer->isInstalled());

        $installer->install();
        self::assertTrue($installer->isInstalled());

        $schema = $connection->schema();
        self::assertTrue($schema->hasTable('phrame_entities'));
        self::assertTrue($schema->hasTable('phrame_entity_revisions'));
        self::assertTrue($schema->hasTable('phrame_entity_references'));
        self::assertTrue($schema->hasTable('phrame_entity_field_index'));
        self::assertTrue($schema->hasTable('phrame_entity_unique_values'));

        foreach (['id', 'entity_type', 'bundle', 'revision_id', 'state', 'fields', 'created_at', 'updated_at', 'created_by', 'updated_by'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entities', $col), sprintf('Missing column %s on phrame_entities', $col));
        }

        foreach (['seq', 'revision_id', 'entity_id', 'entity_type', 'bundle', 'state', 'fields', 'log_message', 'actor_id', 'actor_type', 'created_at'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entity_revisions', $col), sprintf('Missing column %s on phrame_entity_revisions', $col));
        }

        foreach (['source_id', 'source_entity_type', 'source_bundle', 'field_name', 'delta', 'target_id'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entity_references', $col), sprintf('Missing column %s on phrame_entity_references', $col));
        }

        foreach (['entity_id', 'entity_type', 'bundle', 'field_name', 'delta', 'value_string', 'value_int', 'value_float', 'value_bool'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entity_field_index', $col), sprintf('Missing column %s on phrame_entity_field_index', $col));
        }

        foreach (['entity_type', 'bundle', 'field_name', 'value_hash', 'entity_id'] as $col) {
            self::assertTrue($schema->hasColumn('phrame_entity_unique_values', $col), sprintf('Missing column %s on phrame_entity_unique_values', $col));
        }

        // Idempotent second call succeeds without error and ensureSchema caches ensured state
        $installer->install();
        $installer->ensureSchema();
        self::assertTrue($installer->isInstalled());

        // Partial installation (missing revisions, references, field index) reports false for isInstalled()
        $partialConnection = new InMemoryConnection();
        $partialConnection->schema()->createTable('phrame_entities', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });
        $partialInstaller = new EntitySchemaInstaller($partialConnection);
        self::assertFalse($partialInstaller->isInstalled());
        $partialInstaller->install();
        self::assertTrue($partialInstaller->isInstalled());

        // Partial installation (missing only field index) also reports false for isInstalled()
        $missingFieldIndexConnection = new InMemoryConnection();
        $missingFieldIndexConnection->schema()->createTable('phrame_entities', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });
        $missingFieldIndexConnection->schema()->createTable('phrame_entity_revisions', static function (TableBlueprint $table): void {
            $table->column('seq', ColumnType::Integer, autoIncrement: true);
            $table->primaryKey('seq');
        });
        $missingFieldIndexConnection->schema()->createTable('phrame_entity_references', static function (TableBlueprint $table): void {
            $table->column('source_id', ColumnType::String, length: 64);
            $table->primaryKey('source_id');
        });
        $missingFieldIndexInstaller = new EntitySchemaInstaller($missingFieldIndexConnection);
        self::assertFalse($missingFieldIndexInstaller->isInstalled());
        $missingFieldIndexInstaller->install();
        self::assertTrue($missingFieldIndexInstaller->isInstalled());
        self::assertTrue($missingFieldIndexConnection->schema()->hasTable('phrame_entity_field_index'));

        // Partial installation (missing only unique values) also reports false for isInstalled()
        $missingUniqueConnection = new InMemoryConnection();
        $missingUniqueConnection->schema()->createTable('phrame_entities', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });
        $missingUniqueConnection->schema()->createTable('phrame_entity_revisions', static function (TableBlueprint $table): void {
            $table->column('seq', ColumnType::Integer, autoIncrement: true);
            $table->primaryKey('seq');
        });
        $missingUniqueConnection->schema()->createTable('phrame_entity_references', static function (TableBlueprint $table): void {
            $table->column('source_id', ColumnType::String, length: 64);
            $table->primaryKey('source_id');
        });
        $missingUniqueConnection->schema()->createTable('phrame_entity_field_index', static function (TableBlueprint $table): void {
            $table->column('entity_id', ColumnType::String, length: 64);
            $table->primaryKey('entity_id');
        });
        $missingUniqueInstaller = new EntitySchemaInstaller($missingUniqueConnection);
        self::assertFalse($missingUniqueInstaller->isInstalled());
        $missingUniqueInstaller->install();
        self::assertTrue($missingUniqueInstaller->isInstalled());
        self::assertTrue($missingUniqueConnection->schema()->hasTable('phrame_entity_unique_values'));

        // Custom SchemaBuilderInterface spy verifies ensureSchema() runs install() only once AND inspects blueprints
        $spyConnection = new InMemoryConnection();
        $innerSchema = $spyConnection->schema();
        $spySchema = new class ($innerSchema) implements SchemaBuilderInterface {
            public int $hasTableCalls = 0;

            /** @var array<string, TableBlueprint> */
            public array $blueprints = [];

            public function __construct(private readonly SchemaBuilderInterface $inner) {}

            public function createTable(string $name, callable $callback): void
            {
                $blueprint = new TableBlueprint($name);
                $callback($blueprint);
                $this->blueprints[$name] = $blueprint;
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
        self::assertSame(5, $callsAfterFirst);
        self::assertSame($callsAfterFirst, $spySchema->hasTableCalls);

        $fieldIndexBlueprint = $spySchema->blueprints['phrame_entity_field_index'] ?? null;
        self::assertNotNull($fieldIndexBlueprint);
        self::assertSame(['entity_id', 'field_name', 'delta'], $fieldIndexBlueprint->primaryKeyColumns());

        $indexColumns = array_map(
            static fn($idx): array => $idx->columns,
            $fieldIndexBlueprint->indexes(),
        );
        self::assertSame(
            [
                ['entity_type', 'bundle', 'field_name', 'value_string'],
                ['entity_type', 'bundle', 'field_name', 'value_int'],
                ['entity_type', 'bundle', 'field_name', 'value_float'],
                ['entity_type', 'bundle', 'field_name', 'value_bool'],
                ['entity_id'],
            ],
            $indexColumns,
        );

        $fks = $fieldIndexBlueprint->foreignKeys();
        self::assertCount(1, $fks);
        self::assertSame(['entity_id'], $fks[0]->columns);
        self::assertSame('phrame_entities', $fks[0]->referencedTable);
        self::assertSame(['id'], $fks[0]->referencedColumns);
        self::assertSame('CASCADE', $fks[0]->onDelete);

        $uniqueBlueprint = $spySchema->blueprints['phrame_entity_unique_values'] ?? null;
        self::assertNotNull($uniqueBlueprint);
        $uniqueColumnSpecs = [];
        foreach ($uniqueBlueprint->columns() as $column) {
            $uniqueColumnSpecs[$column->name] = [$column->type, $column->length, $column->nullable];
        }
        self::assertSame(
            [
                'entity_type' => [ColumnType::String, 128, false],
                'bundle' => [ColumnType::String, 128, false],
                'field_name' => [ColumnType::String, 128, false],
                'value_hash' => [ColumnType::String, 64, false],
                'entity_id' => [ColumnType::String, 64, false],
            ],
            $uniqueColumnSpecs,
        );

        $uniqueIndexes = $uniqueBlueprint->indexes();
        self::assertCount(2, $uniqueIndexes);
        self::assertSame(['entity_type', 'bundle', 'field_name', 'value_hash'], $uniqueIndexes[0]->columns);
        self::assertTrue($uniqueIndexes[0]->unique);
        self::assertSame(['entity_id'], $uniqueIndexes[1]->columns);
        self::assertFalse($uniqueIndexes[1]->unique);

        $uniqueFks = $uniqueBlueprint->foreignKeys();
        self::assertCount(1, $uniqueFks);
        self::assertSame(['entity_id'], $uniqueFks[0]->columns);
        self::assertSame('phrame_entities', $uniqueFks[0]->referencedTable);
        self::assertSame(['id'], $uniqueFks[0]->referencedColumns);
        self::assertSame('CASCADE', $uniqueFks[0]->onDelete);
        self::assertSame('CASCADE', $uniqueFks[0]->onUpdate);
    }

    public function testSupportsCustomTableNamesAndRejectsInvalidOrDuplicateNames(): void
    {
        $connection = new InMemoryConnection();
        $installer = new EntitySchemaInstaller(
            $connection,
            null,
            'custom_entities',
            'custom_revisions',
            'custom_references',
            'custom_field_index',
            'custom_unique_values',
        );
        $installer->install();

        self::assertTrue($connection->schema()->hasTable('custom_entities'));
        self::assertTrue($connection->schema()->hasTable('custom_revisions'));
        self::assertTrue($connection->schema()->hasTable('custom_references'));
        self::assertTrue($connection->schema()->hasTable('custom_field_index'));
        self::assertTrue($connection->schema()->hasTable('custom_unique_values'));
        self::assertSame('custom_references', $installer->referencesTable());
        self::assertSame('custom_field_index', $installer->fieldIndexTable());
        self::assertSame('custom_unique_values', $installer->uniqueValuesTable());
        self::assertSame(
            [
                'custom_entities',
                'custom_revisions',
                'custom_references',
                'custom_field_index',
                'custom_unique_values',
            ],
            $installer->tables(),
        );

        foreach ([
            ['same_table', 'same_table', 'distinct_refs', 'distinct_idx', 'distinct_uniq'],
            ['same_table', 'distinct_revs', 'same_table', 'distinct_idx', 'distinct_uniq'],
            ['distinct_ents', 'same_table', 'same_table', 'distinct_idx', 'distinct_uniq'],
            ['same_table', 'distinct_revs', 'distinct_refs', 'same_table', 'distinct_uniq'],
            ['distinct_ents', 'same_table', 'distinct_refs', 'same_table', 'distinct_uniq'],
            ['distinct_ents', 'distinct_revs', 'same_table', 'same_table', 'distinct_uniq'],
            ['same_table', 'distinct_revs', 'distinct_refs', 'distinct_idx', 'same_table'],
            ['distinct_ents', 'distinct_revs', 'distinct_refs', 'same_table', 'same_table'],
        ] as [$ents, $revs, $refs, $idx, $uniq]) {
            try {
                new EntitySchemaInstaller($connection, null, $ents, $revs, $refs, $idx, $uniq);
                self::fail(sprintf('Expected EntityException for duplicate table names (%s, %s, %s, %s, %s).', $ents, $revs, $refs, $idx, $uniq));
            } catch (EntityException $e) {
                self::assertStringContainsString('distinct names', $e->getMessage());
            }
        }

        try {
            new EntitySchemaInstaller($connection, null, 'valid_entities', 'valid_revisions', 'invalid-refs', 'valid_idx', 'valid_uniq');
            self::fail('Expected EntityException for invalid references table name.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        try {
            new EntitySchemaInstaller($connection, null, 'valid_entities', 'valid_revisions', 'valid_refs', 'invalid-idx', 'valid_uniq');
            self::fail('Expected EntityException for invalid field index table name.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        try {
            new EntitySchemaInstaller($connection, null, 'valid_entities', 'valid_revisions', 'valid_refs', 'valid_idx', 'invalid-uniq');
            self::fail('Expected EntityException for invalid unique values table name.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(EntityException::class);
        new EntitySchemaInstaller($connection, null, 'invalid-table', 'valid_revisions');
    }

    public function testSchemaInstallRunnerRunsEntitySchemaInstallerIdempotentlyAndReportsStatus(): void
    {
        $connection = new InMemoryConnection();
        $installer = new EntitySchemaInstaller($connection);
        $runner = new SchemaInstallRunner([$installer]);

        $expectedTables = [
            'phrame_entities',
            'phrame_entity_revisions',
            'phrame_entity_references',
            'phrame_entity_field_index',
            'phrame_entity_unique_values',
        ];

        self::assertSame(
            [
                'phrame.entity' => [
                    'name' => 'phrame.entity',
                    'installed' => false,
                    'tables' => $expectedTables,
                ],
            ],
            $runner->status(),
        );

        $firstReport = $runner->installAll();
        self::assertSame(['phrame.entity'], $firstReport->installers);
        self::assertSame($expectedTables, $firstReport->tables);
        self::assertSame(['phrame.entity' => $expectedTables], $firstReport->tablesByInstaller);

        self::assertSame(
            [
                'phrame.entity' => [
                    'name' => 'phrame.entity',
                    'installed' => true,
                    'tables' => $expectedTables,
                ],
            ],
            $runner->status(),
        );

        // Idempotent second run succeeds with identical report
        $secondReport = $runner->installAll();
        self::assertSame($firstReport->toArray(), $secondReport->toArray());
        self::assertSame(
            [
                'phrame.entity' => [
                    'name' => 'phrame.entity',
                    'installed' => true,
                    'tables' => $expectedTables,
                ],
            ],
            $runner->status(),
        );
    }

    public function testInstallsUniqueValuesTableOnSqliteAndEnforcesCompositeUniqueIndex(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $connection = DbalConnection::fromDsn('sqlite::memory:');
        $installer = new EntitySchemaInstaller($connection);

        self::assertFalse($installer->isInstalled());
        $installer->install();
        self::assertTrue($installer->isInstalled());
        // Idempotent second call on SQLite
        $installer->install();

        self::assertTrue($connection->schema()->hasTable(EntitySchemaInstaller::UNIQUE_VALUES_TABLE));
        foreach (['entity_type', 'bundle', 'field_name', 'value_hash', 'entity_id'] as $column) {
            self::assertTrue(
                $connection->schema()->hasColumn(EntitySchemaInstaller::UNIQUE_VALUES_TABLE, $column),
                sprintf('Missing SQLite column %s on %s', $column, EntitySchemaInstaller::UNIQUE_VALUES_TABLE),
            );
        }

        // Seed parent entity rows so foreign key constraints on phrame_entity_unique_values are satisfied.
        foreach (['ent_1' => 'article', 'ent_2' => 'page', 'ent_3' => 'article'] as $entityId => $bundle) {
            $connection->query()->table(EntitySchemaInstaller::ENTITIES_TABLE)->insert([
                'id' => $entityId,
                'entity_type' => 'content',
                'bundle' => $bundle,
                'revision_id' => 'rev_' . $entityId,
                'state' => 'draft',
                'fields' => '{}',
                'created_at' => '2026-01-01T00:00:00Z',
                'updated_at' => '2026-01-01T00:00:00Z',
                'created_by' => 'usr_1',
                'updated_by' => 'usr_1',
            ]);
        }

        $hash = hash('sha256', '"my-slug"');
        $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)->insert([
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'slug',
            'value_hash' => $hash,
            'entity_id' => 'ent_1',
        ]);

        // Different bundle with same hash succeeds
        $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)->insert([
            'entity_type' => 'content',
            'bundle' => 'page',
            'field_name' => 'slug',
            'value_hash' => $hash,
            'entity_id' => 'ent_2',
        ]);

        // Duplicate (entity_type, bundle, field_name, value_hash) hits DB unique constraint
        $this->expectException(UniqueConstraintViolationException::class);
        $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)->insert([
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'slug',
            'value_hash' => $hash,
            'entity_id' => 'ent_3',
        ]);
    }
}
