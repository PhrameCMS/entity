<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityLabelResolver;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Clock\ClockInterface;

final readonly class EntityUpsertOperation implements OperationInterface
{
    private const string UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private EntityRepositoryInterface $repository,
        private EntitySchemaRegistryInterface $schemaRegistry,
        private FieldTypeRegistryInterface $fieldTypeRegistry,
        private PolicyEnforcerInterface $policyEnforcer,
        private EntityFieldPreviewer $fieldPreviewer,
        private ConnectionInterface $connection,
        private ClockInterface $clock = new SystemClock(new DateTimeZone('UTC')),
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.upsert',
            description: 'Create or idempotently update an entity matched by explicit id or a unique bundle field (match_by), with bundle-scoped RBAC, transactional state transition, and dry-run support. Inspect required and unique fields via entity.schema first.',
            inputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'bundle', 'fields'],
                'properties' => [
                    'entity_type' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Entity type machine name.',
                    ],
                    'bundle' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Bundle machine name.',
                    ],
                    'id' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 64,
                        'description' => 'Optional explicit entity ID to match (mutually exclusive with match_by).',
                    ],
                    'match_by' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Optional machine name of a unique field (constraints.unique=true) on the bundle used to match an existing entity (mutually exclusive with id).',
                    ],
                    'fields' => [
                        'type' => 'object',
                        'description' => 'Map of attached bundle field names to values matching the compiled schema from entity.schema.',
                    ],
                    'state' => [
                        'type' => 'string',
                        'enum' => WorkflowState::values(),
                        'description' => 'Optional workflow state. Defaults to bundle default_state on create; preserves current state on update unless explicitly provided and different (transitioning to "published" requires publish permission; other transitions require update permission).',
                    ],
                    'log_message' => [
                        'type' => 'string',
                        'description' => 'Optional revision log message describing the create or update.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['action', 'created', 'entity', 'diff'],
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'enum' => ['create', 'update', 'noop'],
                    ],
                    'created' => [
                        'type' => 'boolean',
                    ],
                    'entity' => EntityOperationSchemas::entityRecordSchema(),
                    'diff' => EntityOperationSchemas::diffSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: true,
            supportsDryRun: true,
            discoveryPermissionPatterns: ['entity.*.*.create', 'entity.*.*.update'],
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $entityType = EntityOperationSchemas::requireString($input, 'entity_type');
        $bundle = EntityOperationSchemas::requireString($input, 'bundle');
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');

        $fields = EntityOperationSchemas::requireObject($input, 'fields');
        $logMessage = EntityOperationSchemas::optionalString($input, 'log_message');
        $id = array_key_exists('id', $input) ? EntityOperationSchemas::requireString($input, 'id') : null;
        $matchBy = array_key_exists('match_by', $input) ? EntityOperationSchemas::requireString($input, 'match_by') : null;

        $explicitState = null;
        if (array_key_exists('state', $input)) {
            $stateRaw = EntityOperationSchemas::requireString($input, 'state');
            $explicitState = WorkflowState::tryFrom($stateRaw);
            if ($explicitState === null) {
                throw new EntityException(sprintf('Invalid state "%s".', $stateRaw));
            }
        }

        $this->assertMatchKeyShape($id, $matchBy);

        $policyContext = [
            'input' => $input,
            'dryRun' => $context->dryRun,
            'correlationId' => $context->correlationId,
            'entity_type' => $entityType,
            'bundle' => $bundle,
        ];

        $this->assertCanAccessBundle($entityType, $bundle, $context, $policyContext);

        $existing = $this->resolveExistingEntity($entityType, $bundle, $id, $matchBy, $fields);

        if ($existing === null) {
            return $this->executeCreate(
                entityType: $entityType,
                bundle: $bundle,
                id: $id,
                fields: $fields,
                explicitState: $explicitState,
                logMessage: $logMessage,
                context: $context,
                policyContext: $policyContext,
            );
        }

        return $this->executeUpdate(
            existing: $existing,
            fields: $fields,
            explicitState: $explicitState,
            logMessage: $logMessage,
            context: $context,
            policyContext: $policyContext,
        );
    }

    /**
     * @throws ValidationException
     */
    private function assertMatchKeyShape(?string $id, ?string $matchBy): void
    {
        if ($id === null && $matchBy === null) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '',
                    message: 'Either "id" or "match_by" must be provided.',
                    keyword: 'required',
                ),
            ]));
        }

        if ($id !== null && $matchBy !== null) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '/match_by',
                    message: 'Specify either "id" or "match_by", not both.',
                    keyword: 'oneOf',
                ),
            ]));
        }

        if ($id !== null && (trim($id) === '' || strlen($id) > 64)) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '/id',
                    message: 'Entity ID must be a non-empty string up to 64 characters.',
                    keyword: 'minLength',
                ),
            ]));
        }

        if ($matchBy !== null && !MachineNameValidator::isValid($matchBy)) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '/match_by',
                    message: sprintf('Invalid match_by field machine name "%s".', $matchBy),
                    keyword: 'pattern',
                ),
            ]));
        }
    }

    /**
     * Ensures the actor has at least create or update permission on the target bundle before any schema or DB lookup.
     *
     * @param array<string, mixed> $policyContext
     *
     * @throws AuthorizationException
     */
    private function assertCanAccessBundle(
        string $entityType,
        string $bundle,
        ExecutionContext $context,
        array $policyContext,
    ): void {
        $createPermission = sprintf('entity.%s.%s.create', $entityType, $bundle);
        $updatePermission = sprintf('entity.%s.%s.update', $entityType, $bundle);

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $this->metadata()->name,
                requiredPermissions: [$createPermission],
                context: $policyContext,
            );
        } catch (AuthorizationException $createDenied) {
            try {
                $this->policyEnforcer->assertAllowed(
                    actor: $context->actor,
                    operation: $this->metadata()->name,
                    requiredPermissions: [$updatePermission],
                    context: $policyContext,
                );
            } catch (AuthorizationException) {
                throw $createDenied;
            }
        }
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @throws EntityException|EntityNotFoundException|SchemaConflictException|ValidationException
     */
    private function resolveExistingEntity(
        string $entityType,
        string $bundle,
        ?string $id,
        ?string $matchBy,
        array $fields,
    ): ?EntityRecord {
        if ($id !== null) {
            $existing = $this->repository->findById($id);
            if ($existing !== null && ($existing->entityType !== $entityType || $existing->bundle !== $bundle)) {
                throw new SchemaConflictException(sprintf(
                    'Entity "%s" cannot be upserted as "%s.%s" because it belongs to a different entity type or bundle.',
                    $id,
                    $entityType,
                    $bundle,
                ));
            }

            return $existing;
        }

        assert($matchBy !== null);

        $this->requireBundleDefinition($entityType, $bundle);

        $instance = $this->schemaRegistry->getFieldInstance($entityType, $bundle, $matchBy);
        if ($instance === null || !$instance->isUnique()) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '/match_by',
                    message: sprintf('Field "%s" is not a unique field on "%s.%s".', $matchBy, $entityType, $bundle),
                    keyword: 'unique',
                ),
            ]));
        }

        if (!array_key_exists($matchBy, $fields) || $fields[$matchBy] === null) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '/' . $matchBy,
                    message: sprintf('Match field "%s" must be provided and non-null.', $matchBy),
                    keyword: 'required',
                ),
            ]));
        }

        $storage = $this->schemaRegistry->getFieldStorage($entityType, $matchBy);
        if ($storage === null) {
            throw new EntityException(sprintf(
                'Field storage "%s.%s" referenced by bundle "%s" was not found.',
                $entityType,
                $matchBy,
                $bundle,
            ));
        }

        $fieldType = $this->fieldTypeRegistry->get($storage->type);
        $fieldValidation = $fieldType->validate($fields[$matchBy], $storage, $instance);
        if (!$fieldValidation->isValid()) {
            throw ValidationException::fromResult($fieldValidation);
        }

        $normalizedValue = $fieldType->normalize($fields[$matchBy], $storage);
        if ($normalizedValue === null) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '/' . $matchBy,
                    message: sprintf('Match field "%s" must be provided and non-null.', $matchBy),
                    keyword: 'required',
                ),
            ]));
        }

        $matchedId = $this->repository->findEntityIdByUniqueValue($entityType, $bundle, $matchBy, $normalizedValue);
        if ($matchedId === null) {
            return null;
        }

        $existing = $this->repository->findById($matchedId);
        if ($existing !== null && ($existing->entityType !== $entityType || $existing->bundle !== $bundle)) {
            throw new SchemaConflictException(sprintf(
                'Entity "%s" cannot be upserted as "%s.%s" because it belongs to a different entity type or bundle.',
                $matchedId,
                $entityType,
                $bundle,
            ));
        }

        return $existing;
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $policyContext
     *
     * @throws AuthorizationException|EntityException|EntityNotFoundException|ValidationException
     */
    private function executeCreate(
        string $entityType,
        string $bundle,
        ?string $id,
        array $fields,
        ?WorkflowState $explicitState,
        string $logMessage,
        ExecutionContext $context,
        array $policyContext,
    ): OperationResult {
        $createPermission = sprintf('entity.%s.%s.create', $entityType, $bundle);
        $publishPermission = sprintf('entity.%s.%s.publish', $entityType, $bundle);

        $initialPermissions = $explicitState === WorkflowState::Published
            ? [$createPermission, $publishPermission]
            : [$createPermission];

        $this->policyEnforcer->assertAllowed(
            actor: $context->actor,
            operation: $this->metadata()->name,
            requiredPermissions: $initialPermissions,
            context: $policyContext,
        );

        $bundleDefinition = $this->requireBundleDefinition($entityType, $bundle);

        if ($explicitState === null && $bundleDefinition->defaultState === WorkflowState::Published) {
            $this->policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $this->metadata()->name,
                requiredPermissions: [$createPermission, $publishPermission],
                context: $policyContext,
            );
        }

        $actorId = $context->actor->id();
        if (trim($actorId) === '') {
            throw new EntityException('Actor ID must be a non-empty string.');
        }

        if ($context->dryRun) {
            $resolvedState = $explicitState ?? $bundleDefinition->defaultState;
            $previewFields = $this->fieldPreviewer->previewCreateFields($entityType, $bundle, $fields);
            $nowFormatted = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
            $persistedNow = new DateTimeImmutable($nowFormatted);

            $previewId = $id ?? 'ent_dry_run_preview';
            $previewRecord = new EntityRecord(
                id: $previewId,
                entityType: $entityType,
                bundle: $bundle,
                revisionId: 'rev_dry_run_preview',
                state: $resolvedState,
                fields: $previewFields,
                createdAt: $persistedNow,
                updatedAt: $persistedNow,
                createdBy: $actorId,
                updatedBy: $actorId,
                displayLabel: EntityLabelResolver::resolve(
                    labelTemplate: $bundleDefinition->labelTemplate,
                    fields: $previewFields,
                    id: $previewId,
                    entityType: $entityType,
                    bundle: $bundle,
                    state: $resolvedState->value,
                ),
            );

            $after = $previewRecord->toArray();
            $diff = EntityOperationSchemas::buildDiff(null, $after);

            return new OperationResult(
                data: [
                    'action' => 'create',
                    'created' => true,
                    'entity' => $after,
                    'diff' => $diff,
                ],
                dryRun: true,
                diff: $diff,
                target: $id,
                beforeHash: null,
                afterHash: EntityOperationSchemas::hashArray($after),
            );
        }

        $record = $this->repository->create(
            entityType: $entityType,
            bundle: $bundle,
            fields: $fields,
            actorId: $actorId,
            actorType: $context->actor->type(),
            state: $explicitState,
            logMessage: $logMessage,
            id: $id,
        );

        $after = $record->toArray();
        $diff = EntityOperationSchemas::buildDiff(null, $after);

        return new OperationResult(
            data: [
                'action' => 'create',
                'created' => true,
                'entity' => $after,
                'diff' => $diff,
            ],
            dryRun: false,
            diff: $diff,
            target: $record->id,
            beforeHash: null,
            afterHash: EntityOperationSchemas::hashArray($after),
        );
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $policyContext
     *
     * @throws AuthorizationException|EntityException|InvalidWorkflowTransitionException|ValidationException
     */
    private function executeUpdate(
        EntityRecord $existing,
        array $fields,
        ?WorkflowState $explicitState,
        string $logMessage,
        ExecutionContext $context,
        array $policyContext,
    ): OperationResult {
        $updatePermission = sprintf('entity.%s.%s.update', $existing->entityType, $existing->bundle);
        $this->policyEnforcer->assertAllowed(
            actor: $context->actor,
            operation: $this->metadata()->name,
            requiredPermissions: [$updatePermission],
            context: $policyContext,
        );

        $stateChanged = $explicitState !== null && $explicitState !== $existing->state;
        if ($stateChanged) {
            if ($explicitState === WorkflowState::Published) {
                $publishPermission = sprintf('entity.%s.%s.publish', $existing->entityType, $existing->bundle);
                $this->policyEnforcer->assertAllowed(
                    actor: $context->actor,
                    operation: $this->metadata()->name,
                    requiredPermissions: [$publishPermission],
                    context: [
                        ...$policyContext,
                        'target_state' => $explicitState->value,
                    ],
                );
            }

            if (!$existing->state->canTransitionTo($explicitState)) {
                throw InvalidWorkflowTransitionException::between($existing->state, $explicitState);
            }
        }

        $actorId = $context->actor->id();
        if (trim($actorId) === '') {
            throw new EntityException('Actor ID must be a non-empty string.');
        }

        $previewFields = $this->fieldPreviewer->previewUpdateFields(
            $existing->entityType,
            $existing->bundle,
            $existing->fields,
            $fields,
            $existing->id,
        );

        $before = $existing->toArray();
        $beforeHash = EntityOperationSchemas::hashArray($before);
        $fieldsChanged = EntityOperationSchemas::hashArray($previewFields) !== EntityOperationSchemas::hashArray($existing->fields);

        if (!$fieldsChanged && !$stateChanged) {
            $diff = EntityOperationSchemas::buildDiff($before, $before);

            return new OperationResult(
                data: [
                    'action' => 'noop',
                    'created' => false,
                    'entity' => $before,
                    'diff' => $diff,
                ],
                dryRun: $context->dryRun,
                diff: $diff,
                target: $existing->id,
                beforeHash: $beforeHash,
                afterHash: $beforeHash,
            );
        }

        $targetState = $stateChanged ? $explicitState : $existing->state;

        if ($context->dryRun) {
            $nowFormatted = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
            $labelTemplate = $this->schemaRegistry->getBundle($existing->entityType, $existing->bundle)?->labelTemplate;
            $previewRecord = new EntityRecord(
                id: $existing->id,
                entityType: $existing->entityType,
                bundle: $existing->bundle,
                revisionId: 'rev_dry_run_preview',
                state: $targetState,
                fields: $previewFields,
                createdAt: $existing->createdAt,
                updatedAt: new DateTimeImmutable($nowFormatted),
                createdBy: $existing->createdBy,
                updatedBy: $actorId,
                displayLabel: EntityLabelResolver::resolve(
                    labelTemplate: $labelTemplate,
                    fields: $previewFields,
                    id: $existing->id,
                    entityType: $existing->entityType,
                    bundle: $existing->bundle,
                    state: $targetState->value,
                ),
            );

            $after = $previewRecord->toArray();
            $diff = EntityOperationSchemas::buildDiff($before, $after);

            return new OperationResult(
                data: [
                    'action' => 'update',
                    'created' => false,
                    'entity' => $after,
                    'diff' => $diff,
                ],
                dryRun: true,
                diff: $diff,
                target: $existing->id,
                beforeHash: $beforeHash,
                afterHash: EntityOperationSchemas::hashArray($after),
            );
        }

        $updated = $this->connection->transactional(function () use (
            $existing,
            $fields,
            $fieldsChanged,
            $stateChanged,
            $targetState,
            $actorId,
            $context,
            $logMessage,
        ): EntityRecord {
            $current = $existing;

            if ($fieldsChanged) {
                $current = $this->repository->update(
                    entityId: $existing->id,
                    fields: $fields,
                    actorId: $actorId,
                    actorType: $context->actor->type(),
                    logMessage: $logMessage,
                );
            }

            if ($stateChanged) {
                $current = $this->repository->transition(
                    entityId: $existing->id,
                    target: $targetState,
                    actorId: $actorId,
                    actorType: $context->actor->type(),
                    logMessage: $logMessage,
                );
            }

            return $current;
        });

        $after = $updated->toArray();
        $diff = EntityOperationSchemas::buildDiff($before, $after);

        return new OperationResult(
            data: [
                'action' => 'update',
                'created' => false,
                'entity' => $after,
                'diff' => $diff,
            ],
            dryRun: false,
            diff: $diff,
            target: $updated->id,
            beforeHash: $beforeHash,
            afterHash: EntityOperationSchemas::hashArray($after),
        );
    }

    /**
     * @throws EntityException|EntityNotFoundException
     */
    private function requireBundleDefinition(string $entityType, string $bundle): BundleDefinition
    {
        if ($this->schemaRegistry->getEntityType($entityType) === null) {
            throw EntityNotFoundException::forId($entityType, 'entity_type');
        }

        $bundleDefinition = $this->schemaRegistry->getBundle($entityType, $bundle);
        if ($bundleDefinition === null) {
            throw EntityNotFoundException::forId($bundle, $entityType);
        }

        return $bundleDefinition;
    }
}
