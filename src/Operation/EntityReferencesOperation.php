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
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Model\EntityReferenceUsage;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityReferencesOperation implements OperationInterface
{
    private const int REFERENCE_SCAN_BATCH_SIZE = 500;
    public function __construct(
        private EntityRepositoryInterface $repository,
        private EntityReferenceIndexInterface $referenceIndex,
        private PolicyEnforcerInterface $policyEnforcer,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.references',
            description: 'List entities that reference a target entity via entity_reference fields.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id'],
                'properties' => [
                    'id' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 64,
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => 500,
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['target_id', 'count', 'redacted_count', 'references'],
                'properties' => [
                    'target_id' => ['type' => 'string'],
                    'count' => ['type' => 'integer', 'minimum' => 0],
                    'redacted_count' => ['type' => 'integer', 'minimum' => 0],
                    'references' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => [
                                'source_id',
                                'source_entity_type',
                                'source_bundle',
                                'source_display_label',
                                'source_state',
                                'field_name',
                            ],
                            'properties' => [
                                'source_id' => ['type' => 'string'],
                                'source_entity_type' => ['type' => 'string'],
                                'source_bundle' => ['type' => 'string'],
                                'source_display_label' => ['type' => 'string'],
                                'source_state' => [
                                    'type' => 'string',
                                    'enum' => WorkflowState::values(),
                                ],
                                'field_name' => ['type' => 'string'],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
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

        $limit = 50;
        if (array_key_exists('limit', $input)) {
            if (!is_int($input['limit'])) {
                throw new EntityException('Input "limit" must be an integer.');
            }
            $limit = $input['limit'];
        }

        if ($limit < 1) {
            throw new EntityException('Input "limit" must be at least 1.');
        }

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

        $totalCount = $this->referenceIndex->countReferencing($id);
        $visibilityFilter = new ReferenceVisibilityFilter(
            policyEnforcer: $this->policyEnforcer,
            context: $context,
            operation: $this->metadata()->name,
            input: $input,
        );

        $visibleCount = 0;
        $redactedCount = 0;
        /** @var list<EntityReferenceUsage> $limitedReferences */
        $limitedReferences = [];

        if ($totalCount > 0) {
            if ($this->referenceIndex instanceof DatabaseEntityRepository) {
                for ($offset = 0; $offset < $totalCount; $offset += self::REFERENCE_SCAN_BATCH_SIZE) {
                    $batchLimit = min(self::REFERENCE_SCAN_BATCH_SIZE, $totalCount - $offset);
                    $batch = $this->referenceIndex->findReferencing($id, $batchLimit, $offset);
                    $batchVisible = $visibilityFilter->filterBatch($batch);

                    $batchVisibleCount = count($batchVisible);
                    $visibleCount += $batchVisibleCount;
                    $redactedCount += count($batch) - $batchVisibleCount;

                    $remaining = $limit - count($limitedReferences);
                    if ($remaining > 0 && $batchVisible !== []) {
                        array_push($limitedReferences, ...array_slice($batchVisible, 0, $remaining));
                    }
                }
            } else {
                $allReferences = $this->referenceIndex->findReferencing($id, $totalCount);
                $visibleReferences = $visibilityFilter->filterBatch($allReferences);
                $visibleCount = count($visibleReferences);
                $redactedCount = count($allReferences) - $visibleCount;
                $limitedReferences = array_slice($visibleReferences, 0, $limit);
            }
        }

        $serialized = array_map(
            static fn(EntityReferenceUsage $usage): array => $usage->toArray(),
            $limitedReferences,
        );

        return new OperationResult(
            data: [
                'target_id' => $id,
                'count' => $visibleCount,
                'redacted_count' => $redactedCount,
                'references' => $serialized,
            ],
            dryRun: false,
            target: $id,
        );
    }
}
