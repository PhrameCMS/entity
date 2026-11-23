<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Schema\EntityTypeDefinition;

final readonly class EntityTypeCreateOperation implements OperationInterface
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity_type.create',
            description: 'Create or update an entity type definition with dry-run diff support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id', 'label'],
                'properties' => [
                    'id' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                    ],
                    'label' => [
                        'type' => 'string',
                        'minLength' => 1,
                    ],
                    'description' => ['type' => 'string'],
                    'revisionable' => ['type' => 'boolean'],
                    'translatable' => ['type' => 'boolean'],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['id', 'changed', 'entity_type', 'diff'],
                'properties' => [
                    'id' => ['type' => 'string'],
                    'changed' => ['type' => 'boolean'],
                    'entity_type' => ['type' => 'object'],
                    'diff' => EntityOperationSchemas::diffSchema(),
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
        $label = EntityOperationSchemas::requireString($input, 'label');
        $description = EntityOperationSchemas::optionalString($input, 'description');
        $revisionable = EntityOperationSchemas::optionalBool($input, 'revisionable', true);
        $translatable = EntityOperationSchemas::optionalBool($input, 'translatable', false);

        $definition = new EntityTypeDefinition(
            id: $id,
            label: $label,
            description: $description,
            revisionable: $revisionable,
            translatable: $translatable,
        );

        $existing = $this->schemaRegistry->getEntityType($id);
        $before = $existing?->toArray();
        $after = $definition->toArray();
        $changed = $before !== $after;
        $diff = EntityOperationSchemas::buildDiff($before, $after);

        if (!$context->dryRun) {
            $this->schemaRegistry->saveEntityType($definition);
        }

        return new OperationResult(
            data: [
                'id' => $id,
                'changed' => $changed,
                'entity_type' => $after,
                'diff' => $diff,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: 'entity.type.' . $id,
            beforeHash: $before !== null ? EntityOperationSchemas::hashArray($before) : null,
            afterHash: EntityOperationSchemas::hashArray($after),
        );
    }
}
