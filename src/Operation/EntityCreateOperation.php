<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Schema\EntityLabelResolver;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Clock\ClockInterface;

final readonly class EntityCreateOperation implements OperationInterface
{
    private const string UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private EntityRepositoryInterface $repository,
        private EntitySchemaRegistryInterface $schemaRegistry,
        private PolicyEnforcerInterface $policyEnforcer,
        private EntityFieldPreviewer $fieldPreviewer,
        private ClockInterface $clock = new SystemClock(new DateTimeZone('UTC')),
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.create',
            description: 'Create a new revisioned entity with bundle-scoped RBAC, JSON Schema validation, and dry-run support. Inspect required fields via entity.schema first.',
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
                    'fields' => [
                        'type' => 'object',
                        'description' => 'Map of attached bundle field names to values matching the compiled schema from entity.schema.',
                    ],
                    'state' => [
                        'type' => 'string',
                        'enum' => WorkflowState::values(),
                        'description' => 'Optional initial workflow state (defaults to the bundle default_state; "published" requires publish permission).',
                    ],
                    'log_message' => [
                        'type' => 'string',
                        'description' => 'Optional revision log message describing the initial creation.',
                    ],
                    'id' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 64,
                        'description' => 'Optional custom entity ID (auto-generated when omitted).',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['entity', 'diff'],
                'properties' => [
                    'entity' => EntityOperationSchemas::entityRecordSchema(),
                    'diff' => EntityOperationSchemas::diffSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: true,
            supportsDryRun: true,
            discoveryPermissionPatterns: ['entity.*.*.create'],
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

        $explicitState = null;
        if (array_key_exists('state', $input)) {
            $stateRaw = EntityOperationSchemas::requireString($input, 'state');
            $explicitState = WorkflowState::tryFrom($stateRaw);
            if ($explicitState === null) {
                throw new EntityException(sprintf('Invalid state "%s".', $stateRaw));
            }
        }

        $createPermission = sprintf('entity.%s.%s.create', $entityType, $bundle);
        $publishPermission = sprintf('entity.%s.%s.publish', $entityType, $bundle);
        $initialPermissions = $explicitState === WorkflowState::Published
            ? [$createPermission, $publishPermission]
            : [$createPermission];

        $this->policyEnforcer->assertAllowed(
            actor: $context->actor,
            operation: $this->metadata()->name,
            requiredPermissions: $initialPermissions,
            context: [
                'input' => $input,
                'dryRun' => $context->dryRun,
                'correlationId' => $context->correlationId,
                'entity_type' => $entityType,
                'bundle' => $bundle,
            ],
        );

        $bundleDefinition = $this->schemaRegistry->getBundle($entityType, $bundle);
        if ($explicitState === null && $bundleDefinition !== null && $bundleDefinition->defaultState === WorkflowState::Published) {
            $this->policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $this->metadata()->name,
                requiredPermissions: [$createPermission, $publishPermission],
                context: [
                    'input' => $input,
                    'dryRun' => $context->dryRun,
                    'correlationId' => $context->correlationId,
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                ],
            );
        }

        if ($context->dryRun) {
            $actorId = $context->actor->id();
            if (trim($actorId) === '') {
                throw new EntityException('Actor ID must be a non-empty string.');
            }

            if ($id !== null) {
                if (trim($id) === '' || strlen($id) > 64) {
                    throw new EntityException('Entity ID must be a non-empty string up to 64 characters.');
                }

                if ($this->repository->findById($id) !== null) {
                    throw new EntityException(sprintf('Entity "%s" already exists.', $id));
                }
            }

            if ($this->schemaRegistry->getEntityType($entityType) === null) {
                throw EntityNotFoundException::forId($entityType, 'entity_type');
            }

            if ($bundleDefinition === null) {
                throw EntityNotFoundException::forId($bundle, $entityType);
            }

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
            actorId: $context->actor->id(),
            actorType: $context->actor->type(),
            state: $explicitState,
            logMessage: $logMessage,
            id: $id,
        );

        $after = $record->toArray();
        $diff = EntityOperationSchemas::buildDiff(null, $after);

        return new OperationResult(
            data: [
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
}
