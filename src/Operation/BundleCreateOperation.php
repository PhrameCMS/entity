<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class BundleCreateOperation implements OperationInterface
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'bundle.create',
            description: 'Create or update an entity bundle definition with dry-run diff support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'id', 'label'],
                'properties' => [
                    'entity_type' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                    ],
                    'id' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                    ],
                    'label' => [
                        'type' => 'string',
                        'minLength' => 1,
                    ],
                    'description' => ['type' => 'string'],
                    'default_state' => [
                        'type' => 'string',
                        'enum' => WorkflowState::values(),
                    ],
                    'label_template' => [
                        'type' => ['string', 'null'],
                        'maxLength' => BundleDefinition::MAX_LABEL_TEMPLATE_LENGTH,
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'id', 'changed', 'bundle', 'diff'],
                'properties' => [
                    'entity_type' => ['type' => 'string'],
                    'id' => ['type' => 'string'],
                    'changed' => ['type' => 'boolean'],
                    'bundle' => ['type' => 'object'],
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
        $entityType = EntityOperationSchemas::requireString($input, 'entity_type');
        $id = EntityOperationSchemas::requireString($input, 'id');
        $label = EntityOperationSchemas::requireString($input, 'label');
        $description = EntityOperationSchemas::optionalString($input, 'description');

        $defaultStateRaw = EntityOperationSchemas::optionalString($input, 'default_state', WorkflowState::Draft->value);
        $defaultState = WorkflowState::tryFrom($defaultStateRaw);
        if ($defaultState === null) {
            throw new EntityException(sprintf('Invalid default_state "%s".', $defaultStateRaw));
        }

        $labelTemplate = EntityOperationSchemas::optionalNullableString($input, 'label_template');

        $definition = new BundleDefinition(
            entityType: $entityType,
            id: $id,
            label: $label,
            description: $description,
            defaultState: $defaultState,
            labelTemplate: $labelTemplate,
        );

        if ($this->schemaRegistry->getEntityType($entityType) === null) {
            throw new SchemaConflictException(sprintf(
                'Cannot save bundle "%s.%s": parent entity type "%s" does not exist.',
                $entityType,
                $id,
                $entityType,
            ));
        }

        $existing = $this->schemaRegistry->getBundle($entityType, $id);
        $before = $existing?->toArray();
        $after = $definition->toArray();
        $changed = $before !== $after;
        $diff = EntityOperationSchemas::buildDiff($before, $after);

        if (!$context->dryRun) {
            $this->schemaRegistry->saveBundle($definition);
        }

        return new OperationResult(
            data: [
                'entity_type' => $entityType,
                'id' => $id,
                'changed' => $changed,
                'bundle' => $after,
                'diff' => $diff,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: sprintf('entity.bundle.%s.%s', $entityType, $id),
            beforeHash: $before !== null ? EntityOperationSchemas::hashArray($before) : null,
            afterHash: EntityOperationSchemas::hashArray($after),
        );
    }
}
