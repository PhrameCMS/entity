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

final readonly class FieldStorageDeleteOperation implements OperationInterface
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'field_storage.delete',
            description: 'Delete an unused field storage definition after verifying zero field instances remain attached. Inspect existing fields via entity.schema first.',
            inputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'name'],
                'properties' => [
                    'entity_type' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Parent entity type machine name.',
                    ],
                    'name' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Machine name of the field storage to delete.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'name', 'deleted', 'field_storage', 'diff', 'impact'],
                'properties' => [
                    'entity_type' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'deleted' => ['type' => 'boolean'],
                    'field_storage' => ['type' => 'object'],
                    'diff' => EntityOperationSchemas::diffSchema(),
                    'impact' => [
                        'type' => 'object',
                        'required' => ['attached_bundles', 'attached_bundle_count'],
                        'properties' => [
                            'attached_bundles' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            'attached_bundle_count' => ['type' => 'integer', 'minimum' => 0],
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
        $name = EntityOperationSchemas::requireString($input, 'name');

        $existing = $this->schemaRegistry->getFieldStorage($entityType, $name);
        if ($existing === null) {
            throw new EntityNotFoundException(sprintf(
                'Field storage "%s.%s" was not found.',
                $entityType,
                $name,
            ));
        }

        $attachedBundles = [];
        foreach ($this->schemaRegistry->listBundles($entityType) as $bundleDef) {
            if ($this->schemaRegistry->getFieldInstance($entityType, $bundleDef->id, $name) !== null) {
                $attachedBundles[] = $bundleDef->id;
            }
        }
        sort($attachedBundles, SORT_STRING);

        if ($attachedBundles !== []) {
            throw new SchemaConflictException(
                message: sprintf(
                    'Cannot delete field storage "%s.%s": still attached to %d bundle(s) (%s). Detach all field instances first.',
                    $entityType,
                    $name,
                    count($attachedBundles),
                    implode(', ', $attachedBundles),
                ),
                details: [
                    'attached_bundles' => $attachedBundles,
                    'attached_bundle_count' => count($attachedBundles),
                ],
            );
        }

        $before = $existing->toArray();
        $diff = EntityOperationSchemas::buildDiff($before, null);
        $impact = [
            'attached_bundles' => [],
            'attached_bundle_count' => 0,
        ];

        if (!$context->dryRun) {
            $this->schemaRegistry->deleteFieldStorage($entityType, $name);
        }

        return new OperationResult(
            data: [
                'entity_type' => $entityType,
                'name' => $name,
                'deleted' => !$context->dryRun,
                'field_storage' => $before,
                'diff' => $diff,
                'impact' => $impact,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: sprintf('field.storage.%s.%s', $entityType, $name),
            beforeHash: EntityOperationSchemas::hashArray($before),
            afterHash: null,
        );
    }
}
