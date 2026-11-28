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
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityListOperation implements OperationInterface
{
    public function __construct(
        private EntityRepositoryInterface $repository,
        private PolicyEnforcerInterface $policyEnforcer,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.list',
            description: 'List entities for an entity type and bundle with optional workflow state, field filters, sorting, and pagination.',
            inputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'bundle'],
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
                    'state' => [
                        'type' => 'string',
                        'enum' => WorkflowState::values(),
                        'description' => 'Optional workflow state filter.',
                    ],
                    'filters' => [
                        'type' => 'object',
                        'description' => 'Optional map of field or base column names (e.g. id, created_at, updated_at) to exact-match values, arrays (in), or operator maps (eq, neq, lt, lte, gt, gte, in, contains).',
                    ],
                    'sort' => [
                        'type' => 'array',
                        'description' => 'Optional list of sort clauses ordered by precedence.',
                        'items' => [
                            'type' => 'object',
                            'required' => ['field'],
                            'properties' => [
                                'field' => ['type' => 'string', 'minLength' => 1],
                                'direction' => [
                                    'type' => 'string',
                                    'enum' => ['asc', 'desc'],
                                ],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => 500,
                        'description' => 'Maximum number of entities to return (1-500).',
                    ],
                    'offset' => [
                        'type' => 'integer',
                        'minimum' => 0,
                        'description' => 'Zero-based pagination offset.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['items', 'total', 'limit', 'offset'],
                'properties' => [
                    'items' => [
                        'type' => 'array',
                        'items' => EntityOperationSchemas::entityRecordSchema(),
                    ],
                    'total' => ['type' => 'integer', 'minimum' => 0],
                    'limit' => ['type' => 'integer', 'minimum' => 1],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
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
        $entityType = EntityOperationSchemas::requireString($input, 'entity_type');
        $bundle = EntityOperationSchemas::requireString($input, 'bundle');

        $readPermission = sprintf('entity.%s.%s.read', $entityType, $bundle);
        $readPublishedPermission = sprintf('entity.%s.%s.read_published', $entityType, $bundle);
        $policyContext = [
            'input' => $input,
            'dryRun' => $context->dryRun,
            'correlationId' => $context->correlationId,
            'entity_type' => $entityType,
            'bundle' => $bundle,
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

        $state = null;
        if (array_key_exists('state', $input)) {
            $stateRaw = EntityOperationSchemas::requireString($input, 'state');
            $state = WorkflowState::tryFrom($stateRaw);
            if ($state === null) {
                throw new EntityException(sprintf('Invalid state "%s".', $stateRaw));
            }
        }

        $filters = EntityOperationSchemas::optionalObject($input, 'filters');

        if ($publishedOnly) {
            if ($state !== null && $state !== WorkflowState::Published) {
                throw AuthorizationException::denied(
                    actorId: $context->actor->id(),
                    operation: $this->metadata()->name,
                    requiredPermissions: [$readPermission],
                    reason: sprintf(
                        'Published-only read access cannot query workflow state "%s".',
                        $state->value,
                    ),
                );
            }

            if (array_key_exists('state', $filters) && $filters['state'] !== WorkflowState::Published->value) {
                throw AuthorizationException::denied(
                    actorId: $context->actor->id(),
                    operation: $this->metadata()->name,
                    requiredPermissions: [$readPermission],
                    reason: 'Published-only read access cannot filter on non-published workflow states.',
                );
            }

            $state = WorkflowState::Published;
        }

        /** @var list<array{field: string, direction: 'asc'|'desc'}> $sort */
        $sort = [];
        if (array_key_exists('sort', $input)) {
            $rawSort = $input['sort'];
            if (!is_array($rawSort) || !array_is_list($rawSort)) {
                throw new EntityException('Input "sort" must be a list of sort clauses.');
            }

            foreach ($rawSort as $index => $clause) {
                if (!is_array($clause)) {
                    throw new EntityException(sprintf('Sort clause at index %d must be an object.', $index));
                }

                $field = $clause['field'] ?? null;
                if (!is_string($field) || trim($field) === '') {
                    throw new EntityException(sprintf('Sort clause at index %d must specify a non-empty string field.', $index));
                }

                $direction = $clause['direction'] ?? 'asc';
                if ($direction !== 'asc' && $direction !== 'desc') {
                    throw new EntityException(sprintf('Sort clause at index %d must have direction "asc" or "desc".', $index));
                }

                $sort[] = [
                    'field' => $field,
                    'direction' => $direction,
                ];
            }
        }

        $limit = 50;
        if (array_key_exists('limit', $input)) {
            if (!is_int($input['limit'])) {
                throw new EntityException('Input "limit" must be an integer.');
            }
            $limit = $input['limit'];
        }

        $offset = 0;
        if (array_key_exists('offset', $input)) {
            if (!is_int($input['offset'])) {
                throw new EntityException('Input "offset" must be an integer.');
            }
            $offset = $input['offset'];
        }

        $query = new EntityQuery(
            entityType: $entityType,
            bundle: $bundle,
            filters: $filters,
            sort: $sort,
            limit: $limit,
            offset: $offset,
            state: $state,
        );

        $page = $this->repository->list($query);

        return new OperationResult(
            data: $page->toArray(),
            dryRun: false,
            target: sprintf('%s.%s', $entityType, $bundle),
        );
    }
}
