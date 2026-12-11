<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Field\Type\EmailFieldType;
use PhrameCms\Entity\Field\Type\SlugFieldType;
use PhrameCms\Entity\Field\Type\StringFieldType;
use PhrameCms\Entity\Field\Type\UrlFieldType;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class FieldStorageCreateOperation implements OperationInterface
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
        private FieldTypeRegistryInterface $fieldTypeRegistry,
    ) {}

    public function metadata(): OperationMetadata
    {
        $registeredTypes = array_keys($this->fieldTypeRegistry->all());
        sort($registeredTypes, SORT_STRING);

        $typeProperty = [
            'type' => 'string',
            'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
            'description' => 'Registered field type machine name (e.g. "string" for short text, "text" for multi-line/long text, "integer", "float", "boolean", "datetime", "json", "slug", "url", "email", "color", "entity_reference").',
        ];
        if ($registeredTypes !== []) {
            $typeProperty['enum'] = $registeredTypes;
        }

        return new OperationMetadata(
            name: 'field_storage.create',
            description: 'Create or update a reusable field storage definition on an entity type (then attach it to bundles via field_instance.attach). Inspect existing fields via entity.schema first.',
            inputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'name', 'type'],
                'properties' => [
                    'entity_type' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Parent entity type machine name.',
                    ],
                    'name' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Field machine name shared across bundles of this entity type (e.g. "title", "body").',
                    ],
                    'type' => $typeProperty,
                    'cardinality' => [
                        'type' => 'integer',
                        'minimum' => FieldStorageDefinition::UNLIMITED_CARDINALITY,
                        'description' => 'Max values per entity: 1 for single value (default), -1 for unlimited array, or >1 for a fixed-size array (0 is invalid).',
                    ],
                    'settings' => [
                        'type' => 'object',
                        'description' => 'Optional field-type settings (e.g. {"target_entity_type": "taxonomy", "target_bundles": ["tag"]} for entity_reference, {"maxLength": 255, "enum": [...]} for string, {"format": "markdown"} for text).',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'name', 'changed', 'field_storage', 'diff'],
                'properties' => [
                    'entity_type' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'changed' => ['type' => 'boolean'],
                    'field_storage' => ['type' => 'object'],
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
        $name = EntityOperationSchemas::requireString($input, 'name');
        $type = EntityOperationSchemas::requireString($input, 'type');

        $cardinality = 1;
        if (array_key_exists('cardinality', $input)) {
            if (!is_int($input['cardinality'])) {
                throw new EntityException('Input "cardinality" must be an integer.');
            }
            $cardinality = $input['cardinality'];
        }

        $settings = EntityOperationSchemas::optionalObject($input, 'settings');

        $definition = new FieldStorageDefinition(
            entityType: $entityType,
            name: $name,
            type: $type,
            cardinality: $cardinality,
            settings: $settings,
        );

        if ($this->schemaRegistry->getEntityType($entityType) === null) {
            throw new SchemaConflictException(sprintf(
                'Cannot save field storage "%s.%s": parent entity type "%s" does not exist.',
                $entityType,
                $name,
                $entityType,
            ));
        }

        if (!$this->fieldTypeRegistry->has($type)) {
            throw UnknownFieldTypeException::forType($type, availableTypes: array_keys($this->fieldTypeRegistry->all()));
        }

        $existing = $this->schemaRegistry->getFieldStorage($entityType, $name);
        if ($existing !== null && $existing->type !== $type) {
            $attachedBundles = [];
            foreach ($this->schemaRegistry->listBundles($entityType) as $bundleDef) {
                if ($this->schemaRegistry->getFieldInstance($entityType, $bundleDef->id, $name) !== null) {
                    $attachedBundles[] = $bundleDef->id;
                }
            }

            if ($attachedBundles !== []) {
                sort($attachedBundles, SORT_STRING);

                throw new SchemaConflictException(sprintf(
                    'Cannot change field storage "%s.%s" type from "%s" to "%s" while attached to bundles (%s).',
                    $entityType,
                    $name,
                    $existing->type,
                    $type,
                    implode(', ', $attachedBundles),
                ));
            }
        }

        if ($existing !== null && ($definition->isMultiple() || !ConfigEntitySchemaRegistry::isUniqueEligibleFieldType($definition->type))) {
            $uniqueBundles = [];
            foreach ($this->schemaRegistry->listBundles($entityType) as $bundleDef) {
                $attachedInstance = $this->schemaRegistry->getFieldInstance($entityType, $bundleDef->id, $name);
                if ($attachedInstance !== null && $attachedInstance->isUnique()) {
                    $uniqueBundles[] = $bundleDef->id;
                }
            }

            if ($uniqueBundles !== []) {
                sort($uniqueBundles, SORT_STRING);

                throw new SchemaConflictException(sprintf(
                    'Cannot update field storage "%s.%s" to type "%s" with cardinality %d while unique field instance(s) are attached to bundles (%s).',
                    $entityType,
                    $name,
                    $definition->type,
                    $definition->cardinality,
                    implode(', ', $uniqueBundles),
                ));
            }
        }

        $fieldType = $this->fieldTypeRegistry->get($type);
        if (
            $fieldType instanceof StringFieldType
            || $fieldType instanceof SlugFieldType
            || $fieldType instanceof UrlFieldType
            || $fieldType instanceof EmailFieldType
        ) {
            $compiledSchema = $fieldType->jsonSchema(
                $definition,
                new FieldInstanceDefinition($entityType, 'validation', $name, $name),
            );
            ConfigEntitySchemaRegistry::assertIndexedStringLengthSupported($definition, $compiledSchema);
        }

        if ($existing !== null && $definition->isIndexed()) {
            foreach ($this->schemaRegistry->listBundles($entityType) as $bundleDef) {
                $attachedInstance = $this->schemaRegistry->getFieldInstance($entityType, $bundleDef->id, $name);
                if ($attachedInstance === null) {
                    continue;
                }

                $instanceSchema = $fieldType->jsonSchema($definition, $attachedInstance);
                ConfigEntitySchemaRegistry::assertIndexedStringLengthSupported($definition, $instanceSchema, $attachedInstance);
            }
        }

        $before = $existing?->toArray();
        $after = $definition->toArray();
        $changed = $before !== $after;
        $diff = EntityOperationSchemas::buildDiff($before, $after);

        if (!$context->dryRun) {
            $this->schemaRegistry->saveFieldStorage($definition);
        }

        return new OperationResult(
            data: [
                'entity_type' => $entityType,
                'name' => $name,
                'changed' => $changed,
                'field_storage' => $after,
                'diff' => $diff,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: sprintf('field.storage.%s.%s', $entityType, $name),
            beforeHash: $before !== null ? EntityOperationSchemas::hashArray($before) : null,
            afterHash: EntityOperationSchemas::hashArray($after),
        );
    }
}
