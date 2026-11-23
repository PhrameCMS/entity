<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Exception\EntityNotFoundException;

final readonly class EntityDeleteOperation implements OperationInterface
{
    public function __construct(
        private EntityRepositoryInterface $repository,
        private PolicyEnforcerInterface $policyEnforcer,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.delete',
            description: 'Delete an entity and its revision history, with dry-run diff support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id'],
                'properties' => [
                    'id' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 64,
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['id', 'deleted', 'diff'],
                'properties' => [
                    'id' => ['type' => 'string'],
                    'deleted' => ['type' => 'boolean'],
                    'diff' => EntityOperationSchemas::diffSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = EntityOperationSchemas::requireString($input, 'id');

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

        $before = $existing->toArray();
        $diff = EntityOperationSchemas::buildDiff($before, null);

        if (!$context->dryRun) {
            $this->repository->delete($id);
        }

        return new OperationResult(
            data: [
                'id' => $id,
                'deleted' => !$context->dryRun,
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
