<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Storage;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntityFieldIndexInterface;
use PhrameCms\Entity\Contract\EntityReferenceIndexInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Event\EntityPostDeleteEvent;
use PhrameCms\Entity\Event\EntityPostSaveEvent;
use PhrameCms\Entity\Event\EntityPreDeleteEvent;
use PhrameCms\Entity\Event\EntityPreSaveEvent;
use PhrameCms\Entity\Event\EntityTransitionedEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Model\EntityReferenceUsage;
use PhrameCms\Entity\Model\EntityRevision;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\EntityLabelResolver;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

final class DatabaseEntityRepository implements EntityRepositoryInterface, EntityReferenceIndexInterface
{
    private const string UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    private readonly ClockInterface $clock;

    private readonly BundleSchemaCompilerInterface $schemaCompiler;

    private readonly SchemaValidatorInterface $schemaValidator;

    private readonly EntitySchemaInstaller $schemaInstaller;

    private readonly string $entitiesTable;

    private readonly string $revisionsTable;

    private readonly string $referencesTable;

    private readonly string $fieldIndexTable;

    private readonly DatabaseEntityFieldIndex $fieldIndex;

    /**
     * @throws EntityException
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly EntitySchemaRegistryInterface $schemaRegistry,
        private readonly FieldTypeRegistryInterface $fieldTypeRegistry,
        ?ClockInterface $clock = null,
        ?BundleSchemaCompilerInterface $schemaCompiler = null,
        ?SchemaValidatorInterface $schemaValidator = null,
        ?EntitySchemaInstaller $schemaInstaller = null,
        string $entitiesTable = EntitySchemaInstaller::ENTITIES_TABLE,
        string $revisionsTable = EntitySchemaInstaller::REVISIONS_TABLE,
        string $referencesTable = EntitySchemaInstaller::REFERENCES_TABLE,
        string $fieldIndexTable = EntitySchemaInstaller::FIELD_INDEX_TABLE,
        ?DatabaseEntityFieldIndex $fieldIndex = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        $this->clock = $clock ?? new SystemClock(new DateTimeZone('UTC'));
        $this->schemaCompiler = $schemaCompiler ?? new BundleSchemaCompiler($schemaRegistry, $fieldTypeRegistry);
        $this->schemaValidator = $schemaValidator ?? new JsonSchemaValidator();
        $this->schemaInstaller = $schemaInstaller ?? new EntitySchemaInstaller(
            $connection,
            null,
            $entitiesTable,
            $revisionsTable,
            $referencesTable,
            $fieldIndexTable,
        );
        $this->entitiesTable = $this->schemaInstaller->entitiesTable();
        $this->revisionsTable = $this->schemaInstaller->revisionsTable();
        $this->referencesTable = $this->schemaInstaller->referencesTable();
        $this->fieldIndexTable = $this->schemaInstaller->fieldIndexTable();
        $this->fieldIndex = $fieldIndex ?? new DatabaseEntityFieldIndex(
            connection: $connection,
            schemaRegistry: $schemaRegistry,
            fieldTypeRegistry: $fieldTypeRegistry,
            schemaInstaller: $this->schemaInstaller,
        );
    }

    public function fieldIndex(): EntityFieldIndexInterface
    {
        return $this->fieldIndex;
    }

    /**
     * Rebuilds the materialized field index for all or selected entity types/fields.
     *
     * @throws EntityException
     */
    public function rebuildFieldIndex(?string $entityType = null, ?string $fieldName = null): int
    {
        return $this->fieldIndex->rebuild($entityType, $fieldName);
    }

    public function findById(string $id): ?EntityRecord
    {
        $row = $this->fetchEntityRow($id);

        if ($row === null) {
            return null;
        }

        $labelTemplate = $this->resolveLabelTemplate(
            self::requireRowString($row, 'entity_type'),
            self::requireRowString($row, 'bundle'),
        );

        return $this->hydrateEntityRow($row, $labelTemplate);
    }

    public function list(EntityQuery $query): EntityPage
    {
        $this->schemaInstaller->ensureSchema();

        if ($this->connection->driverName() !== 'memory') {
            $plan = $this->tryPlanIndexedSqlQuery($query);
            if ($plan !== null) {
                return $this->executeIndexedSqlQuery($query, $plan);
            }
        }

        try {
            $qb = $this->connection->query()
                ->table($this->entitiesTable)
                ->select(
                    'id',
                    'entity_type',
                    'bundle',
                    'revision_id',
                    'state',
                    'fields',
                    'created_at',
                    'updated_at',
                    'created_by',
                    'updated_by',
                )
                ->where('entity_type', '=', $query->entityType)
                ->andWhere('bundle', '=', $query->bundle);

            if ($query->state !== null) {
                $qb->andWhere('state', '=', $query->state->value);
            }

            $rows = $qb->get();
        } catch (DatabaseException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $labelTemplate = $rows !== []
            ? $this->resolveLabelTemplate($query->entityType, $query->bundle)
            : null;

        $matched = [];
        foreach ($rows as $row) {
            $record = $this->hydrateEntityRow($row, $labelTemplate);
            if ($this->matchesFilters($record, $query->filters)) {
                $matched[] = $record;
            }
        }

        $sortClauses = $query->sort;
        usort($matched, static function (EntityRecord $left, EntityRecord $right) use ($sortClauses): int {
            foreach ($sortClauses as $clause) {
                $leftValue = self::resolveSortValue($left, $clause['field']);
                $rightValue = self::resolveSortValue($right, $clause['field']);
                $cmp = self::compareSortValues($leftValue, $rightValue);

                if ($cmp !== 0) {
                    return $clause['direction'] === 'desc' ? -$cmp : $cmp;
                }
            }

            return strcmp($left->id, $right->id);
        });

        $total = count($matched);
        $items = array_slice($matched, $query->offset, $query->limit);

        return new EntityPage(
            items: $items,
            total: $total,
            limit: $query->limit,
            offset: $query->offset,
        );
    }

    /**
     * Returns immutable revisions for an entity ordered newest-first.
     *
     * @return list<EntityRevision>
     *
     * @throws EntityException|EntityNotFoundException
     */
    public function revisions(string $entityId): array
    {
        $this->schemaInstaller->ensureSchema();

        if ($this->findById($entityId) === null) {
            throw EntityNotFoundException::forId($entityId);
        }

        try {
            $rows = $this->connection->query()
                ->table($this->revisionsTable)
                ->select(
                    'revision_id',
                    'entity_id',
                    'entity_type',
                    'bundle',
                    'state',
                    'fields',
                    'log_message',
                    'actor_id',
                    'actor_type',
                    'created_at',
                )
                ->where('entity_id', '=', $entityId)
                ->orderBy('created_at', 'DESC')
                ->orderBy('seq', 'DESC')
                ->get();
        } catch (DatabaseException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $revisions = [];
        foreach ($rows as $row) {
            $revisions[] = $this->hydrateRevisionRow($row);
        }

        return $revisions;
    }

    public function create(
        string $entityType,
        string $bundle,
        array $fields,
        string $actorId,
        ActorType $actorType,
        ?WorkflowState $state = null,
        string $logMessage = '',
        ?string $id = null,
    ): EntityRecord {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        self::assertActorId($actorId);

        $this->schemaInstaller->ensureSchema();

        if ($id !== null) {
            if (trim($id) === '' || strlen($id) > 64) {
                throw new EntityException('Entity ID must be a non-empty string up to 64 characters.');
            }

            if ($this->findById($id) !== null) {
                throw new EntityException(sprintf('Entity "%s" already exists.', $id));
            }
        }

        if ($this->schemaRegistry->getEntityType($entityType) === null) {
            throw EntityNotFoundException::forId($entityType, 'entity_type');
        }

        $bundleDefinition = $this->schemaRegistry->getBundle($entityType, $bundle);
        if ($bundleDefinition === null) {
            throw EntityNotFoundException::forId($bundle, $entityType);
        }

        $entityId = $id ?? 'ent_' . bin2hex(random_bytes(12));
        $resolvedState = $state ?? $bundleDefinition->defaultState;
        $resolvedFields = $this->applyDefaultFieldValues($entityType, $bundle, $fields);

        if ($this->eventDispatcher !== null) {
            $preSaveEvent = new EntityPreSaveEvent(
                fields: $resolvedFields,
                isNew: true,
                entityId: $entityId,
                entityType: $entityType,
                bundle: $bundle,
                state: $resolvedState,
                actorId: $actorId,
                actorType: $actorType,
                previousRecord: null,
            );
            $this->eventDispatcher->dispatch($preSaveEvent);
            $resolvedFields = $preSaveEvent->fields;
        }

        $normalizedFields = $this->validateAndNormalizeFields($entityType, $bundle, $resolvedFields);

        $revisionId = 'rev_' . bin2hex(random_bytes(12));
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $nowFormatted = $now->format(self::UTC_FORMAT);
        $fieldsJson = self::encodeFields($normalizedFields);

        $this->runInTransaction(function () use (
            $entityId,
            $entityType,
            $bundle,
            $revisionId,
            $resolvedState,
            $normalizedFields,
            $fieldsJson,
            $nowFormatted,
            $actorId,
            $actorType,
            $logMessage,
        ): void {
            $this->connection->query()
                ->table($this->entitiesTable)
                ->insert([
                    'id' => $entityId,
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'revision_id' => $revisionId,
                    'state' => $resolvedState->value,
                    'fields' => $fieldsJson,
                    'created_at' => $nowFormatted,
                    'updated_at' => $nowFormatted,
                    'created_by' => $actorId,
                    'updated_by' => $actorId,
                ]);

            $this->connection->query()
                ->table($this->revisionsTable)
                ->insert([
                    'revision_id' => $revisionId,
                    'entity_id' => $entityId,
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'state' => $resolvedState->value,
                    'fields' => $fieldsJson,
                    'log_message' => $logMessage,
                    'actor_id' => $actorId,
                    'actor_type' => $actorType->value,
                    'created_at' => $nowFormatted,
                ]);

            $this->insertEntityReferences($entityId, $entityType, $bundle, $normalizedFields);
            $this->fieldIndex->indexEntity($entityId, $entityType, $bundle, $normalizedFields);
        });

        $persistedNow = new DateTimeImmutable($nowFormatted);
        $denormalizedFields = $this->decodeAndDenormalizeFields($entityType, $fieldsJson);

        $record = new EntityRecord(
            id: $entityId,
            entityType: $entityType,
            bundle: $bundle,
            revisionId: $revisionId,
            state: $resolvedState,
            fields: $denormalizedFields,
            createdAt: $persistedNow,
            updatedAt: $persistedNow,
            createdBy: $actorId,
            updatedBy: $actorId,
            displayLabel: EntityLabelResolver::resolve(
                labelTemplate: $bundleDefinition->labelTemplate,
                fields: $denormalizedFields,
                id: $entityId,
                entityType: $entityType,
                bundle: $bundle,
                state: $resolvedState->value,
            ),
        );

        $this->dispatchAfterCommit(new EntityPostSaveEvent(
            record: $record,
            isNew: true,
            previousRecord: null,
            actorId: $actorId,
            actorType: $actorType,
        ));

        return $record;
    }

    public function update(
        string $entityId,
        array $fields,
        string $actorId,
        ActorType $actorType,
        string $logMessage = '',
    ): EntityRecord {
        self::assertActorId($actorId);
        $this->schemaInstaller->ensureSchema();

        $existing = $this->findById($entityId);
        if ($existing === null) {
            throw EntityNotFoundException::forId($entityId);
        }

        $instancesByName = [];
        foreach ($this->schemaRegistry->listFieldInstances($existing->entityType, $existing->bundle) as $instance) {
            $instancesByName[$instance->fieldName] = $instance;
        }

        $mergedFields = $existing->fields;
        foreach ($fields as $fieldName => $value) {
            if ($value === null && isset($instancesByName[$fieldName]) && !$instancesByName[$fieldName]->required) {
                unset($mergedFields[$fieldName]);
                continue;
            }

            $mergedFields[$fieldName] = $value;
        }

        if ($this->eventDispatcher !== null) {
            $preSaveEvent = new EntityPreSaveEvent(
                fields: $mergedFields,
                isNew: false,
                entityId: $existing->id,
                entityType: $existing->entityType,
                bundle: $existing->bundle,
                state: $existing->state,
                actorId: $actorId,
                actorType: $actorType,
                previousRecord: $existing,
            );
            $this->eventDispatcher->dispatch($preSaveEvent);
            $mergedFields = $preSaveEvent->fields;
        }

        $normalizedFields = $this->validateAndNormalizeFields($existing->entityType, $existing->bundle, $mergedFields);
        $revisionId = 'rev_' . bin2hex(random_bytes(12));
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $nowFormatted = $now->format(self::UTC_FORMAT);
        $fieldsJson = self::encodeFields($normalizedFields);

        $this->runInTransaction(function () use (
            $entityId,
            $existing,
            $revisionId,
            $normalizedFields,
            $fieldsJson,
            $nowFormatted,
            $actorId,
            $actorType,
            $logMessage,
        ): void {
            $this->connection->query()
                ->table($this->entitiesTable)
                ->where('id', '=', $entityId)
                ->update([
                    'revision_id' => $revisionId,
                    'fields' => $fieldsJson,
                    'updated_at' => $nowFormatted,
                    'updated_by' => $actorId,
                ]);

            $this->connection->query()
                ->table($this->revisionsTable)
                ->insert([
                    'revision_id' => $revisionId,
                    'entity_id' => $entityId,
                    'entity_type' => $existing->entityType,
                    'bundle' => $existing->bundle,
                    'state' => $existing->state->value,
                    'fields' => $fieldsJson,
                    'log_message' => $logMessage,
                    'actor_id' => $actorId,
                    'actor_type' => $actorType->value,
                    'created_at' => $nowFormatted,
                ]);

            $this->syncEntityReferences($entityId, $existing->entityType, $existing->bundle, $normalizedFields);
            $this->fieldIndex->syncEntity($entityId, $existing->entityType, $existing->bundle, $normalizedFields);
        });

        $denormalizedFields = $this->decodeAndDenormalizeFields($existing->entityType, $fieldsJson);
        $labelTemplate = $this->resolveLabelTemplate($existing->entityType, $existing->bundle);

        $updated = new EntityRecord(
            id: $existing->id,
            entityType: $existing->entityType,
            bundle: $existing->bundle,
            revisionId: $revisionId,
            state: $existing->state,
            fields: $denormalizedFields,
            createdAt: $existing->createdAt,
            updatedAt: new DateTimeImmutable($nowFormatted),
            createdBy: $existing->createdBy,
            updatedBy: $actorId,
            displayLabel: EntityLabelResolver::resolve(
                labelTemplate: $labelTemplate,
                fields: $denormalizedFields,
                id: $existing->id,
                entityType: $existing->entityType,
                bundle: $existing->bundle,
                state: $existing->state->value,
            ),
        );

        $this->dispatchAfterCommit(new EntityPostSaveEvent(
            record: $updated,
            isNew: false,
            previousRecord: $existing,
            actorId: $actorId,
            actorType: $actorType,
        ));

        return $updated;
    }

    public function transition(
        string $entityId,
        WorkflowState $target,
        string $actorId,
        ActorType $actorType,
        string $logMessage = '',
    ): EntityRecord {
        self::assertActorId($actorId);
        $this->schemaInstaller->ensureSchema();

        $row = $this->fetchEntityRow($entityId);
        if ($row === null) {
            throw EntityNotFoundException::forId($entityId);
        }

        $labelTemplate = $this->resolveLabelTemplate(
            self::requireRowString($row, 'entity_type'),
            self::requireRowString($row, 'bundle'),
        );
        $existing = $this->hydrateEntityRow($row, $labelTemplate);
        if (!$existing->state->canTransitionTo($target)) {
            throw InvalidWorkflowTransitionException::between($existing->state, $target);
        }

        $revisionId = 'rev_' . bin2hex(random_bytes(12));
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $nowFormatted = $now->format(self::UTC_FORMAT);
        $fieldsJson = self::requireRowString($row, 'fields');

        $this->runInTransaction(function () use (
            $entityId,
            $existing,
            $target,
            $revisionId,
            $fieldsJson,
            $nowFormatted,
            $actorId,
            $actorType,
            $logMessage,
        ): void {
            $this->connection->query()
                ->table($this->entitiesTable)
                ->where('id', '=', $entityId)
                ->update([
                    'revision_id' => $revisionId,
                    'state' => $target->value,
                    'updated_at' => $nowFormatted,
                    'updated_by' => $actorId,
                ]);

            $this->connection->query()
                ->table($this->revisionsTable)
                ->insert([
                    'revision_id' => $revisionId,
                    'entity_id' => $entityId,
                    'entity_type' => $existing->entityType,
                    'bundle' => $existing->bundle,
                    'state' => $target->value,
                    'fields' => $fieldsJson,
                    'log_message' => $logMessage,
                    'actor_id' => $actorId,
                    'actor_type' => $actorType->value,
                    'created_at' => $nowFormatted,
                ]);
        });

        $transitioned = new EntityRecord(
            id: $existing->id,
            entityType: $existing->entityType,
            bundle: $existing->bundle,
            revisionId: $revisionId,
            state: $target,
            fields: $existing->fields,
            createdAt: $existing->createdAt,
            updatedAt: new DateTimeImmutable($nowFormatted),
            createdBy: $existing->createdBy,
            updatedBy: $actorId,
            displayLabel: EntityLabelResolver::resolve(
                labelTemplate: $labelTemplate,
                fields: $existing->fields,
                id: $existing->id,
                entityType: $existing->entityType,
                bundle: $existing->bundle,
                state: $target->value,
            ),
        );

        $this->dispatchAfterCommit(new EntityTransitionedEvent(
            record: $transitioned,
            fromState: $existing->state,
            toState: $target,
            actorId: $actorId,
            actorType: $actorType,
        ));

        return $transitioned;
    }

    public function delete(string $entityId): void
    {
        $this->schemaInstaller->ensureSchema();

        $existing = $this->findById($entityId);
        if ($existing === null) {
            throw EntityNotFoundException::forId($entityId);
        }

        $this->eventDispatcher?->dispatch(new EntityPreDeleteEvent($existing));

        $this->runInTransaction(function () use ($entityId): void {
            $this->fieldIndex->deleteEntity($entityId);

            $this->connection->query()
                ->table($this->referencesTable)
                ->where('source_id', '=', $entityId)
                ->delete();

            $this->connection->query()
                ->table($this->revisionsTable)
                ->where('entity_id', '=', $entityId)
                ->delete();

            $this->connection->query()
                ->table($this->entitiesTable)
                ->where('id', '=', $entityId)
                ->delete();
        });

        $this->dispatchAfterCommit(new EntityPostDeleteEvent($existing));
    }

    public function findReferencing(string $targetId, int $limit = 50): array
    {
        if ($limit < 1) {
            throw new EntityException('Reference lookup limit must be at least 1.');
        }

        if (trim($targetId) === '') {
            return [];
        }

        $this->schemaInstaller->ensureSchema();

        try {
            $rows = $this->connection->query()
                ->table($this->referencesTable)
                ->select('source_id', 'field_name')
                ->where('target_id', '=', $targetId)
                ->orderBy('source_id', 'ASC')
                ->orderBy('field_name', 'ASC')
                ->orderBy('delta', 'ASC')
                ->limit($limit)
                ->get();
        } catch (DatabaseException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        if ($rows === []) {
            return [];
        }

        $sourceIds = [];
        foreach ($rows as $row) {
            $sourceId = self::requireRowString($row, 'source_id');
            $sourceIds[$sourceId] = $sourceId;
        }

        try {
            $entityRows = $this->connection->query()
                ->table($this->entitiesTable)
                ->select(
                    'id',
                    'entity_type',
                    'bundle',
                    'revision_id',
                    'state',
                    'fields',
                    'created_at',
                    'updated_at',
                    'created_by',
                    'updated_by',
                )
                ->where('id', 'IN', array_values($sourceIds))
                ->get();
        } catch (DatabaseException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        /** @var array<string, ?string> $labelTemplates */
        $labelTemplates = [];
        /** @var array<string, EntityRecord> $entitiesById */
        $entitiesById = [];
        foreach ($entityRows as $entityRow) {
            $entityType = self::requireRowString($entityRow, 'entity_type');
            $bundle = self::requireRowString($entityRow, 'bundle');
            $bundleKey = $entityType . '.' . $bundle;

            if (!array_key_exists($bundleKey, $labelTemplates)) {
                $labelTemplates[$bundleKey] = $this->resolveLabelTemplate($entityType, $bundle);
            }

            $record = $this->hydrateEntityRow($entityRow, $labelTemplates[$bundleKey]);
            $entitiesById[$record->id] = $record;
        }

        $usages = [];
        foreach ($rows as $row) {
            $sourceId = self::requireRowString($row, 'source_id');
            $fieldName = self::requireRowString($row, 'field_name');
            $source = $entitiesById[$sourceId] ?? null;

            if ($source === null) {
                continue;
            }

            $usages[] = new EntityReferenceUsage(
                sourceId: $source->id,
                sourceEntityType: $source->entityType,
                sourceBundle: $source->bundle,
                sourceDisplayLabel: $source->displayLabel(),
                sourceState: $source->state,
                fieldName: $fieldName,
            );
        }

        return $usages;
    }

    public function countReferencing(string $targetId): int
    {
        if (trim($targetId) === '') {
            return 0;
        }

        $this->schemaInstaller->ensureSchema();

        try {
            return $this->connection->query()
                ->table($this->referencesTable)
                ->where('target_id', '=', $targetId)
                ->count();
        } catch (DatabaseException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    public function rebuild(): int
    {
        $this->schemaInstaller->ensureSchema();

        $indexedCount = 0;

        $this->runInTransaction(function () use (&$indexedCount): void {
            $this->connection->query()
                ->table($this->referencesTable)
                ->delete();

            $rows = $this->connection->query()
                ->table($this->entitiesTable)
                ->select('id', 'entity_type', 'bundle', 'fields')
                ->orderBy('id', 'ASC')
                ->get();

            foreach ($rows as $row) {
                $sourceId = self::requireRowString($row, 'id');
                $entityType = self::requireRowString($row, 'entity_type');
                $bundle = self::requireRowString($row, 'bundle');
                $fieldsRaw = self::requireRowString($row, 'fields');
                $fields = $this->decodeAndDenormalizeFields($entityType, $fieldsRaw);

                $indexedCount += $this->insertEntityReferences($sourceId, $entityType, $bundle, $fields);
            }
        });

        return $indexedCount;
    }

    /**
     * @throws EntityException
     */
    private function tryPlanIndexedSqlQuery(EntityQuery $query): ?SqlEntityQueryPlan
    {
        /** @var array<string, FieldStorageDefinition> $attachedStorages */
        $attachedStorages = [];

        if ($query->filters !== [] || $query->sort !== []) {
            foreach ($this->schemaRegistry->listFieldInstances($query->entityType, $query->bundle) as $instance) {
                $storage = $this->schemaRegistry->getFieldStorage($query->entityType, $instance->fieldName);
                if ($storage !== null) {
                    $attachedStorages[$instance->fieldName] = $storage;
                }
            }
        }

        return SqlEntityQueryPlanner::plan(
            query: $query,
            entitiesTable: $this->entitiesTable,
            fieldIndexTable: $this->fieldIndexTable,
            driverName: $this->connection->driverName(),
            attachedStorages: $attachedStorages,
        );
    }

    /**
     * @throws EntityException
     */
    private function executeIndexedSqlQuery(EntityQuery $query, SqlEntityQueryPlan $plan): EntityPage
    {
        try {
            $countRows = $this->connection->select($plan->countSql, $plan->countParams);
            $rawTotal = $countRows[0]['aggregate_count'] ?? 0;
            if (!is_int($rawTotal) && !is_numeric($rawTotal)) {
                throw new EntityException(sprintf(
                    'Unexpected COUNT(*) result of type "%s".',
                    get_debug_type($rawTotal),
                ));
            }

            $total = (int) $rawTotal;
            if ($total === 0 || $query->offset >= $total) {
                return new EntityPage(
                    items: [],
                    total: $total,
                    limit: $query->limit,
                    offset: $query->offset,
                );
            }

            $rows = $this->connection->select($plan->selectSql, $plan->selectParams);
        } catch (DatabaseException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $labelTemplate = $rows !== []
            ? $this->resolveLabelTemplate($query->entityType, $query->bundle)
            : null;

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->hydrateEntityRow($row, $labelTemplate);
        }

        return new EntityPage(
            items: $items,
            total: $total,
            limit: $query->limit,
            offset: $query->offset,
        );
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @throws DatabaseException|EntityException
     */
    private function syncEntityReferences(
        string $sourceId,
        string $entityType,
        string $bundle,
        array $fields,
    ): int {
        $this->connection->query()
            ->table($this->referencesTable)
            ->where('source_id', '=', $sourceId)
            ->delete();

        return $this->insertEntityReferences($sourceId, $entityType, $bundle, $fields);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @throws DatabaseException|EntityException
     */
    private function insertEntityReferences(
        string $sourceId,
        string $entityType,
        string $bundle,
        array $fields,
    ): int {
        $references = $this->extractEntityReferences($entityType, $bundle, $fields);

        foreach ($references as $reference) {
            $this->connection->query()
                ->table($this->referencesTable)
                ->insert([
                    'source_id' => $sourceId,
                    'source_entity_type' => $entityType,
                    'source_bundle' => $bundle,
                    'field_name' => $reference['field_name'],
                    'delta' => $reference['delta'],
                    'target_id' => $reference['target_id'],
                ]);
        }

        return count($references);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<array{field_name: string, delta: int, target_id: string}>
     *
     * @throws EntityException
     */
    private function extractEntityReferences(string $entityType, string $bundle, array $fields): array
    {
        $references = [];

        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            $fieldName = $instance->fieldName;
            if (!array_key_exists($fieldName, $fields)) {
                continue;
            }

            $storage = $this->schemaRegistry->getFieldStorage($entityType, $fieldName);
            if ($storage === null || $storage->type !== 'entity_reference') {
                continue;
            }

            $rawValue = $fields[$fieldName];
            if ($storage->isMultiple()) {
                if (!is_array($rawValue)) {
                    continue;
                }

                $delta = 0;
                foreach ($rawValue as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $references[] = [
                            'field_name' => $fieldName,
                            'delta' => $delta,
                            'target_id' => $item,
                        ];
                        $delta++;
                    }
                }

                continue;
            }

            if (is_string($rawValue) && trim($rawValue) !== '') {
                $references[] = [
                    'field_name' => $fieldName,
                    'delta' => 0,
                    'target_id' => $rawValue,
                ];
            }
        }

        return $references;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    private function applyDefaultFieldValues(string $entityType, string $bundle, array $fields): array
    {
        $resolved = $fields;

        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            if (!array_key_exists($instance->fieldName, $resolved) && $instance->defaultValue !== null) {
                $resolved[$instance->fieldName] = $instance->defaultValue;
            }
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    private function validateAndNormalizeFields(string $entityType, string $bundle, array $fields): array
    {
        $compiledSchema = $this->schemaCompiler->compile($entityType, $bundle);

        try {
            $schemaResult = $this->schemaValidator->validate($fields, $compiledSchema);
        } catch (EntityException $exception) {
            throw $exception;
        } catch (CoreException $exception) {
            throw new EntityException(
                sprintf('Entity fields validation failed for "%s.%s": %s', $entityType, $bundle, $exception->getMessage()),
                previous: $exception,
            );
        }

        if (!$schemaResult->isValid()) {
            $messages = [];
            foreach ($schemaResult->errors as $error) {
                $messages[] = sprintf('%s: %s', $error->path !== '' ? $error->path : '/', $error->message);
            }

            throw new EntityException(sprintf(
                'Entity fields validation failed for "%s.%s": %s',
                $entityType,
                $bundle,
                implode('; ', $messages),
            ));
        }

        $normalized = $fields;

        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            $fieldName = $instance->fieldName;
            if (!array_key_exists($fieldName, $fields)) {
                continue;
            }

            $storage = $this->schemaRegistry->getFieldStorage($entityType, $fieldName);
            if ($storage === null) {
                throw new EntityException(sprintf(
                    'Field storage "%s.%s" referenced by bundle "%s" was not found.',
                    $entityType,
                    $fieldName,
                    $bundle,
                ));
            }

            $fieldType = $this->fieldTypeRegistry->get($storage->type);
            $rawValue = $fields[$fieldName];

            if ($storage->isMultiple()) {
                if (!is_array($rawValue) || !array_is_list($rawValue)) {
                    throw new EntityException(sprintf(
                        'Multi-value field "%s" expects a list array, got %s.',
                        $fieldName,
                        get_debug_type($rawValue),
                    ));
                }

                $normalizedItems = [];
                foreach ($rawValue as $index => $item) {
                    $this->validateFieldValue($fieldType, $item, $storage, $instance, sprintf('%s[%d]', $fieldName, $index));

                    $normalizedItem = $fieldType->normalize($item, $storage);
                    if ($storage->type === 'entity_reference') {
                        $this->validateEntityReferenceTarget($normalizedItem, $storage, $instance);
                    }

                    $normalizedItems[] = $normalizedItem;
                }

                $normalized[$fieldName] = $normalizedItems;
                continue;
            }

            $this->validateFieldValue($fieldType, $rawValue, $storage, $instance, $fieldName);

            $normalizedValue = $fieldType->normalize($rawValue, $storage);
            if ($storage->type === 'entity_reference') {
                $this->validateEntityReferenceTarget($normalizedValue, $storage, $instance);
            }

            $normalized[$fieldName] = $normalizedValue;
        }

        return $normalized;
    }

    /**
     * @throws EntityException
     */
    private function validateFieldValue(
        FieldTypeInterface $fieldType,
        mixed $value,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
        string $fieldLabel,
    ): void {
        try {
            $result = $fieldType->validate($value, $storage, $instance);
        } catch (EntityException $exception) {
            throw $exception;
        } catch (CoreException $exception) {
            throw new EntityException(
                sprintf('Field "%s" validation failed: %s', $fieldLabel, $exception->getMessage()),
                previous: $exception,
            );
        }

        if (!$result->isValid()) {
            $messages = [];
            foreach ($result->errors as $error) {
                $messages[] = $error->message;
            }

            throw new EntityException(sprintf(
                'Field "%s" validation failed: %s',
                $fieldLabel,
                implode('; ', $messages),
            ));
        }
    }

    /**
     * @throws EntityException
     */
    private function validateEntityReferenceTarget(
        mixed $targetId,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): void {
        if ($targetId === null) {
            return;
        }

        if (!is_string($targetId) || trim($targetId) === '') {
            throw new EntityException(sprintf(
                'Entity reference field "%s" expects a non-empty target entity ID.',
                $instance->fieldName,
            ));
        }

        $targetEntityType = $instance->constraints['target_entity_type']
            ?? $storage->settings['target_entity_type']
            ?? null;
        $targetBundles = $instance->constraints['target_bundles']
            ?? $storage->settings['target_bundles']
            ?? null;

        $target = $this->findById($targetId);
        if ($target === null) {
            throw new EntityException(sprintf(
                'Referenced entity "%s" for field "%s" does not exist.',
                $targetId,
                $instance->fieldName,
            ));
        }

        if (is_string($targetEntityType) && $target->entityType !== $targetEntityType) {
            throw new EntityException(sprintf(
                'Referenced entity "%s" has type "%s", expected "%s" for field "%s".',
                $targetId,
                $target->entityType,
                $targetEntityType,
                $instance->fieldName,
            ));
        }

        if (is_array($targetBundles) && !in_array($target->bundle, $targetBundles, true)) {
            $allowed = [];
            foreach ($targetBundles as $bundleName) {
                if (is_string($bundleName)) {
                    $allowed[] = $bundleName;
                }
            }

            throw new EntityException(sprintf(
                'Referenced entity "%s" has bundle "%s", expected one of [%s] for field "%s".',
                $targetId,
                $target->bundle,
                implode(', ', $allowed),
                $instance->fieldName,
            ));
        }
    }

    /**
     * Dispatches a post-commit lifecycle event via ConnectionInterface::afterCommit()
     * so listeners observe committed state even inside caller-managed outer transactions.
     */
    private function dispatchAfterCommit(object $event): void
    {
        $dispatcher = $this->eventDispatcher;
        if ($dispatcher === null) {
            return;
        }

        $this->connection->afterCommit(static function () use ($dispatcher, $event): void {
            $dispatcher->dispatch($event);
        });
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
     * @return array<string, mixed>|null
     *
     * @throws EntityException
     */
    private function fetchEntityRow(string $id): ?array
    {
        if (trim($id) === '') {
            return null;
        }

        $this->schemaInstaller->ensureSchema();

        try {
            return $this->connection->query()
                ->table($this->entitiesTable)
                ->select(
                    'id',
                    'entity_type',
                    'bundle',
                    'revision_id',
                    'state',
                    'fields',
                    'created_at',
                    'updated_at',
                    'created_by',
                    'updated_by',
                )
                ->where('id', '=', $id)
                ->first();
        } catch (DatabaseException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @throws EntityException
     */
    private function resolveLabelTemplate(string $entityType, string $bundle): ?string
    {
        return $this->schemaRegistry->getBundle($entityType, $bundle)?->labelTemplate;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws EntityException
     */
    private function hydrateEntityRow(array $row, ?string $labelTemplate): EntityRecord
    {
        $id = self::requireRowString($row, 'id');
        $entityType = self::requireRowString($row, 'entity_type');
        $bundle = self::requireRowString($row, 'bundle');
        $revisionId = self::requireRowString($row, 'revision_id');
        $stateRaw = self::requireRowString($row, 'state');
        $fieldsRaw = self::requireRowString($row, 'fields');
        $createdAtRaw = self::requireRowString($row, 'created_at');
        $updatedAtRaw = self::requireRowString($row, 'updated_at');
        $createdBy = self::requireRowString($row, 'created_by');
        $updatedBy = self::requireRowString($row, 'updated_by');

        $state = WorkflowState::tryFrom($stateRaw);
        if ($state === null) {
            throw new EntityException(sprintf('Stored entity "%s" has invalid state "%s".', $id, $stateRaw));
        }

        $fields = $this->decodeAndDenormalizeFields($entityType, $fieldsRaw);

        try {
            $createdAt = new DateTimeImmutable($createdAtRaw);
            $updatedAt = new DateTimeImmutable($updatedAtRaw);
        } catch (Throwable $e) {
            throw new EntityException(
                sprintf('Stored entity "%s" has invalid timestamp: %s', $id, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        return new EntityRecord(
            id: $id,
            entityType: $entityType,
            bundle: $bundle,
            revisionId: $revisionId,
            state: $state,
            fields: $fields,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            createdBy: $createdBy,
            updatedBy: $updatedBy,
            displayLabel: EntityLabelResolver::resolve(
                labelTemplate: $labelTemplate,
                fields: $fields,
                id: $id,
                entityType: $entityType,
                bundle: $bundle,
                state: $state->value,
            ),
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws EntityException
     */
    private function hydrateRevisionRow(array $row): EntityRevision
    {
        $revisionId = self::requireRowString($row, 'revision_id');
        $entityId = self::requireRowString($row, 'entity_id');
        $entityType = self::requireRowString($row, 'entity_type');
        $bundle = self::requireRowString($row, 'bundle');
        $stateRaw = self::requireRowString($row, 'state');
        $fieldsRaw = self::requireRowString($row, 'fields');
        $logMessage = self::requireRowString($row, 'log_message');
        $actorId = self::requireRowString($row, 'actor_id');
        $actorTypeRaw = self::requireRowString($row, 'actor_type');
        $createdAtRaw = self::requireRowString($row, 'created_at');

        $state = WorkflowState::tryFrom($stateRaw);
        if ($state === null) {
            throw new EntityException(sprintf('Stored revision "%s" has invalid state "%s".', $revisionId, $stateRaw));
        }

        $actorType = ActorType::tryFrom($actorTypeRaw);
        if ($actorType === null) {
            throw new EntityException(sprintf(
                'Stored revision "%s" has invalid actorType "%s".',
                $revisionId,
                $actorTypeRaw,
            ));
        }

        $fields = $this->decodeAndDenormalizeFields($entityType, $fieldsRaw);

        try {
            $createdAt = new DateTimeImmutable($createdAtRaw);
        } catch (Throwable $e) {
            throw new EntityException(
                sprintf('Stored revision "%s" has invalid createdAt "%s".', $revisionId, $createdAtRaw),
                (int) $e->getCode(),
                $e,
            );
        }

        return new EntityRevision(
            revisionId: $revisionId,
            entityId: $entityId,
            entityType: $entityType,
            bundle: $bundle,
            state: $state,
            fields: $fields,
            logMessage: $logMessage,
            actorId: $actorId,
            actorType: $actorType,
            createdAt: $createdAt,
        );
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
     * @param array<string, mixed> $filters
     *
     * @throws EntityException
     */
    private function matchesFilters(EntityRecord $record, array $filters): bool
    {
        foreach ($filters as $field => $condition) {
            $actual = self::resolveFilterValue($record, (string) $field);

            if (!$this->evaluateFilterCondition($actual, $condition, (string) $field)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws EntityException
     */
    private function evaluateFilterCondition(mixed $actual, mixed $condition, string $field): bool
    {
        if (!is_array($condition)) {
            return self::matchesEqualityOrListMembership($actual, $condition);
        }

        if (array_is_list($condition)) {
            return self::matchesIn($actual, $condition);
        }

        foreach ($condition as $operator => $operand) {
            $op = strtolower(trim((string) $operator));
            $matched = match ($op) {
                '=', 'eq' => self::matchesEqualityOrListMembership($actual, $operand),
                '!=', 'neq' => !self::matchesEqualityOrListMembership($actual, $operand),
                '<', 'lt' => self::compareFilterScalar($actual, $operand) === -1,
                '<=', 'lte' => in_array(self::compareFilterScalar($actual, $operand), [-1, 0], true),
                '>', 'gt' => self::compareFilterScalar($actual, $operand) === 1,
                '>=', 'gte' => in_array(self::compareFilterScalar($actual, $operand), [0, 1], true),
                'in' => is_array($operand)
                    ? self::matchesIn($actual, $operand)
                    : throw new EntityException(sprintf('Filter operator "in" on field "%s" requires an array.', $field)),
                'contains' => self::matchesContains($actual, $operand, $field),
                default => throw new EntityException(sprintf(
                    'Unsupported filter operator "%s" on field "%s".',
                    (string) $operator,
                    $field,
                )),
            };

            if (!$matched) {
                return false;
            }
        }

        return true;
    }

    private static function matchesEqualityOrListMembership(mixed $actual, mixed $expected): bool
    {
        if (is_array($actual) && array_is_list($actual) && !is_array($expected)) {
            foreach ($actual as $item) {
                if (self::valuesEqual($item, $expected)) {
                    return true;
                }
            }

            return false;
        }

        return self::valuesEqual($actual, $expected);
    }

    /**
     * @param array<array-key, mixed> $candidates
     */
    private static function matchesIn(mixed $actual, array $candidates): bool
    {
        if ($candidates === []) {
            return false;
        }

        if (is_array($actual) && array_is_list($actual)) {
            foreach ($actual as $item) {
                foreach ($candidates as $candidate) {
                    if (self::valuesEqual($item, $candidate)) {
                        return true;
                    }
                }
            }

            return false;
        }

        foreach ($candidates as $candidate) {
            if (self::valuesEqual($actual, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws EntityException
     */
    private static function matchesContains(mixed $actual, mixed $needle, string $field): bool
    {
        if (!is_string($needle)) {
            throw new EntityException(sprintf(
                'Filter operator "contains" on field "%s" requires a string operand, got %s.',
                $field,
                get_debug_type($needle),
            ));
        }

        if (is_string($actual)) {
            return $needle === '' || mb_stripos($actual, $needle, 0, 'UTF-8') !== false;
        }

        if (is_array($actual) && array_is_list($actual)) {
            foreach ($actual as $item) {
                if (is_string($item) && ($needle === '' || mb_stripos($item, $needle, 0, 'UTF-8') !== false)) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    private static function valuesEqual(mixed $left, mixed $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return (float) $left === (float) $right;
        }

        return false;
    }

    /**
     * Returns -1, 0, 1 when both values are comparable non-null scalars, or null when incomparable.
     */
    private static function compareFilterScalar(mixed $actual, mixed $expected): ?int
    {
        if ($actual === null || $expected === null) {
            return null;
        }

        if ((is_int($actual) || is_float($actual)) && (is_int($expected) || is_float($expected))) {
            return $actual <=> $expected;
        }

        if (is_string($actual) && is_string($expected)) {
            return strcmp($actual, $expected) <=> 0;
        }

        return null;
    }

    private static function resolveFilterValue(EntityRecord $record, string $field): mixed
    {
        if (array_key_exists($field, $record->fields)) {
            return $record->fields[$field];
        }

        return match ($field) {
            'id' => $record->id,
            'entityType', 'entity_type' => $record->entityType,
            'bundle' => $record->bundle,
            'revisionId', 'revision_id' => $record->revisionId,
            'state' => $record->state->value,
            'createdAt', 'created_at' => $record->createdAt->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT),
            'updatedAt', 'updated_at' => $record->updatedAt->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT),
            'createdBy', 'created_by' => $record->createdBy,
            'updatedBy', 'updated_by' => $record->updatedBy,
            default => null,
        };
    }

    private static function resolveSortValue(EntityRecord $record, string $field): mixed
    {
        return match ($field) {
            'id' => $record->id,
            'entityType', 'entity_type' => $record->entityType,
            'bundle' => $record->bundle,
            'revisionId', 'revision_id' => $record->revisionId,
            'state' => $record->state->value,
            'createdAt', 'created_at' => $record->createdAt->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT),
            'updatedAt', 'updated_at' => $record->updatedAt->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT),
            'createdBy', 'created_by' => $record->createdBy,
            'updatedBy', 'updated_by' => $record->updatedBy,
            default => $record->fields[$field] ?? null,
        };
    }

    private static function compareSortValues(mixed $left, mixed $right): int
    {
        if ($left === null && $right === null) {
            return 0;
        }

        if ($left === null) {
            return -1;
        }

        if ($right === null) {
            return 1;
        }

        if (is_bool($left) && is_bool($right)) {
            return ($left ? 1 : 0) <=> ($right ? 1 : 0);
        }

        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return $left <=> $right;
        }

        if (is_scalar($left) && is_scalar($right)) {
            return strcmp((string) $left, (string) $right);
        }

        return strcmp(
            json_encode($left, JSON_THROW_ON_ERROR),
            json_encode($right, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @throws EntityException
     */
    private static function encodeFields(array $fields): string
    {
        $payload = $fields === [] ? (object) [] : $fields;

        try {
            return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            throw new EntityException(
                sprintf('Failed to encode entity fields JSON: %s', $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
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

    /**
     * @throws EntityException
     */
    private static function assertActorId(string $actorId): void
    {
        if (trim($actorId) === '') {
            throw new EntityException('Actor ID must be a non-empty string.');
        }
    }
}
