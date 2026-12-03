<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Storage;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\IdentifierValidator;
use PhrameCms\Database\Schema\TableBlueprint;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;

final class EntitySchemaInstaller implements SchemaInstallerInterface
{
    public const string ENTITIES_TABLE = 'phrame_entities';

    public const string REVISIONS_TABLE = 'phrame_entity_revisions';

    public const string REFERENCES_TABLE = 'phrame_entity_references';

    public const string FIELD_INDEX_TABLE = 'phrame_entity_field_index';

    public const string UNIQUE_VALUES_TABLE = 'phrame_entity_unique_values';

    private readonly SchemaBuilderInterface $schema;

    private bool $schemaEnsured = false;

    /**
     * @throws EntityException
     */
    public function __construct(
        ConnectionInterface $connection,
        ?SchemaBuilderInterface $schema = null,
        private readonly string $entitiesTable = self::ENTITIES_TABLE,
        private readonly string $revisionsTable = self::REVISIONS_TABLE,
        private readonly string $referencesTable = self::REFERENCES_TABLE,
        private readonly string $fieldIndexTable = self::FIELD_INDEX_TABLE,
        private readonly string $uniqueValuesTable = self::UNIQUE_VALUES_TABLE,
    ) {
        try {
            IdentifierValidator::assertValid($this->entitiesTable, 'table');
            IdentifierValidator::assertValid($this->revisionsTable, 'table');
            IdentifierValidator::assertValid($this->referencesTable, 'table');
            IdentifierValidator::assertValid($this->fieldIndexTable, 'table');
            IdentifierValidator::assertValid($this->uniqueValuesTable, 'table');
        } catch (SchemaException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $tableNames = [
            $this->entitiesTable,
            $this->revisionsTable,
            $this->referencesTable,
            $this->fieldIndexTable,
            $this->uniqueValuesTable,
        ];

        if (count(array_unique($tableNames)) !== count($tableNames)) {
            throw new EntityException(sprintf(
                'Entities, revisions, references, field index, and unique values tables must have distinct names, got "%s", "%s", "%s", "%s", "%s".',
                $this->entitiesTable,
                $this->revisionsTable,
                $this->referencesTable,
                $this->fieldIndexTable,
                $this->uniqueValuesTable,
            ));
        }

        $this->schema = $schema ?? $connection->schema();
    }

    public function name(): string
    {
        return EntityModule::NAME;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return [
            $this->entitiesTable,
            $this->revisionsTable,
            $this->referencesTable,
            $this->fieldIndexTable,
            $this->uniqueValuesTable,
        ];
    }

    public function entitiesTable(): string
    {
        return $this->entitiesTable;
    }

    public function revisionsTable(): string
    {
        return $this->revisionsTable;
    }

    public function referencesTable(): string
    {
        return $this->referencesTable;
    }

    public function fieldIndexTable(): string
    {
        return $this->fieldIndexTable;
    }

    public function uniqueValuesTable(): string
    {
        return $this->uniqueValuesTable;
    }

    /**
     * @throws EntityException
     */
    public function isInstalled(): bool
    {
        try {
            return $this->schema->hasTable($this->entitiesTable)
                && $this->schema->hasTable($this->revisionsTable)
                && $this->schema->hasTable($this->referencesTable)
                && $this->schema->hasTable($this->fieldIndexTable)
                && $this->schema->hasTable($this->uniqueValuesTable);
        } catch (SchemaException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * Idempotently creates the entity, revision, reference index, field index, and unique values tables via SchemaBuilderInterface.
     *
     * @throws EntityException
     */
    public function install(): void
    {
        try {
            if (!$this->schema->hasTable($this->entitiesTable)) {
                $this->schema->createTable($this->entitiesTable, static function (TableBlueprint $table): void {
                    $table->column('id', ColumnType::String, length: 64);
                    $table->column('entity_type', ColumnType::String, length: 128);
                    $table->column('bundle', ColumnType::String, length: 128);
                    $table->column('revision_id', ColumnType::String, length: 64);
                    $table->column('state', ColumnType::String, length: 32);
                    $table->column('fields', ColumnType::Text);
                    $table->column('created_at', ColumnType::String, length: 64);
                    $table->column('updated_at', ColumnType::String, length: 64);
                    $table->column('created_by', ColumnType::String, length: 255);
                    $table->column('updated_by', ColumnType::String, length: 255);
                    $table->primaryKey('id');
                    $table->index(['entity_type', 'bundle']);
                    $table->index(['entity_type', 'bundle', 'state']);
                    $table->uniqueIndex(['revision_id']);
                });
            }

            if (!$this->schema->hasTable($this->revisionsTable)) {
                $entitiesTable = $this->entitiesTable;
                $this->schema->createTable($this->revisionsTable, static function (TableBlueprint $table) use ($entitiesTable): void {
                    $table->column('seq', ColumnType::Integer, autoIncrement: true);
                    $table->column('revision_id', ColumnType::String, length: 64);
                    $table->column('entity_id', ColumnType::String, length: 64);
                    $table->column('entity_type', ColumnType::String, length: 128);
                    $table->column('bundle', ColumnType::String, length: 128);
                    $table->column('state', ColumnType::String, length: 32);
                    $table->column('fields', ColumnType::Text);
                    $table->column('log_message', ColumnType::Text);
                    $table->column('actor_id', ColumnType::String, length: 255);
                    $table->column('actor_type', ColumnType::String, length: 32);
                    $table->column('created_at', ColumnType::String, length: 64);
                    $table->primaryKey('seq');
                    $table->uniqueIndex(['revision_id']);
                    $table->index(['entity_id', 'seq']);
                    $table->foreignKey(['entity_id'], $entitiesTable, ['id'], onDelete: 'CASCADE', onUpdate: 'CASCADE');
                });
            }

            if (!$this->schema->hasTable($this->referencesTable)) {
                $entitiesTable = $this->entitiesTable;
                $this->schema->createTable($this->referencesTable, static function (TableBlueprint $table) use ($entitiesTable): void {
                    $table->column('source_id', ColumnType::String, length: 64);
                    $table->column('source_entity_type', ColumnType::String, length: 128);
                    $table->column('source_bundle', ColumnType::String, length: 128);
                    $table->column('field_name', ColumnType::String, length: 128);
                    $table->column('delta', ColumnType::Integer, unsigned: true);
                    $table->column('target_id', ColumnType::String, length: 64);
                    $table->primaryKey('source_id', 'field_name', 'delta');
                    $table->index(['target_id']);
                    $table->index(['source_id']);
                    $table->foreignKey(['source_id'], $entitiesTable, ['id'], onDelete: 'CASCADE', onUpdate: 'CASCADE');
                });
            }

            if (!$this->schema->hasTable($this->fieldIndexTable)) {
                $entitiesTable = $this->entitiesTable;
                $this->schema->createTable($this->fieldIndexTable, static function (TableBlueprint $table) use ($entitiesTable): void {
                    $table->column('entity_id', ColumnType::String, length: 64);
                    $table->column('entity_type', ColumnType::String, length: 128);
                    $table->column('bundle', ColumnType::String, length: 128);
                    $table->column('field_name', ColumnType::String, length: 128);
                    $table->column('delta', ColumnType::Integer, unsigned: true);
                    $table->column('value_string', ColumnType::String, nullable: true, length: 255);
                    $table->column('value_int', ColumnType::BigInt, nullable: true);
                    $table->column('value_float', ColumnType::Float, nullable: true);
                    $table->column('value_bool', ColumnType::Boolean, nullable: true);
                    $table->primaryKey('entity_id', 'field_name', 'delta');
                    $table->index(['entity_type', 'bundle', 'field_name', 'value_string']);
                    $table->index(['entity_type', 'bundle', 'field_name', 'value_int']);
                    $table->index(['entity_type', 'bundle', 'field_name', 'value_float']);
                    $table->index(['entity_type', 'bundle', 'field_name', 'value_bool']);
                    $table->index(['entity_id']);
                    $table->foreignKey(['entity_id'], $entitiesTable, ['id'], onDelete: 'CASCADE', onUpdate: 'CASCADE');
                });
            }

            if (!$this->schema->hasTable($this->uniqueValuesTable)) {
                $entitiesTable = $this->entitiesTable;
                $this->schema->createTable($this->uniqueValuesTable, static function (TableBlueprint $table) use ($entitiesTable): void {
                    $table->column('entity_type', ColumnType::String, length: 128);
                    $table->column('bundle', ColumnType::String, length: 128);
                    $table->column('field_name', ColumnType::String, length: 128);
                    $table->column('value_hash', ColumnType::String, length: 64);
                    $table->column('entity_id', ColumnType::String, length: 64);
                    $table->uniqueIndex(['entity_type', 'bundle', 'field_name', 'value_hash']);
                    $table->index(['entity_id']);
                    $table->foreignKey(['entity_id'], $entitiesTable, ['id'], onDelete: 'CASCADE', onUpdate: 'CASCADE');
                });
            }

            $this->schemaEnsured = true;
        } catch (SchemaException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @throws EntityException
     */
    public function ensureSchema(): void
    {
        if ($this->schemaEnsured) {
            return;
        }

        $this->install();
    }
}
