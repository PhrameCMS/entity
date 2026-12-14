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
use PhrameCms\Entity\Model\EntityRevision;

final readonly class EntityRevisionsOperation implements OperationInterface
{
    public function __construct(
        private EntityRepositoryInterface $repository,
        private PolicyEnforcerInterface $policyEnforcer,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.revisions',
            description: 'Return immutable revision history for an entity ordered newest-first.',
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
                'required' => ['entity_id', 'revisions', 'count'],
                'properties' => [
                    'entity_id' => ['type' => 'string'],
                    'revisions' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => [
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
                            ],
                            'properties' => [
                                'revision_id' => ['type' => 'string'],
                                'entity_id' => ['type' => 'string'],
                                'entity_type' => ['type' => 'string'],
                                'bundle' => ['type' => 'string'],
                                'state' => ['type' => 'string'],
                                'fields' => ['type' => 'object'],
                                'log_message' => ['type' => 'string'],
                                'actor_id' => ['type' => 'string'],
                                'actor_type' => ['type' => 'string'],
                                'created_at' => ['type' => 'string'],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
                    'count' => ['type' => 'integer', 'minimum' => 0],
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: false,
            supportsDryRun: false,
            discoveryPermissionPatterns: ['entity.*.*.read'],
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = EntityOperationSchemas::requireString($input, 'id');

        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw EntityNotFoundException::forId($id);
        }

        $permission = sprintf('entity.%s.%s.read', $existing->entityType, $existing->bundle);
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

        $revisions = $this->repository->revisions($id);
        $serialized = array_map(
            static fn(EntityRevision $revision): array => $revision->toArray(),
            $revisions,
        );

        return new OperationResult(
            data: [
                'entity_id' => $id,
                'revisions' => $serialized,
                'count' => count($serialized),
            ],
            dryRun: false,
            target: $id,
        );
    }
}
