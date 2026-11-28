<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityGetOperation implements OperationInterface
{
    public function __construct(
        private EntityRepositoryInterface $repository,
        private PolicyEnforcerInterface $policyEnforcer,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.get',
            description: 'Fetch a single entity by ID.',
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
                'required' => ['entity'],
                'properties' => [
                    'entity' => EntityOperationSchemas::entityRecordSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: false,
            supportsDryRun: false,
            discoveryPermissionPatterns: ['entity.*.*.read', 'entity.*.*.read_published'],
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = EntityOperationSchemas::requireString($input, 'id');

        $record = $this->repository->findById($id);
        if ($record === null) {
            throw EntityNotFoundException::forId($id);
        }

        $readPermission = sprintf('entity.%s.%s.read', $record->entityType, $record->bundle);
        $readPublishedPermission = sprintf('entity.%s.%s.read_published', $record->entityType, $record->bundle);
        $policyContext = [
            'input' => $input,
            'dryRun' => $context->dryRun,
            'correlationId' => $context->correlationId,
            'entity_type' => $record->entityType,
            'bundle' => $record->bundle,
        ];

        $publishedOnly = false;
        try {
            $this->policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $this->metadata()->name,
                requiredPermissions: [$readPermission],
                context: $policyContext,
            );
        } catch (AuthorizationException $readDenied) {
            try {
                $this->policyEnforcer->assertAllowed(
                    actor: $context->actor,
                    operation: $this->metadata()->name,
                    requiredPermissions: [$readPublishedPermission],
                    context: $policyContext,
                );
                $publishedOnly = true;
            } catch (AuthorizationException) {
                throw $readDenied;
            }
        }

        if ($publishedOnly && $record->state !== WorkflowState::Published) {
            throw EntityNotFoundException::forId($id);
        }

        $serialized = $record->toArray();

        return new OperationResult(
            data: ['entity' => $serialized],
            dryRun: false,
            target: $record->id,
            afterHash: EntityOperationSchemas::hashArray($serialized),
        );
    }
}
