<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Storage;

use JsonException;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Entity\Contract\EntityFieldIndexInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\MachineNameValidator;
use Throwable;

final class DatabaseEntityFieldIndex implements EntityFieldIndexInterface
{
    /** @var array<string, 'value_string'|'value_int'|'value_float'|'value_bool'> */
    private const array INDEXABLE_TYPE_COLUMNS = [
        'string' => 'value_string',
        'slug' => 'value_string',
        'datetime' => 'value_string',
        'entity_reference' => 'value_string',
        'integer' => 'value_int',
        'float' => 'value_float',
        'boolean' => 'value_bool',
    ];

    private readonly EntitySchemaInstaller $schemaInstaller;

    private readonly string $entitiesTable;

    private readonly string $fieldIndexTable;

    /**
     * @throws EntityException
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly EntitySchemaRegistryInterface $schemaRegistry,
        private readonly FieldTypeRegistryInterface $fieldTypeRegistry,
        ?EntitySchemaInstaller $schemaInstaller = null,
        string $entitiesTable = EntitySchemaInstaller::ENTITIES_TABLE,
        string $revisionsTable = EntitySchemaInstaller::REVISIONS_TABLE,
        string $referencesTable = EntitySchemaInstaller::REFERENCES_TABLE,
        string $fieldIndexTable = EntitySchemaInstaller::FIELD_INDEX_TABLE,
    ) {
        $this->schemaInstaller = $schemaInstaller ?? new EntitySchemaInstaller(
            $connection,
            null,
            $entitiesTable,
            $revisionsTable,
            $referencesTable,
            $fieldIndexTable,
        );
        $this->entitiesTable = $this->schemaInstaller->entitiesTable();
        $this->fieldIndexTable = $this->schemaInstaller->fieldIndexTable();
    }

    /**
     * Returns the typed index column name for a supported field type, or null if not indexable.
     *
     * @return 'value_string'|'value_int'|'value_float'|'value_bool'|null
     */
    public static function valueColumnForType(string $fieldType): ?string
    {
        return self::INDEXABLE_TYPE_COLUMNS[$fieldType] ?? null;
    }

    public function rebuild(?string $entityType = null, ?string $fieldName = null): int
    {
        if ($entityType !== null) {
            MachineNameValidator::assertValid($entityType, 'entity type');
        }

        if ($fieldName !== null) {
            MachineNameValidator::assertValid($fieldName, 'field name');
        }

        $this->schemaInstaller->ensureSchema();

        $indexedCount = 0;

        $this->runInTransaction(function () use ($entityType, $fieldName, &$indexedCount): void {
            $deleteQuery = $this->connection->query()->table($this->fieldIndexTable);

            if ($entityType !== null) {
                $deleteQuery->where('entity_type', '=', $entityType);
            }

            if ($fieldName !== null) {
                $deleteQuery->andWhere('field_name', '=', $fieldName);
            }

            $deleteQuery->delete();

            $selectQuery = $this->connection->query()
                ->table($this->entitiesTable)
                ->select('id', 'entity_type', 'bundle', 'fields')
                ->orderBy('id', 'ASC');

            if ($entityType !== null) {
                $selectQuery->where('entity_type', '=', $entityType);
            }

            $rows = $selectQuery->get();

            foreach ($rows as $row) {
                $entityId = self::requireRowString($row, 'id');
                $rowEntityType = self::requireRowString($row, 'entity_type');
                $bundle = self::requireRowString($row, 'bundle');
                $fieldsRaw = self::requireRowString($row, 'fields');
                $fields = $this->decodeAndDenormalizeFields($rowEntityType, $fieldsRaw);

                $indexedCount += $this->indexEntity($entityId, $rowEntityType, $bundle, $fields, $fieldName);
            }
        });

        return $indexedCount;
    }

    /**
     * Replaces all field index rows for a single entity.
     *
     * @param array<string, mixed> $fields
     *
     * @throws DatabaseException|EntityException
     */
    public function syncEntity(
        string $entityId,
        string $entityType,
        string $bundle,
        array $fields,
    ): int {
        $this->deleteEntity($entityId);

        return $this->indexEntity($entityId, $entityType, $bundle, $fields);
    }

    /**
     * Inserts field index rows for all (or a single) indexed fields of an entity.
     *
     * @param array<string, mixed> $fields
     *
     * @throws DatabaseException|EntityException
     */
    public function indexEntity(
        string $entityId,
        string $entityType,
        string $bundle,
        array $fields,
        ?string $onlyFieldName = null,
    ): int {
        $entries = $this->extractIndexEntries($entityType, $bundle, $fields, $onlyFieldName);

        foreach ($entries as $entry) {
            $this->connection->query()
                ->table($this->fieldIndexTable)
                ->insert([
                    'entity_id' => $entityId,
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'field_name' => $entry['field_name'],
                    'delta' => $entry['delta'],
                    'value_string' => $entry['value_string'],
                    'value_int' => $entry['value_int'],
                    'value_float' => $entry['value_float'],
                    'value_bool' => $entry['value_bool'],
                ]);
        }

        return count($entries);
    }

    /**
     * Removes all field index rows belonging to an entity.
     *
     * @throws DatabaseException
     */
    public function deleteEntity(string $entityId): void
    {
        $this->connection->query()
            ->table($this->fieldIndexTable)
            ->where('entity_id', '=', $entityId)
            ->delete();
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<array{
     *     field_name: string,
     *     delta: int,
     *     value_string: ?string,
     *     value_int: ?int,
     *     value_float: ?float,
     *     value_bool: ?bool,
     * }>
     *
     * @throws EntityException
     */
    private function extractIndexEntries(
        string $entityType,
        string $bundle,
        array $fields,
        ?string $onlyFieldName = null,
    ): array {
        $entries = [];

        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            $fieldName = $instance->fieldName;

            if ($onlyFieldName !== null && $fieldName !== $onlyFieldName) {
                continue;
            }

            if (!array_key_exists($fieldName, $fields)) {
                continue;
            }

            $storage = $this->schemaRegistry->getFieldStorage($entityType, $fieldName);
            if ($storage === null || !$storage->isIndexed()) {
                continue;
            }

            $valueColumn = self::valueColumnForType($storage->type);
            if ($valueColumn === null) {
                continue;
            }

            $rawValue = $fields[$fieldName];
            if ($storage->isMultiple()) {
                if (!is_array($rawValue)) {
                    continue;
                }

                $delta = 0;
                foreach ($rawValue as $item) {
                    $entry = self::buildEntry($fieldName, $delta, $valueColumn, $item);
                    if ($entry !== null) {
                        $entries[] = $entry;
                        $delta++;
                    }
                }

                continue;
            }

            $entry = self::buildEntry($fieldName, 0, $valueColumn, $rawValue);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param 'value_string'|'value_int'|'value_float'|'value_bool' $valueColumn
     *
     * @return array{
     *     field_name: string,
     *     delta: int,
     *     value_string: ?string,
     *     value_int: ?int,
     *     value_float: ?float,
     *     value_bool: ?bool,
     * }|null
     */
    private static function buildEntry(
        string $fieldName,
        int $delta,
        string $valueColumn,
        mixed $value,
    ): ?array {
        if ($value === null) {
            return null;
        }

        $valueString = null;
        $valueInt = null;
        $valueFloat = null;
        $valueBool = null;

        switch ($valueColumn) {
            case 'value_string':
                if (!is_string($value)) {
                    return null;
                }
                $valueString = $value;
                break;

            case 'value_int':
                if (!is_int($value)) {
                    return null;
                }
                $valueInt = $value;
                break;

            case 'value_float':
                if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
                    return null;
                }
                $valueFloat = (float) $value;
                break;

            case 'value_bool':
                if (!is_bool($value)) {
                    return null;
                }
                $valueBool = $value;
                break;
        }

        return [
            'field_name' => $fieldName,
            'delta' => $delta,
            'value_string' => $valueString,
            'value_int' => $valueInt,
            'value_float' => $valueFloat,
            'value_bool' => $valueBool,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    private function decodeAndDenormalizeFields(string $entityType, string $fieldsJson): array
    {
        try {
            $decoded = json_decode($fieldsJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new EntityException(
                sprintf('Failed to decode entity fields JSON: %s', $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        if (!is_array($decoded)) {
            throw new EntityException(sprintf(
                'Decoded entity fields JSON must be an object/array, got %s.',
                get_debug_type($decoded),
            ));
        }

        $fields = [];
        foreach ($decoded as $fieldName => $rawValue) {
            $key = (string) $fieldName;
            $storage = MachineNameValidator::isValid($key)
                ? $this->schemaRegistry->getFieldStorage($entityType, $key)
                : null;

            if ($storage === null || !$this->fieldTypeRegistry->has($storage->type)) {
                $fields[$key] = $rawValue;
                continue;
            }

            $fieldType = $this->fieldTypeRegistry->get($storage->type);

            if ($storage->isMultiple() && is_array($rawValue)) {
                $items = [];
                foreach ($rawValue as $item) {
                    $items[] = $fieldType->denormalize($item, $storage);
                }
                $fields[$key] = $items;
                continue;
            }

            $fields[$key] = $fieldType->denormalize($rawValue, $storage);
        }

        return $fields;
    }

    /**
     * @param callable(): void $callback
     *
     * @throws EntityException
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
