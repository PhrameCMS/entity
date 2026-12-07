<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;

final readonly class BundleDeleteOperation implements OperationInterface
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
        private EntityRepositoryInterface $repository,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'bundle.delete',
            description: 'Delete an empty entity bundle after verifying zero entities, zero attached field instances, and zero incoming entity_reference constraints target it. Inspect existing bundles via entity.schema first.',
            inputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'id'],
                'properties' => [
                    'entity_type' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Parent entity type machine name.',
                    ],
                    'id' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Machine name of the bundle to delete.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'id', 'deleted', 'bundle', 'diff', 'impact'],
                'properties' => [
                    'entity_type' => ['type' => 'string'],
                    'id' => ['type' => 'string'],
                    'deleted' => ['type' => 'boolean'],
                    'bundle' => ['type' => 'object'],
                    'diff' => EntityOperationSchemas::diffSchema(),
                    'impact' => [
                        'type' => 'object',
                        'required' => ['entity_count', 'attached_fields', 'incoming_references'],
                        'properties' => [
                            'entity_count' => ['type' => 'integer', 'minimum' => 0],
                            'attached_fields' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            'incoming_references' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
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
        $id = EntityOperationSchemas::requireString($input, 'id');

        $existing = $this->schemaRegistry->getBundle($entityType, $id);
        if ($existing === null) {
            throw new EntityNotFoundException(sprintf(
                'Bundle "%s.%s" was not found.',
                $entityType,
                $id,
            ));
        }

        $entityCount = $this->repository->list(new EntityQuery($entityType, $id, limit: 1))->total;

        $attachedFields = array_map(
            static fn(FieldInstanceDefinition $instance): string => $instance->fieldName,
            $this->schemaRegistry->listFieldInstances($entityType, $id),
        );
        sort($attachedFields, SORT_STRING);

        $incomingReferences = $this->findIncomingBundleReferences($entityType, $id);

        if ($entityCount > 0 || $attachedFields !== [] || $incomingReferences !== []) {
            $reasons = [];
            if ($entityCount > 0) {
                $reasons[] = sprintf('%d existing entity(ies)', $entityCount);
            }
            if ($attachedFields !== []) {
                $reasons[] = sprintf('%d attached field instance(s) (%s)', count($attachedFields), implode(', ', $attachedFields));
            }
            if ($incomingReferences !== []) {
                $reasons[] = sprintf('%d incoming entity_reference constraint(s) (%s)', count($incomingReferences), implode(', ', $incomingReferences));
            }

            throw new SchemaConflictException(
                message: sprintf(
                    'Cannot delete bundle "%s.%s": blocked by %s.',
                    $entityType,
                    $id,
                    implode('; ', $reasons),
                ),
                details: [
                    'entity_count' => $entityCount,
                    'attached_fields' => $attachedFields,
                    'attached_field_count' => count($attachedFields),
                    'incoming_references' => $incomingReferences,
                    'incoming_reference_count' => count($incomingReferences),
                ],
            );
        }

        $before = $existing->toArray();
        $diff = EntityOperationSchemas::buildDiff($before, null);
        $impact = [
            'entity_count' => 0,
            'attached_fields' => [],
            'incoming_references' => [],
        ];

        if (!$context->dryRun) {
            $this->schemaRegistry->deleteBundle($entityType, $id);
        }

        return new OperationResult(
            data: [
                'entity_type' => $entityType,
                'id' => $id,
                'deleted' => !$context->dryRun,
                'bundle' => $before,
                'diff' => $diff,
                'impact' => $impact,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: sprintf('entity.bundle.%s.%s', $entityType, $id),
            beforeHash: EntityOperationSchemas::hashArray($before),
            afterHash: null,
        );
    }

    /**
     * Finds field storages and field instances with explicit `entity_reference` constraints targeting `$entityType.$bundleId`.
     *
     * @return list<string>
     */
    private function findIncomingBundleReferences(string $entityType, string $bundleId): array
    {
        $sources = [];
        /** @var array<string, list<BundleDefinition>> $bundlesByEntityType */
        $bundlesByEntityType = [];

        foreach ($this->schemaRegistry->listFieldStorages() as $storage) {
            if ($storage->type !== 'entity_reference') {
                continue;
            }

            $storageTargetType = $storage->settings['target_entity_type'] ?? null;
            $storageTargetBundles = $storage->settings['target_bundles'] ?? null;

            if (
                $storageTargetType === $entityType
                && is_array($storageTargetBundles)
                && in_array($bundleId, $storageTargetBundles, true)
            ) {
                $sources[] = sprintf('field.storage.%s.%s', $storage->entityType, $storage->name);
            }

            $candidateBundles = $bundlesByEntityType[$storage->entityType]
                ??= $this->schemaRegistry->listBundles($storage->entityType);

            foreach ($candidateBundles as $candidateBundle) {
                if ($storage->entityType === $entityType && $candidateBundle->id === $bundleId) {
                    continue;
                }

                $instance = $this->schemaRegistry->getFieldInstance($storage->entityType, $candidateBundle->id, $storage->name);
                if ($instance === null) {
                    continue;
                }

                $hasBundleOverride = array_key_exists('target_bundles', $instance->constraints);
                $hasTypeOverride = array_key_exists('target_entity_type', $instance->constraints);
                if (!$hasBundleOverride && !$hasTypeOverride) {
                    continue;
                }

                $effectiveTargetType = $hasTypeOverride
                    ? $instance->constraints['target_entity_type']
                    : $storageTargetType;
                $effectiveTargetBundles = $hasBundleOverride
                    ? $instance->constraints['target_bundles']
                    : $storageTargetBundles;

                if (
                    $effectiveTargetType === $entityType
                    && is_array($effectiveTargetBundles)
                    && in_array($bundleId, $effectiveTargetBundles, true)
                ) {
                    $sources[] = sprintf(
                        'field.instance.%s.%s.%s',
                        $instance->entityType,
                        $instance->bundle,
                        $instance->fieldName,
                    );
                }
            }
        }

        sort($sources, SORT_STRING);

        return $sources;
    }
}
