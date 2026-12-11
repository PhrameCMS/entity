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
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Schema\EntityLabelResolver;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Clock\ClockInterface;

final readonly class EntityTransitionOperation implements OperationInterface
{
    private const string UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private EntityRepositoryInterface $repository,
        private PolicyEnforcerInterface $policyEnforcer,
        private ClockInterface $clock = new SystemClock(new DateTimeZone('UTC')),
        private ?EntitySchemaRegistryInterface $schemaRegistry = null,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.transition',
            description: 'Transition an entity workflow state by appending an immutable revision, with dry-run diff support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id', 'state'],
                'properties' => [
                    'id' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 64,
                        'description' => 'Target entity ID.',
                    ],
                    'entity_type' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Optional expected entity type machine name; throws EntityNotFoundException if the target entity belongs to a different type.',
                    ],
                    'bundle' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Optional expected bundle machine name; throws EntityNotFoundException if the target entity belongs to a different bundle.',
                    ],
                    'state' => [
                        'type' => 'string',
                        'enum' => WorkflowState::values(),
                        'description' => 'Target workflow state (e.g. "in_review", "published", "archived", "draft"; transitioning to "published" requires publish permission).',
                    ],
                    'log_message' => [
                        'type' => 'string',
                        'description' => 'Optional revision log message describing the state transition.',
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
            discoveryPermissionPatterns: ['entity.*.*.update', 'entity.*.*.publish'],
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = EntityOperationSchemas::requireString($input, 'id');
        $expectedEntityType = EntityOperationSchemas::optionalPresentString($input, 'entity_type');
        $expectedBundle = EntityOperationSchemas::optionalPresentString($input, 'bundle');
        $stateRaw = EntityOperationSchemas::requireString($input, 'state');
        $logMessage = EntityOperationSchemas::optionalString($input, 'log_message');

        $targetState = WorkflowState::tryFrom($stateRaw);
        if ($targetState === null) {
            throw new EntityException(sprintf('Invalid state "%s".', $stateRaw));
        }

        if ($expectedEntityType !== null && $expectedBundle !== null) {
            $this->assertTransitionAllowed($expectedEntityType, $expectedBundle, $targetState, $input, $context);
        }

        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw EntityNotFoundException::forId($id, $expectedEntityType);
        }

        EntityOperationSchemas::assertMatchesScope($existing, $expectedEntityType, $expectedBundle);

        if ($expectedEntityType === null || $expectedBundle === null) {
            $this->assertTransitionAllowed($existing->entityType, $existing->bundle, $targetState, $input, $context);
        }

        if (!$existing->state->canTransitionTo($targetState)) {
            throw InvalidWorkflowTransitionException::between($existing->state, $targetState);
        }

        $before = $existing->toArray();
        $beforeHash = EntityOperationSchemas::hashArray($before);

        if ($context->dryRun) {
            $actorId = $context->actor->id();
            if (trim($actorId) === '') {
                throw new EntityException('Actor ID must be a non-empty string.');
            }

            $nowFormatted = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
            $previewDisplayLabel = $this->schemaRegistry !== null
                ? EntityLabelResolver::resolve(
                    labelTemplate: $this->schemaRegistry->getBundle($existing->entityType, $existing->bundle)?->labelTemplate,
                    fields: $existing->fields,
                    id: $existing->id,
                    entityType: $existing->entityType,
                    bundle: $existing->bundle,
                    state: $targetState->value,
                )
                : $existing->displayLabel;
            $previewRecord = new EntityRecord(
                id: $existing->id,
                entityType: $existing->entityType,
                bundle: $existing->bundle,
                revisionId: 'rev_dry_run_preview',
                state: $targetState,
                fields: $existing->fields,
                createdAt: $existing->createdAt,
                updatedAt: new DateTimeImmutable($nowFormatted),
                createdBy: $existing->createdBy,
                updatedBy: $actorId,
                displayLabel: $previewDisplayLabel,
            );

            $after = $previewRecord->toArray();
            $diff = EntityOperationSchemas::buildDiff($before, $after);

            return new OperationResult(
                data: [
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

        $transitioned = $this->repository->transition(
            entityId: $id,
            target: $targetState,
            actorId: $context->actor->id(),
            actorType: $context->actor->type(),
            logMessage: $logMessage,
        );

        $after = $transitioned->toArray();
        $diff = EntityOperationSchemas::buildDiff($before, $after);

        return new OperationResult(
            data: [
                'entity' => $after,
                'diff' => $diff,
            ],
            dryRun: false,
            diff: $diff,
            target: $transitioned->id,
            beforeHash: $beforeHash,
            afterHash: EntityOperationSchemas::hashArray($after),
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function assertTransitionAllowed(
        string $entityType,
        string $bundle,
        WorkflowState $targetState,
        array $input,
        ExecutionContext $context,
    ): void {
        $action = $targetState === WorkflowState::Published ? 'publish' : 'update';
        $permission = sprintf('entity.%s.%s.%s', $entityType, $bundle, $action);

        $this->policyEnforcer->assertAllowed(
            actor: $context->actor,
            operation: $this->metadata()->name,
            requiredPermissions: [$permission],
            context: [
                'input' => $input,
                'dryRun' => $context->dryRun,
                'correlationId' => $context->correlationId,
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'target_state' => $targetState->value,
            ],
        );
    }
}
