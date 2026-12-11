<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntityReferenceIndexInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\EntityReferencedException;
use PhrameCms\Entity\Model\EntityReferenceUsage;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;

final readonly class EntityDeleteOperation implements OperationInterface
{
    private const int SAMPLE_REFERENCE_LIMIT = 10;
    private const int REFERENCE_SCAN_BATCH_SIZE = 500;

    public function __construct(
        private EntityRepositoryInterface $repository,
        private PolicyEnforcerInterface $policyEnforcer,
        private EntityReferenceIndexInterface $referenceIndex,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.delete',
            description: 'Delete an entity and its revision history, with referential integrity checks and dry-run diff support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id'],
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
                    'force' => [
                        'type' => 'boolean',
                        'description' => 'When true, delete the entity even if other entities reference it (default: false).',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['id', 'deleted', 'forced', 'referenced_by_count', 'diff'],
                'properties' => [
                    'id' => ['type' => 'string'],
                    'deleted' => ['type' => 'boolean'],
                    'forced' => ['type' => 'boolean'],
                    'referenced_by_count' => ['type' => 'integer', 'minimum' => 0],
                    'diff' => EntityOperationSchemas::diffSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: true,
            supportsDryRun: true,
            discoveryPermissionPatterns: ['entity.*.*.delete'],
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = EntityOperationSchemas::requireString($input, 'id');
        $expectedEntityType = EntityOperationSchemas::optionalPresentString($input, 'entity_type');
        $expectedBundle = EntityOperationSchemas::optionalPresentString($input, 'bundle');
        $force = EntityOperationSchemas::optionalBool($input, 'force', false);

        if ($expectedEntityType !== null && $expectedBundle !== null) {
            $this->assertDeleteAllowed($expectedEntityType, $expectedBundle, $input, $context);
        }

        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw EntityNotFoundException::forId($id, $expectedEntityType);
        }

        EntityOperationSchemas::assertMatchesScope($existing, $expectedEntityType, $expectedBundle);

        if ($expectedEntityType === null || $expectedBundle === null) {
            $this->assertDeleteAllowed($existing->entityType, $existing->bundle, $input, $context);
        }

        $referenceCount = $this->referenceIndex->countReferencing($id);
        if ($referenceCount > 0 && !$force) {
            $visibilityFilter = new ReferenceVisibilityFilter(
                policyEnforcer: $this->policyEnforcer,
                context: $context,
                operation: $this->metadata()->name,
                input: $input,
            );
            /** @var list<EntityReferenceUsage> $sampleReferences */
            $sampleReferences = [];

            if ($this->referenceIndex instanceof DatabaseEntityRepository) {
                for (
                    $offset = 0;
                    $offset < $referenceCount && count($sampleReferences) < self::SAMPLE_REFERENCE_LIMIT;
                    $offset += self::REFERENCE_SCAN_BATCH_SIZE
                ) {
                    $batchLimit = min(self::REFERENCE_SCAN_BATCH_SIZE, $referenceCount - $offset);
                    $batch = $this->referenceIndex->findReferencing($id, $batchLimit, $offset);
                    $batchVisible = $visibilityFilter->filterBatch($batch);

                    $remaining = self::SAMPLE_REFERENCE_LIMIT - count($sampleReferences);
                    if ($batchVisible !== []) {
                        array_push($sampleReferences, ...array_slice($batchVisible, 0, $remaining));
                    }
                }
            } else {
                $allReferences = $this->referenceIndex->findReferencing($id, $referenceCount);
                $visibleReferences = $visibilityFilter->filterBatch($allReferences);
                $sampleReferences = array_slice($visibleReferences, 0, self::SAMPLE_REFERENCE_LIMIT);
            }

            throw EntityReferencedException::forTarget(
                targetId: $id,
                referenceCount: $referenceCount,
                references: $sampleReferences,
            );
        }

        $before = $existing->toArray();
        $diff = EntityOperationSchemas::buildDiff($before, null);

        if (!$context->dryRun) {
            $this->repository->delete($id);
        }

        return new OperationResult(
            data: [
                'id' => $id,
                'deleted' => !$context->dryRun,
                'forced' => $force,
                'referenced_by_count' => $referenceCount,
                'diff' => $diff,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: $id,
            beforeHash: EntityOperationSchemas::hashArray($before),
            afterHash: null,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function assertDeleteAllowed(
        string $entityType,
        string $bundle,
        array $input,
        ExecutionContext $context,
    ): void {
        $permission = sprintf('entity.%s.%s.delete', $entityType, $bundle);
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
