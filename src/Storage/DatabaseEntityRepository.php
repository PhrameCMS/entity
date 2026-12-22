<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Storage;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntityFieldIndexInterface;
use PhrameCms\Entity\Contract\EntityReferenceIndexInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Event\EntityPostDeleteEvent;
use PhrameCms\Entity\Event\EntityPostSaveEvent;
use PhrameCms\Entity\Event\EntityPreDeleteEvent;
use PhrameCms\Entity\Event\EntityPreSaveEvent;
use PhrameCms\Entity\Event\EntityTransitionedEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Internal\DateTimeCanonicalizer;
use PhrameCms\Entity\Internal\EntityFieldCodec;
use PhrameCms\Entity\Internal\EntityFieldValidator;
use PhrameCms\Entity\Internal\EntityFilterNormalizer;
use PhrameCms\Entity\Internal\UniqueValueHasher;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Model\EntityReferenceUsage;
use PhrameCms\Entity\Model\EntityRevision;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\EntityLabelResolver;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final class DatabaseEntityRepository implements EntityRepositoryInterface, EntityReferenceIndexInterface
{
    public const string LOG_CHANNEL = 'entity';

    private const string UTC_FORMAT = DateTimeCanonicalizer::FIXED_UTC_FORMAT;

    private const int REFERENCE_SOURCE_ID_CHUNK_SIZE = 500;

    private readonly ClockInterface $clock;

    private readonly EntitySchemaInstaller $schemaInstaller;

    private readonly EntityFieldValidator $fieldValidator;

    private readonly EntityFieldCodec $fieldCodec;

    private readonly string $entitiesTable;

    private readonly string $revisionsTable;

    private readonly string $referencesTable;

    private readonly string $fieldIndexTable;

    private readonly string $uniqueValuesTable;

    private readonly DatabaseEntityFieldIndex $fieldIndex;

    /**
     * @throws EntityException
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly EntitySchemaRegistryInterface $schemaRegistry,
        FieldTypeRegistryInterface $fieldTypeRegistry,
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
        ?EntityFieldValidator $fieldValidator = null,
        ?EntityFieldCodec $fieldCodec = null,
        string $uniqueValuesTable = EntitySchemaInstaller::UNIQUE_VALUES_TABLE,
        private readonly ?LoggerChannelFactoryInterface $loggerFactory = null,
    ) {
        $this->clock = $clock ?? new SystemClock(new DateTimeZone('UTC'));
        $resolvedSchemaCompiler = $schemaCompiler ?? new BundleSchemaCompiler($schemaRegistry, $fieldTypeRegistry);
        $resolvedSchemaValidator = $schemaValidator ?? new JsonSchemaValidator();
        $this->schemaInstaller = $schemaInstaller ?? new EntitySchemaInstaller(
            $connection,
            null,
            $entitiesTable,
            $revisionsTable,
            $referencesTable,
            $fieldIndexTable,
            $uniqueValuesTable,
        );
        $this->fieldValidator = $fieldValidator ?? new EntityFieldValidator(
            $schemaRegistry,
            $fieldTypeRegistry,
            $resolvedSchemaCompiler,
            $resolvedSchemaValidator,
        );
        $this->fieldCodec = $fieldCodec ?? new EntityFieldCodec(
            $schemaRegistry,
            $fieldTypeRegistry,
        );
        $this->entitiesTable = $this->schemaInstaller->entitiesTable();
        $this->revisionsTable = $this->schemaInstaller->revisionsTable();
        $this->referencesTable = $this->schemaInstaller->referencesTable();
        $this->fieldIndexTable = $this->schemaInstaller->fieldIndexTable();
        $this->uniqueValuesTable = $this->schemaInstaller->uniqueValuesTable();
        $this->fieldIndex = $fieldIndex ?? new DatabaseEntityFieldIndex(
            connection: $connection,
            schemaRegistry: $schemaRegistry,
            fieldTypeRegistry: $fieldTypeRegistry,
            schemaInstaller: $this->schemaInstaller,
            fieldCodec: $this->fieldCodec,
        );
    }

    /**
     * Ensures entity storage tables exist before entering an external transaction.
     *
     * @throws EntityException
     */
    public function ensureSchema(): void
    {
        $this->schemaInstaller->ensureSchema();
    }

    public function fieldIndex(): EntityFieldIndexInterface
    {
        return $this->fieldIndex;
    }

    /**
     * Looks up the entity ID currently owning a unique field value within a bundle, or null if unused.
     *
     * @throws EntityException
     */
    public function findEntityIdByUniqueValue(
        string $entityType,
        string $bundle,
        string $fieldName,
        mixed $normalizedValue,
    ): ?string {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');

        if ($normalizedValue === null) {
            return null;
        }

        $this->schemaInstaller->ensureSchema();

        return $this->findUniqueOwnerEntityId(
            $entityType,
            $bundle,
            $fieldName,
            UniqueValueHasher::hash($normalizedValue),
        );
    }

    /**
     * Validates all per-bundle unique field constraints for normalized fields without mutating storage.
     *
     * @param array<string, mixed> $normalizedFields
     *
     * @throws EntityException|ValidationException
     */
    public function assertUniqueConstraints(
        string $entityType,
        string $bundle,
        array $normalizedFields,
        ?string $excludeEntityId = null,
    ): void {
        $entries = $this->extractUniqueValues($entityType, $bundle, $normalizedFields);
        if ($entries === []) {
            return;
        }

        $this->schemaInstaller->ensureSchema();

        /** @var list<ValidationError> $errors */
        $errors = [];
        foreach ($entries as $entry) {
            $ownerEntityId = $this->findUniqueOwnerEntityId(
                $entityType,
                $bundle,
                $entry['field_name'],
                $entry['value_hash'],
            );

            if ($ownerEntityId !== null && $ownerEntityId !== $excludeEntityId) {
                $errors[] = self::uniqueValidationError($entry['field_name'], $entityType, $bundle);
            }
        }

        if ($errors !== []) {
            throw ValidationException::fromResult(ValidationResult::invalid($errors));
        }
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
        $normalizedFilters = EntityFilterNormalizer::normalizeAll($query->filters);
        $normalizedAnyOf = array_map(
            static fn(array $branch): array => EntityFilterNormalizer::normalizeAll($branch),
            $query->anyOf,
        );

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
            $this->logPersistenceError('list', $e, entityType: $query->entityType, bundle: $query->bundle);

            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $labelTemplate = $rows !== []
            ? $this->resolveLabelTemplate($query->entityType, $query->bundle)
            : null;
        $datetimeFields = $rows !== []
            ? $this->resolveDatetimeFieldNames($query->entityType, $query->bundle)
            : [];

        $matched = [];
        foreach ($rows as $row) {
            $record = $this->hydrateEntityRow($row, $labelTemplate);
            if (
                $this->matchesFilters($record, $normalizedFilters, $datetimeFields)
                && $this->matchesAnyOf($record, $normalizedAnyOf, $datetimeFields)
            ) {
                $matched[] = $record;
            }
        }

        $sortClauses = $query->sort;
        usort($matched, static function (EntityRecord $left, EntityRecord $right) use ($sortClauses, $datetimeFields): int {
            foreach ($sortClauses as $clause) {
                $field = $clause['field'];
                $leftValue = self::resolveQueryFieldValue($left, $field);
                $rightValue = self::resolveQueryFieldValue($right, $field);
                if (isset($datetimeFields[$field])) {
                    $leftValue = self::canonicalizeDatetimeComparisonValue($leftValue);
                    $rightValue = self::canonicalizeDatetimeComparisonValue($rightValue);
                }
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

        $existing = $this->findById($entityId);
        if ($existing === null) {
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
            $this->logPersistenceError(
                'revisions',
                $e,
                entityType: $existing->entityType,
                bundle: $existing->bundle,
                entityId: $entityId,
            );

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
        $resolvedFields = $this->fieldValidator->applyDefaultValues($entityType, $bundle, $fields);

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

        $normalizedFields = $this->fieldValidator->validateAndNormalize(
            $entityType,
            $bundle,
            $resolvedFields,
            $this->findById(...),
        );
        $this->assertUniqueConstraints($entityType, $bundle, $normalizedFields);

        $revisionId = 'rev_' . bin2hex(random_bytes(12));
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $nowFormatted = $now->format(self::UTC_FORMAT);
        $fieldsJson = $this->fieldCodec->encode($normalizedFields);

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
            $this->insertUniqueValues($entityId, $entityType, $bundle, $normalizedFields);
        }, 'create', $entityType, $bundle, $entityId);

        $persistedNow = new DateTimeImmutable($nowFormatted);
        $denormalizedFields = $this->fieldCodec->decodeAndDenormalize($entityType, $fieldsJson);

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

        $mergedFields = $this->fieldValidator->mergeUpdateFields(
            $existing->entityType,
            $existing->bundle,
            $existing->fields,
            $fields,
        );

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

        $normalizedFields = $this->fieldValidator->validateAndNormalize(
            $existing->entityType,
            $existing->bundle,
            $mergedFields,
            $this->findById(...),
        );
        $this->assertUniqueConstraints($existing->entityType, $existing->bundle, $normalizedFields, $entityId);
        $revisionId = 'rev_' . bin2hex(random_bytes(12));
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $nowFormatted = $now->format(self::UTC_FORMAT);
        $fieldsJson = $this->fieldCodec->encode($normalizedFields);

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
            $this->syncUniqueValues($entityId, $existing->entityType, $existing->bundle, $normalizedFields);
        }, 'update', $existing->entityType, $existing->bundle, $entityId);

        $denormalizedFields = $this->fieldCodec->decodeAndDenormalize($existing->entityType, $fieldsJson);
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
        }, 'transition', $existing->entityType, $existing->bundle, $entityId);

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
            $this->deleteUniqueValues($entityId);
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
        }, 'delete', $existing->entityType, $existing->bundle, $entityId);

        $this->dispatchAfterCommit(new EntityPostDeleteEvent($existing));
    }

    public function findReferencing(string $targetId, int $limit = 50, int $offset = 0): array
    {
        if ($limit < 1) {
            throw new EntityException('Reference lookup limit must be at least 1.');
        }

        if ($offset < 0) {
            throw new EntityException('Reference lookup offset must be at least 0.');
        }

        if (trim($targetId) === '') {
            return [];
        }

        $this->schemaInstaller->ensureSchema();

        try {
            $referenceQuery = $this->connection->query()
                ->table($this->referencesTable)
                ->select('source_id', 'field_name')
                ->where('target_id', '=', $targetId)
                ->orderBy('source_id', 'ASC')
                ->orderBy('field_name', 'ASC')
                ->orderBy('delta', 'ASC')
                ->limit($limit);

            if ($offset > 0) {
                $referenceQuery->offset($offset);
            }

            $rows = $referenceQuery->get();
        } catch (DatabaseException $e) {
            $this->logPersistenceError('reference index lookup', $e, entityId: $targetId);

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

        /** @var array<string, ?string> $labelTemplates */
        $labelTemplates = [];
        /** @var array<string, array{id: string, entityType: string, bundle: string, displayLabel: string, state: WorkflowState}> $sourcesById */
        $sourcesById = [];

        foreach (array_chunk(array_values($sourceIds), self::REFERENCE_SOURCE_ID_CHUNK_SIZE) as $sourceIdChunk) {
            try {
                $entityRows = $this->connection->query()
                    ->table($this->entitiesTable)
                    ->select(
                        'id',
                        'entity_type',
                        'bundle',
                        'state',
                        'fields',
                    )
                    ->where('id', 'IN', $sourceIdChunk)
                    ->get();
            } catch (DatabaseException $e) {
                $this->logPersistenceError('reference index lookup', $e, entityId: $targetId);

                throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
            }

            foreach ($entityRows as $entityRow) {
                $sourceId = self::requireRowString($entityRow, 'id');
                $entityType = self::requireRowString($entityRow, 'entity_type');
                $bundle = self::requireRowString($entityRow, 'bundle');
                $stateRaw = self::requireRowString($entityRow, 'state');
                $fieldsRaw = self::requireRowString($entityRow, 'fields');

                $state = WorkflowState::tryFrom($stateRaw);
                if ($state === null) {
                    throw new EntityException(sprintf('Stored entity "%s" has invalid state "%s".', $sourceId, $stateRaw));
                }

                $bundleKey = $entityType . '.' . $bundle;
                if (!array_key_exists($bundleKey, $labelTemplates)) {
                    $labelTemplates[$bundleKey] = $this->resolveLabelTemplate($entityType, $bundle);
                }

                $fields = $this->fieldCodec->decodeAndDenormalize($entityType, $fieldsRaw);

                $sourcesById[$sourceId] = [
                    'id' => $sourceId,
                    'entityType' => $entityType,
                    'bundle' => $bundle,
                    'displayLabel' => EntityLabelResolver::resolve(
                        labelTemplate: $labelTemplates[$bundleKey],
                        fields: $fields,
                        id: $sourceId,
                        entityType: $entityType,
                        bundle: $bundle,
                        state: $state->value,
                    ),
                    'state' => $state,
                ];
            }
        }

        $usages = [];
        foreach ($rows as $row) {
            $sourceId = self::requireRowString($row, 'source_id');
            $fieldName = self::requireRowString($row, 'field_name');
            $source = $sourcesById[$sourceId] ?? null;

            if ($source === null) {
                continue;
            }

            $usages[] = new EntityReferenceUsage(
                sourceId: $source['id'],
                sourceEntityType: $source['entityType'],
                sourceBundle: $source['bundle'],
                sourceDisplayLabel: $source['displayLabel'],
                sourceState: $source['state'],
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
            $this->logPersistenceError('reference index count', $e, entityId: $targetId);

            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    public function rebuild(): int
    {
        $this->schemaInstaller->ensureSchema();

        $indexedCount = 0;
        /** @var ?string $currentEntityType */
        $currentEntityType = null;
        /** @var ?string $currentBundle */
        $currentBundle = null;
        /** @var ?string $currentEntityId */
        $currentEntityId = null;

        try {
            $this->executeInTransaction(function () use (
                &$indexedCount,
                &$currentEntityType,
                &$currentBundle,
                &$currentEntityId,
            ): void {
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
                    $currentEntityId = $sourceId;
                    $currentEntityType = $entityType;
                    $currentBundle = $bundle;
                    $fieldsRaw = self::requireRowString($row, 'fields');
                    $fields = $this->fieldCodec->decodeAndDenormalize($entityType, $fieldsRaw);

                    $indexedCount += $this->insertEntityReferences($sourceId, $entityType, $bundle, $fields);
                }
            });
        } catch (EntityException $e) {
            $this->logPersistenceError(
                'reference index rebuild',
                $e->getPrevious() ?? $e,
                $currentEntityType,
                $currentBundle,
                $currentEntityId,
            );

            throw $e;
        }

        return $indexedCount;
    }

    /**
     * @throws EntityException
     */
    private function tryPlanIndexedSqlQuery(EntityQuery $query): ?SqlEntityQueryPlan
    {
        /** @var array<string, FieldStorageDefinition> $attachedStorages */
        $attachedStorages = [];

        if ($query->filters !== [] || $query->anyOf !== [] || $query->sort !== []) {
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
            $this->logPersistenceError('list', $e, entityType: $query->entityType, bundle: $query->bundle);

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
     * @throws EntityException|ValidationException
     */
    private function runInTransaction(
        callable $callback,
        string $operation,
        ?string $entityType = null,
        ?string $bundle = null,
        ?string $entityId = null,
    ): void {
        try {
            $this->executeInTransaction($callback);
        } catch (ValidationException $e) {
            throw $e;
        } catch (EntityException $e) {
            $this->logPersistenceError($operation, $e->getPrevious() ?? $e, $entityType, $bundle, $entityId);

            throw $e;
        }
    }

    /**
     * @param callable(): void $callback
     *
     * @throws EntityException|ValidationException
     */
    private function executeInTransaction(callable $callback): void
    {
        try {
            if ($this->connection->inTransaction()) {
                $callback();

                return;
            }

            $this->connection->transactional($callback);
        } catch (EntityException|ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    private function logger(): ?LoggerInterface
    {
        return $this->loggerFactory?->channel(self::LOG_CHANNEL);
    }

    private function logPersistenceError(
        string $operation,
        Throwable $exception,
        ?string $entityType = null,
        ?string $bundle = null,
        ?string $entityId = null,
    ): void {
        $logger = $this->logger();
        if ($logger === null) {
            return;
        }

        /** @var array<string, mixed> $context */
        $context = [
            'exception' => $exception,
        ];

        if ($entityType !== null) {
            $context['entity_type'] = $entityType;
        }

        if ($bundle !== null) {
            $context['bundle'] = $bundle;
        }

        if ($entityId !== null) {
            $context['entity_id'] = $entityId;
        }

        $logger->error(sprintf('Entity persistence error during %s.', $operation), $context);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @throws DatabaseException|EntityException|ValidationException
     */
    private function syncUniqueValues(
        string $entityId,
        string $entityType,
        string $bundle,
        array $fields,
    ): void {
        $this->deleteUniqueValues($entityId);
        $this->insertUniqueValues($entityId, $entityType, $bundle, $fields);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @throws DatabaseException|EntityException|ValidationException
     */
    private function insertUniqueValues(
        string $entityId,
        string $entityType,
        string $bundle,
        array $fields,
    ): void {
        $entries = $this->extractUniqueValues($entityType, $bundle, $fields);

        foreach ($entries as $entry) {
            try {
                $this->connection->query()
                    ->table($this->uniqueValuesTable)
                    ->insert([
                        'entity_type' => $entityType,
                        'bundle' => $bundle,
                        'field_name' => $entry['field_name'],
                        'value_hash' => $entry['value_hash'],
                        'entity_id' => $entityId,
                    ]);
            } catch (UniqueConstraintViolationException $e) {
                throw ValidationException::fromResult(
                    ValidationResult::invalid([
                        self::uniqueValidationError($entry['field_name'], $entityType, $bundle),
                    ]),
                    previous: $e,
                );
            }
        }
    }

    /**
     * @throws DatabaseException
     */
    private function deleteUniqueValues(string $entityId): void
    {
        $this->connection->query()
            ->table($this->uniqueValuesTable)
            ->where('entity_id', '=', $entityId)
            ->delete();
    }

    /**
     * @throws EntityException
     */
    private function findUniqueOwnerEntityId(
        string $entityType,
        string $bundle,
        string $fieldName,
        string $valueHash,
    ): ?string {
        try {
            $row = $this->connection->query()
                ->table($this->uniqueValuesTable)
                ->select('entity_id')
                ->where('entity_type', '=', $entityType)
                ->andWhere('bundle', '=', $bundle)
                ->andWhere('field_name', '=', $fieldName)
                ->andWhere('value_hash', '=', $valueHash)
                ->first();
        } catch (DatabaseException $e) {
            $this->logPersistenceError('unique constraint lookup', $e, entityType: $entityType, bundle: $bundle);

            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        if ($row === null) {
            return null;
        }

        return self::requireRowString($row, 'entity_id');
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<array{field_name: string, value_hash: string}>
     *
     * @throws EntityException
     */
    private function extractUniqueValues(string $entityType, string $bundle, array $fields): array
    {
        $entries = [];

        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            if (!$instance->isUnique()) {
                continue;
            }

            $fieldName = $instance->fieldName;
            if (!array_key_exists($fieldName, $fields) || $fields[$fieldName] === null) {
                continue;
            }

            $entries[] = [
                'field_name' => $fieldName,
                'value_hash' => UniqueValueHasher::hash($fields[$fieldName]),
            ];
        }

        return $entries;
    }

    private static function uniqueValidationError(
        string $fieldName,
        string $entityType,
        string $bundle,
    ): ValidationError {
        return new ValidationError(
            path: '/' . $fieldName,
            message: sprintf(
                'Field "%s" value must be unique within "%s.%s".',
                $fieldName,
                $entityType,
                $bundle,
            ),
            keyword: 'unique',
        );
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
            $this->logPersistenceError('load', $e, entityId: $id);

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

        $fields = $this->fieldCodec->decodeAndDenormalize($entityType, $fieldsRaw);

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

        $fields = $this->fieldCodec->decodeAndDenormalize($entityType, $fieldsRaw);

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
     * @param list<array<string, list<array{0: '='|'!='|'<'|'<='|'>'|'>=', 1: mixed}|array{0: 'in', 1: array<array-key, mixed>}|array{0: 'contains', 1: string}>>> $normalizedAnyOf
     * @param array<string, true> $datetimeFields
     */
    private function matchesAnyOf(EntityRecord $record, array $normalizedAnyOf, array $datetimeFields = []): bool
    {
        if ($normalizedAnyOf === []) {
            return true;
        }

        foreach ($normalizedAnyOf as $normalizedBranch) {
            if ($this->matchesFilters($record, $normalizedBranch, $datetimeFields)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, list<array{0: '='|'!='|'<'|'<='|'>'|'>=', 1: mixed}|array{0: 'in', 1: array<array-key, mixed>}|array{0: 'contains', 1: string}>> $normalizedFilters
     * @param array<string, true> $datetimeFields
     */
    private function matchesFilters(EntityRecord $record, array $normalizedFilters, array $datetimeFields = []): bool
    {
        foreach ($normalizedFilters as $fieldName => $operations) {
            $actual = self::resolveQueryFieldValue($record, $fieldName);
            $isDatetimeField = in_array($fieldName, ['createdAt', 'created_at', 'updatedAt', 'updated_at'], true)
                || isset($datetimeFields[$fieldName]);

            if (!$this->evaluateFilterOperations($actual, $operations, $isDatetimeField)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array{0: '='|'!='|'<'|'<='|'>'|'>=', 1: mixed}|array{0: 'in', 1: array<array-key, mixed>}|array{0: 'contains', 1: string}> $operations
     */
    private function evaluateFilterOperations(
        mixed $actual,
        array $operations,
        bool $isDatetimeField = false,
    ): bool {
        $comparableActual = $isDatetimeField ? self::canonicalizeDatetimeComparisonValue($actual) : $actual;

        foreach ($operations as $operation) {
            if ($operation[0] === 'in') {
                $candidates = $isDatetimeField ? self::canonicalizeDatetimeOperands($operation[1]) : $operation[1];
                $matched = self::matchesIn($comparableActual, $candidates);
            } elseif ($operation[0] === 'contains') {
                $matched = self::matchesContains($actual, $operation[1]);
            } else {
                $operand = $operation[1];
                $matched = match ($operation[0]) {
                    '=' => self::matchesEqualityOrListMembership(
                        $comparableActual,
                        $isDatetimeField ? self::canonicalizeDatetimeComparisonValue($operand) : $operand,
                    ),
                    '!=' => !self::matchesEqualityOrListMembership(
                        $comparableActual,
                        $isDatetimeField ? self::canonicalizeDatetimeComparisonValue($operand) : $operand,
                    ),
                    '<' => self::compareFilterScalar(
                        $comparableActual,
                        $isDatetimeField ? self::canonicalizeDatetimeOperand($operand) : $operand,
                    ) === -1,
                    '<=' => in_array(
                        self::compareFilterScalar(
                            $comparableActual,
                            $isDatetimeField ? self::canonicalizeDatetimeOperand($operand) : $operand,
                        ),
                        [-1, 0],
                        true,
                    ),
                    '>' => self::compareFilterScalar(
                        $comparableActual,
                        $isDatetimeField ? self::canonicalizeDatetimeOperand($operand) : $operand,
                    ) === 1,
                    '>=' => in_array(
                        self::compareFilterScalar(
                            $comparableActual,
                            $isDatetimeField ? self::canonicalizeDatetimeOperand($operand) : $operand,
                        ),
                        [0, 1],
                        true,
                    ),
                };
            }

            if (!$matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, true>
     *
     * @throws EntityException
     */
    private function resolveDatetimeFieldNames(string $entityType, string $bundle): array
    {
        $datetimeFields = [];

        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            $storage = $this->schemaRegistry->getFieldStorage($entityType, $instance->fieldName);
            if ($storage !== null && $storage->type === 'datetime') {
                $datetimeFields[$instance->fieldName] = true;
            }
        }

        return $datetimeFields;
    }

    private static function canonicalizeDatetimeComparisonValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return DateTimeCanonicalizer::toFixedWidthUtc($value) ?? $value;
        }

        if (is_array($value) && array_is_list($value)) {
            return array_map(
                static fn(mixed $item): mixed => is_string($item)
                    ? (DateTimeCanonicalizer::toFixedWidthUtc($item) ?? $item)
                    : $item,
                $value,
            );
        }

        return $value;
    }

    private static function canonicalizeDatetimeOperand(mixed $operand): mixed
    {
        if (!is_string($operand)) {
            return $operand;
        }

        return DateTimeCanonicalizer::toFixedWidthUtc($operand) ?? $operand;
    }

    /**
     * @param array<array-key, mixed> $operands
     *
     * @return array<array-key, mixed>
     */
    private static function canonicalizeDatetimeOperands(array $operands): array
    {
        return array_map(
            static fn(mixed $item): mixed => self::canonicalizeDatetimeOperand($item),
            $operands,
        );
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

    private static function matchesContains(mixed $actual, string $needle): bool
    {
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

    private static function resolveQueryFieldValue(EntityRecord $record, string $field): mixed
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
