<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\EntitySecondaryIndexSynchronizerInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use Throwable;

final readonly class FieldInstanceAttachOperation implements OperationInterface
{
    private FieldTypeRegistryInterface $fieldTypeRegistry;

    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
        ?FieldTypeRegistryInterface $fieldTypeRegistry = null,
        private ?EntitySecondaryIndexSynchronizerInterface $indexSynchronizer = null,
    ) {
        $this->fieldTypeRegistry = $fieldTypeRegistry ?? FieldTypeRegistry::withBuiltInTypes();
    }

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'field_instance.attach',
            description: 'Attach or update an existing field storage on an entity bundle with dry-run diff support. Create the bundle and field storage first.',
            inputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'bundle', 'field_name', 'label'],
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
                        'description' => 'Existing field storage machine name on the entity type.',
                    ],
                    'label' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => 'Human-readable field label shown in forms and schemas.',
                    ],
                    'description' => [
                        'type' => 'string',
                        'description' => 'Optional help text describing the field for editors and agents.',
                    ],
                    'required' => [
                        'type' => 'boolean',
                        'description' => 'Whether a non-null value is required on entity creation/update (default: false).',
                    ],
                    'default_value' => [
                        'type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'],
                        'description' => 'Optional default field value matching the field type schema when omitted on entity creation.',
                    ],
                    'constraints' => [
                        'type' => 'object',
                        'properties' => [
                            'unique' => [
                                'type' => 'boolean',
                                'description' => 'Whether field values must be unique within this bundle across all workflow states (single-value scalar fields only).',
                            ],
                        ],
                        'description' => 'Optional per-bundle validation overrides (e.g. unique, minLength, maxLength, pattern, enum, minimum, maximum, target_bundles).',
                    ],
                    'api_visible' => [
                        'type' => 'boolean',
                        'description' => 'Whether this field is exposed in public API schemas and responses (default: true).',
                    ],
                    'weight' => [
                        'type' => 'integer',
                        'default' => 0,
                        'description' => 'Optional display ordering weight for forms and compiled schemas (lower weights appear first; default: 0 on new attachments, preserved if omitted when updating).',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'bundle', 'field_name', 'changed', 'field_instance', 'diff'],
                'properties' => [
                    'entity_type' => ['type' => 'string'],
                    'bundle' => ['type' => 'string'],
                    'field_name' => ['type' => 'string'],
                    'changed' => ['type' => 'boolean'],
                    'field_instance' => ['type' => 'object'],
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
        $bundle = EntityOperationSchemas::requireString($input, 'bundle');
        $fieldName = EntityOperationSchemas::requireString($input, 'field_name');
        $label = EntityOperationSchemas::requireString($input, 'label');
        $description = EntityOperationSchemas::optionalString($input, 'description');
        $required = EntityOperationSchemas::optionalBool($input, 'required', false);
        $defaultValue = array_key_exists('default_value', $input) ? $input['default_value'] : null;
        $constraints = EntityOperationSchemas::optionalObject($input, 'constraints');
        $apiVisible = EntityOperationSchemas::optionalBool($input, 'api_visible', true);
        $requestedWeight = EntityOperationSchemas::optionalPresentInt($input, 'weight');

        $existing = $this->schemaRegistry->getFieldInstance($entityType, $bundle, $fieldName);
        $weight = $requestedWeight ?? ($existing !== null ? $existing->weight : 0);

        $definition = new FieldInstanceDefinition(
            entityType: $entityType,
            bundle: $bundle,
            fieldName: $fieldName,
            label: $label,
            description: $description,
            required: $required,
            defaultValue: $defaultValue,
            constraints: $constraints,
            apiVisible: $apiVisible,
            weight: $weight,
        );

        if ($this->schemaRegistry->getBundle($entityType, $bundle) === null) {
            throw new SchemaConflictException(sprintf(
                'Cannot attach field instance "%s.%s.%s": bundle "%s.%s" does not exist.',
                $entityType,
                $bundle,
                $fieldName,
                $entityType,
                $bundle,
            ));
        }

        $storage = $this->schemaRegistry->getFieldStorage($entityType, $fieldName);
        if ($storage === null) {
            throw new SchemaConflictException(sprintf(
                'Cannot attach field instance "%s.%s.%s": field storage "%s.%s" does not exist.',
                $entityType,
                $bundle,
                $fieldName,
                $entityType,
                $fieldName,
            ));
        }

        if ($definition->isUnique()) {
            ConfigEntitySchemaRegistry::assertUniqueConstraintSupported($storage, $definition);
        }

        $compiledSchema = $this->fieldTypeRegistry->get($storage->type)->jsonSchema($storage, $definition);
        ConfigEntitySchemaRegistry::assertIndexedStringLengthSupported($storage, $compiledSchema, $definition);

        $wasUnique = $existing !== null && $existing->isUnique();
        $isUnique = $definition->isUnique();

        if (!$wasUnique && $isUnique) {
            $this->indexSynchronizer?->assertNoUniqueDuplicates($entityType, $bundle, $fieldName);
        }

        $before = $existing?->toArray();
        $after = $definition->toArray();
        $changed = $before !== $after;
        $diff = EntityOperationSchemas::buildDiff($before, $after);

        if (!$context->dryRun) {
            $this->schemaRegistry->saveFieldInstance($definition);

            if (!$wasUnique && $isUnique) {
                try {
                    $this->indexSynchronizer?->backfillUniqueFieldInstance($entityType, $bundle, $fieldName);
                } catch (Throwable $e) {
                    try {
                        if ($existing !== null) {
                            $this->schemaRegistry->saveFieldInstance($existing);
                        } else {
                            $this->schemaRegistry->deleteFieldInstance($entityType, $bundle, $fieldName);
                        }
                    } catch (Throwable) {
                        // Preserve the original backfill failure if compensating config revert fails.
                    }

                    throw $e;
                }
            } elseif ($wasUnique && !$isUnique) {
                $this->indexSynchronizer?->purgeUniqueFieldInstance($entityType, $bundle, $fieldName);
            }
        }

        return new OperationResult(
            data: [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'field_name' => $fieldName,
                'changed' => $changed,
                'field_instance' => $after,
                'diff' => $diff,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: sprintf('field.instance.%s.%s.%s', $entityType, $bundle, $fieldName),
            beforeHash: $before !== null ? EntityOperationSchemas::hashArray($before) : null,
            afterHash: EntityOperationSchemas::hashArray($after),
        );
    }
}
