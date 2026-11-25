<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Storage;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\IdentifierValidator;
use PhrameCms\Database\Schema\TableBlueprint;
use PhrameCms\Entity\Exception\EntityException;

final class EntitySchemaInstaller
{
    public const string ENTITIES_TABLE = 'phrame_entities';

    public const string REVISIONS_TABLE = 'phrame_entity_revisions';

    public const string REFERENCES_TABLE = 'phrame_entity_references';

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
    ) {
        try {
            IdentifierValidator::assertValid($this->entitiesTable, 'table');
            IdentifierValidator::assertValid($this->revisionsTable, 'table');
            IdentifierValidator::assertValid($this->referencesTable, 'table');
        } catch (SchemaException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        if (
            $this->entitiesTable === $this->revisionsTable
            || $this->entitiesTable === $this->referencesTable
            || $this->revisionsTable === $this->referencesTable
        ) {
            throw new EntityException(sprintf(
                'Entities, revisions, and references tables must have distinct names, got "%s", "%s", "%s".',
                $this->entitiesTable,
                $this->revisionsTable,
                $this->referencesTable,
            ));
        }

        $this->schema = $schema ?? $connection->schema();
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

    /**
     * @throws EntityException
     */
    public function isInstalled(): bool
    {
        try {
            return $this->schema->hasTable($this->entitiesTable)
                && $this->schema->hasTable($this->revisionsTable)
                && $this->schema->hasTable($this->referencesTable);
        } catch (SchemaException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * Idempotently creates the entity, revision, and reference index tables via SchemaBuilderInterface.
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
