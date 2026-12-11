<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Storage;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\EntitySecondaryIndexSynchronizerInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Internal\EntityFieldCodec;
use PhrameCms\Entity\Internal\UniqueValueHasher;
use PhrameCms\Entity\Schema\MachineNameValidator;
use Throwable;

final readonly class DatabaseEntitySecondaryIndexSynchronizer implements EntitySecondaryIndexSynchronizerInterface
{
    private EntitySchemaInstaller $schemaInstaller;

    private EntityFieldCodec $fieldCodec;

    private string $entitiesTable;

    private string $referencesTable;

    private string $fieldIndexTable;

    private string $uniqueValuesTable;

    /**
     * @throws EntityException
     */
    public function __construct(
        private ConnectionInterface $connection,
        EntitySchemaRegistryInterface $schemaRegistry,
        FieldTypeRegistryInterface $fieldTypeRegistry,
        ?EntitySchemaInstaller $schemaInstaller = null,
        string $entitiesTable = EntitySchemaInstaller::ENTITIES_TABLE,
        string $revisionsTable = EntitySchemaInstaller::REVISIONS_TABLE,
        string $referencesTable = EntitySchemaInstaller::REFERENCES_TABLE,
        string $fieldIndexTable = EntitySchemaInstaller::FIELD_INDEX_TABLE,
        string $uniqueValuesTable = EntitySchemaInstaller::UNIQUE_VALUES_TABLE,
        ?EntityFieldCodec $fieldCodec = null,
    ) {
        $this->schemaInstaller = $schemaInstaller ?? new EntitySchemaInstaller(
            $connection,
            null,
            $entitiesTable,
            $revisionsTable,
            $referencesTable,
            $fieldIndexTable,
            $uniqueValuesTable,
        );
        $this->fieldCodec = $fieldCodec ?? new EntityFieldCodec($schemaRegistry, $fieldTypeRegistry);
        $this->entitiesTable = $this->schemaInstaller->entitiesTable();
        $this->referencesTable = $this->schemaInstaller->referencesTable();
        $this->fieldIndexTable = $this->schemaInstaller->fieldIndexTable();
        $this->uniqueValuesTable = $this->schemaInstaller->uniqueValuesTable();
    }

    public function purgeFieldInstance(string $entityType, string $bundle, string $fieldName): void
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');

        $this->schemaInstaller->ensureSchema();

        $this->runInTransaction(function () use ($entityType, $bundle, $fieldName): void {
            $this->connection->query()
                ->table($this->referencesTable)
                ->where('source_entity_type', '=', $entityType)
                ->andWhere('source_bundle', '=', $bundle)
                ->andWhere('field_name', '=', $fieldName)
                ->delete();

            $this->connection->query()
                ->table($this->uniqueValuesTable)
                ->where('entity_type', '=', $entityType)
                ->andWhere('bundle', '=', $bundle)
                ->andWhere('field_name', '=', $fieldName)
                ->delete();

            $this->connection->query()
                ->table($this->fieldIndexTable)
                ->where('entity_type', '=', $entityType)
                ->andWhere('bundle', '=', $bundle)
                ->andWhere('field_name', '=', $fieldName)
                ->delete();
        });
    }

    public function assertNoUniqueDuplicates(string $entityType, string $bundle, string $fieldName): void
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');

        $this->schemaInstaller->ensureSchema();
        $this->scanUniqueEntries($entityType, $bundle, $fieldName);
    }

    public function backfillUniqueFieldInstance(string $entityType, string $bundle, string $fieldName): int
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');

        $this->schemaInstaller->ensureSchema();

        $indexedCount = 0;

        $this->runInTransaction(function () use ($entityType, $bundle, $fieldName, &$indexedCount): void {
            $entries = $this->scanUniqueEntries($entityType, $bundle, $fieldName);

            $this->connection->query()
                ->table($this->uniqueValuesTable)
                ->where('entity_type', '=', $entityType)
                ->andWhere('bundle', '=', $bundle)
                ->andWhere('field_name', '=', $fieldName)
                ->delete();

            foreach ($entries as $entry) {
                try {
                    $this->connection->query()
                        ->table($this->uniqueValuesTable)
                        ->insert([
                            'entity_type' => $entityType,
                            'bundle' => $bundle,
                            'field_name' => $fieldName,
                            'value_hash' => $entry['value_hash'],
                            'entity_id' => $entry['entity_id'],
                        ]);
                } catch (UniqueConstraintViolationException $e) {
                    throw new SchemaConflictException(
                        sprintf(
                            'Cannot enable unique constraint on "%s.%s.%s": duplicate value detected while indexing entity "%s".',
                            $entityType,
                            $bundle,
                            $fieldName,
                            $entry['entity_id'],
                        ),
                        (int) $e->getCode(),
                        $e,
                    );
                }

                $indexedCount++;
            }
        });

        return $indexedCount;
    }

    public function purgeUniqueFieldInstance(string $entityType, string $bundle, string $fieldName): void
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');

        $this->schemaInstaller->ensureSchema();

        $this->runInTransaction(function () use ($entityType, $bundle, $fieldName): void {
            $this->connection->query()
                ->table($this->uniqueValuesTable)
                ->where('entity_type', '=', $entityType)
                ->andWhere('bundle', '=', $bundle)
                ->andWhere('field_name', '=', $fieldName)
                ->delete();
        });
    }

    /**
     * @return list<array{entity_id: string, value_hash: string}>
     *
     * @throws EntityException|SchemaConflictException
     */
    private function scanUniqueEntries(string $entityType, string $bundle, string $fieldName): array
    {
        try {
            $rows = $this->connection->query()
                ->table($this->entitiesTable)
                ->select('id', 'fields')
                ->where('entity_type', '=', $entityType)
                ->andWhere('bundle', '=', $bundle)
                ->orderBy('id', 'ASC')
                ->get();
        } catch (DatabaseException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        /** @var array<string, string> $seenHashes */
        $seenHashes = [];
        $entries = [];

        foreach ($rows as $row) {
            $entityId = self::requireRowString($row, 'id');
            $fieldsRaw = self::requireRowString($row, 'fields');
            $fields = $this->fieldCodec->decodeAndDenormalize($entityType, $fieldsRaw);

            if (!array_key_exists($fieldName, $fields) || $fields[$fieldName] === null) {
                continue;
            }

            $valueHash = UniqueValueHasher::hash($fields[$fieldName]);

            if (isset($seenHashes[$valueHash])) {
                throw new SchemaConflictException(sprintf(
                    'Cannot enable unique constraint on "%s.%s.%s": duplicate value exists across entities "%s" and "%s".',
                    $entityType,
                    $bundle,
                    $fieldName,
                    $seenHashes[$valueHash],
                    $entityId,
                ));
            }

            $seenHashes[$valueHash] = $entityId;
            $entries[] = [
                'entity_id' => $entityId,
                'value_hash' => $valueHash,
            ];
        }

        return $entries;
    }

    /**
     * @param callable(): void $callback
     *
     * @throws EntityException|SchemaConflictException
     */
    private function runInTransaction(callable $callback): void
    {
        try {
            if ($this->connection->inTransaction()) {
                $callback();

                return;
            }

            $this->connection->transactional($callback);
        } catch (EntityException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws EntityException
     */
    private static function requireRowString(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!is_string($value)) {
            throw new EntityException(sprintf(
                'Database row column "%s" must be a string, got %s.',
                $column,
                get_debug_type($value),
            ));
        }

        return $value;
    }
}
