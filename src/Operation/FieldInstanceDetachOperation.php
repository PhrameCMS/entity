<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\EntitySecondaryIndexSynchronizerInterface;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Model\EntityQuery;

final readonly class FieldInstanceDetachOperation implements OperationInterface
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
        private EntityRepositoryInterface $repository,
        private BundleSchemaCompilerInterface $schemaCompiler,
        private ?EntitySecondaryIndexSynchronizerInterface $indexSynchronizer = null,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'field_instance.detach',
            description: 'Detach a field instance from a bundle and recompile the active bundle schema while preserving immutable historical entity revisions. Inspect existing fields via entity.schema first.',
            inputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'bundle', 'field_name'],
                'properties' => [
                    'entity_type' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Parent entity type machine name.',
                    ],
                    'bundle' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Target bundle machine name.',
                    ],
                    'field_name' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Machine name of the attached field instance to detach.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'bundle', 'field_name', 'detached', 'field_instance', 'diff', 'impact'],
                'properties' => [
                    'entity_type' => ['type' => 'string'],
                    'bundle' => ['type' => 'string'],
                    'field_name' => ['type' => 'string'],
                    'detached' => ['type' => 'boolean'],
                    'field_instance' => ['type' => 'object'],
                    'diff' => EntityOperationSchemas::diffSchema(),
                    'impact' => [
                        'type' => 'object',
                        'required' => ['entity_count', 'preserves_revisions'],
                        'properties' => [
                            'entity_count' => ['type' => 'integer', 'minimum' => 0],
                            'preserves_revisions' => ['type' => 'boolean'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: ['schema.modify'],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $entityType = EntityOperationSchemas::requireString($input, 'entity_type');
        $bundle = EntityOperationSchemas::requireString($input, 'bundle');
        $fieldName = EntityOperationSchemas::requireString($input, 'field_name');

        $existing = $this->schemaRegistry->getFieldInstance($entityType, $bundle, $fieldName);
        if ($existing === null) {
            throw new EntityNotFoundException(sprintf(
                'Field instance "%s.%s.%s" was not found.',
                $entityType,
                $bundle,
                $fieldName,
            ));
        }

        $entityCount = $this->repository->list(new EntityQuery($entityType, $bundle, limit: 1))->total;

        $before = $existing->toArray();
        $diff = EntityOperationSchemas::buildDiff($before, null);
        $impact = [
            'entity_count' => $entityCount,
            'preserves_revisions' => true,
        ];

        if (!$context->dryRun) {
            $this->schemaRegistry->deleteFieldInstance($entityType, $bundle, $fieldName);
            $this->indexSynchronizer?->purgeFieldInstance($entityType, $bundle, $fieldName);
            $this->schemaCompiler->compile($entityType, $bundle);
        }

        return new OperationResult(
            data: [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'field_name' => $fieldName,
                'detached' => !$context->dryRun,
                'field_instance' => $before,
                'diff' => $diff,
                'impact' => $impact,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: sprintf('field.instance.%s.%s.%s', $entityType, $bundle, $fieldName),
            beforeHash: EntityOperationSchemas::hashArray($before),
            afterHash: null,
        );
    }
}
