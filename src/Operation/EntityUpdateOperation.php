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
use Psr\Clock\ClockInterface;

final readonly class EntityUpdateOperation implements OperationInterface
{
    private const string UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private EntityRepositoryInterface $repository,
        private PolicyEnforcerInterface $policyEnforcer,
        private EntityFieldPreviewer $fieldPreviewer,
        private ClockInterface $clock = new SystemClock(new DateTimeZone('UTC')),
        private ?EntitySchemaRegistryInterface $schemaRegistry = null,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.update',
            description: 'Update an entity by appending an immutable revision, with dry-run diff support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id', 'fields'],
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
                    'fields' => [
                        'type' => 'object',
                        'description' => 'Map of attached bundle field names to updated values matching entity.schema (omitted fields are preserved; set optional fields to null to clear them).',
                    ],
                    'log_message' => [
                        'type' => 'string',
                        'description' => 'Optional revision log message describing the update.',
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
            discoveryPermissionPatterns: ['entity.*.*.update'],
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = EntityOperationSchemas::requireString($input, 'id');
        $expectedEntityType = EntityOperationSchemas::optionalPresentString($input, 'entity_type');
        $expectedBundle = EntityOperationSchemas::optionalPresentString($input, 'bundle');
        $fields = EntityOperationSchemas::requireObject($input, 'fields');
        $logMessage = EntityOperationSchemas::optionalString($input, 'log_message');

        if ($expectedEntityType !== null && $expectedBundle !== null) {
            $this->assertUpdateAllowed($expectedEntityType, $expectedBundle, $input, $context);
        }

        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw EntityNotFoundException::forId($id, $expectedEntityType);
        }

        EntityOperationSchemas::assertMatchesScope($existing, $expectedEntityType, $expectedBundle);

        if ($expectedEntityType === null || $expectedBundle === null) {
            $this->assertUpdateAllowed($existing->entityType, $existing->bundle, $input, $context);
        }

        $before = $existing->toArray();
        $beforeHash = EntityOperationSchemas::hashArray($before);

        if ($context->dryRun) {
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

            $nowFormatted = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
            $labelTemplate = $this->schemaRegistry?->getBundle($existing->entityType, $existing->bundle)?->labelTemplate;
            $previewRecord = new EntityRecord(
                id: $existing->id,
                entityType: $existing->entityType,
                bundle: $existing->bundle,
                revisionId: 'rev_dry_run_preview',
                state: $existing->state,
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
                    state: $existing->state->value,
                ),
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

        $updated = $this->repository->update(
            entityId: $id,
            fields: $fields,
            actorId: $context->actor->id(),
            actorType: $context->actor->type(),
            logMessage: $logMessage,
        );

        $after = $updated->toArray();
        $diff = EntityOperationSchemas::buildDiff($before, $after);

        return new OperationResult(
            data: [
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
     * @param array<string, mixed> $input
     */
    private function assertUpdateAllowed(
        string $entityType,
        string $bundle,
        array $input,
        ExecutionContext $context,
    ): void {
        $permission = sprintf('entity.%s.%s.update', $entityType, $bundle);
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
            ],
        );
    }
}
