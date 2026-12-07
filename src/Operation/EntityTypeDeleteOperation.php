<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class EntityTypeDeleteOperation implements OperationInterface
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity_type.delete',
            description: 'Delete an entity type definition after verifying zero bundles, zero field storages, and zero incoming entity_reference targets remain. Inspect existing entity types via entity.schema first.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id'],
                'properties' => [
                    'id' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Machine name of the entity type to delete.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['id', 'deleted', 'entity_type', 'diff', 'impact'],
                'properties' => [
                    'id' => ['type' => 'string'],
                    'deleted' => ['type' => 'boolean'],
                    'entity_type' => ['type' => 'object'],
                    'diff' => EntityOperationSchemas::diffSchema(),
                    'impact' => [
                        'type' => 'object',
                        'required' => ['bundles', 'field_storages', 'incoming_references'],
                        'properties' => [
                            'bundles' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            'field_storages' => [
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
        $id = EntityOperationSchemas::requireString($input, 'id');

        $existing = $this->schemaRegistry->getEntityType($id);
        if ($existing === null) {
            throw new EntityNotFoundException(sprintf(
                'Entity type "%s" was not found.',
                $id,
            ));
        }

        $bundles = array_map(
            static fn(BundleDefinition $bundle): string => $bundle->id,
            $this->schemaRegistry->listBundles($id),
        );
        sort($bundles, SORT_STRING);

        $fieldStorages = array_map(
            static fn(FieldStorageDefinition $storage): string => $storage->name,
            $this->schemaRegistry->listFieldStorages($id),
        );
        sort($fieldStorages, SORT_STRING);

        $incomingReferences = $this->findIncomingEntityTypeReferences($id);

        if ($bundles !== [] || $fieldStorages !== [] || $incomingReferences !== []) {
            $reasons = [];
            if ($bundles !== []) {
                $reasons[] = sprintf('%d remaining bundle(s) (%s)', count($bundles), implode(', ', $bundles));
            }
            if ($fieldStorages !== []) {
                $reasons[] = sprintf('%d remaining field storage(s) (%s)', count($fieldStorages), implode(', ', $fieldStorages));
            }
            if ($incomingReferences !== []) {
                $reasons[] = sprintf('%d incoming entity_reference target(s) (%s)', count($incomingReferences), implode(', ', $incomingReferences));
            }

            throw new SchemaConflictException(
                message: sprintf(
                    'Cannot delete entity type "%s": blocked by %s.',
                    $id,
                    implode('; ', $reasons),
                ),
                details: [
                    'bundles' => $bundles,
                    'bundle_count' => count($bundles),
                    'field_storages' => $fieldStorages,
                    'field_storage_count' => count($fieldStorages),
                    'incoming_references' => $incomingReferences,
                    'incoming_reference_count' => count($incomingReferences),
                ],
            );
        }

        $before = $existing->toArray();
        $diff = EntityOperationSchemas::buildDiff($before, null);
        $impact = [
            'bundles' => [],
            'field_storages' => [],
            'incoming_references' => [],
        ];

        if (!$context->dryRun) {
            $this->schemaRegistry->deleteEntityType($id);
        }

        return new OperationResult(
            data: [
                'id' => $id,
                'deleted' => !$context->dryRun,
                'entity_type' => $before,
                'diff' => $diff,
                'impact' => $impact,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: 'entity.type.' . $id,
            beforeHash: EntityOperationSchemas::hashArray($before),
            afterHash: null,
        );
    }

    /**
     * Finds external `entity_reference` storages or instances targeting `$entityType`.
     *
     * @return list<string>
     */
    private function findIncomingEntityTypeReferences(string $entityType): array
    {
        $sources = [];
        /** @var array<string, list<BundleDefinition>> $bundlesByEntityType */
        $bundlesByEntityType = [];

        foreach ($this->schemaRegistry->listFieldStorages() as $storage) {
            if ($storage->type !== 'entity_reference' || $storage->entityType === $entityType) {
                continue;
            }

            if (($storage->settings['target_entity_type'] ?? null) === $entityType) {
                $sources[] = sprintf('field.storage.%s.%s', $storage->entityType, $storage->name);
            }

            $candidateBundles = $bundlesByEntityType[$storage->entityType]
                ??= $this->schemaRegistry->listBundles($storage->entityType);

            foreach ($candidateBundles as $candidateBundle) {
                $instance = $this->schemaRegistry->getFieldInstance($storage->entityType, $candidateBundle->id, $storage->name);
                if ($instance === null) {
                    continue;
                }

                if (($instance->constraints['target_entity_type'] ?? null) === $entityType) {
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
