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

final readonly class EntityDeleteOperation implements OperationInterface
{
    private const int SAMPLE_REFERENCE_LIMIT = 10;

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
                    ],
                    'force' => [
                        'type' => 'boolean',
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
        $force = EntityOperationSchemas::optionalBool($input, 'force', false);

        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw EntityNotFoundException::forId($id);
        }

        $permission = sprintf('entity.%s.%s.delete', $existing->entityType, $existing->bundle);
        $this->policyEnforcer->assertAllowed(
            actor: $context->actor,
            operation: $this->metadata()->name,
            requiredPermissions: [$permission],
            context: [
                'input' => $input,
                'dryRun' => $context->dryRun,
                'correlationId' => $context->correlationId,
                'entity_type' => $existing->entityType,
                'bundle' => $existing->bundle,
            ],
        );

        $referenceCount = $this->referenceIndex->countReferencing($id);
        if ($referenceCount > 0 && !$force) {
            $sampleReferences = $this->referenceIndex->findReferencing($id, self::SAMPLE_REFERENCE_LIMIT);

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
}
