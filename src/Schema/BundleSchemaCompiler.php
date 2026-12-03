<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Event\BundleSchemaAlterEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class BundleSchemaCompiler implements BundleSchemaCompilerInterface
{
    public const string JSON_SCHEMA_DRAFT = 'https://json-schema.org/draft/2020-12/schema';

    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
        private FieldTypeRegistryInterface $fieldTypeRegistry,
        private ?EventDispatcherInterface $eventDispatcher = null,
    ) {}

    public function compile(string $entityType, string $bundle): array
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');

        $bundleDefinition = $this->schemaRegistry->getBundle($entityType, $bundle);

        if ($bundleDefinition === null) {
            throw EntityNotFoundException::forId($bundle, $entityType);
        }

        $instances = $this->schemaRegistry->listFieldInstances($entityType, $bundle);
        usort(
            $instances,
            static fn(FieldInstanceDefinition $a, FieldInstanceDefinition $b): int => ($a->weight <=> $b->weight) ?: strcmp($a->fieldName, $b->fieldName),
        );

        $properties = [];
        $required = [];

        foreach ($instances as $instance) {
            $storage = $this->schemaRegistry->getFieldStorage($entityType, $instance->fieldName);

            if ($storage === null) {
                throw new EntityException(sprintf(
                    'Field storage "%s.%s" referenced by bundle "%s" was not found.',
                    $entityType,
                    $instance->fieldName,
                    $bundle,
                ));
            }

            $fieldType = $this->fieldTypeRegistry->get($storage->type);
            $itemSchema = $fieldType->jsonSchema($storage, $instance);

            if ($storage->isMultiple()) {
                $fieldSchema = [
                    'type' => 'array',
                    'items' => $itemSchema,
                ];

                if ($instance->required) {
                    $fieldSchema['minItems'] = 1;
                }

                if (!$storage->isUnlimited()) {
                    $fieldSchema['maxItems'] = $storage->cardinality;
                }
            } else {
                $fieldSchema = $itemSchema;
            }

            if ($instance->label !== '') {
                $fieldSchema['title'] = $instance->label;
            }

            if ($instance->description !== '') {
                $fieldSchema['description'] = $instance->description;
            }

            if ($instance->defaultValue !== null) {
                $fieldSchema['default'] = $instance->defaultValue;
            }

            $fieldSchema['x-phrame-weight'] = $instance->weight;

            if ($instance->isUnique()) {
                $fieldSchema['x-phrame-unique'] = true;
            }

            $properties[$instance->fieldName] = $fieldSchema;

            if ($instance->required) {
                $required[] = $instance->fieldName;
            }
        }

        $schema = [
            '$schema' => self::JSON_SCHEMA_DRAFT,
            'title' => $bundleDefinition->displayLabel(),
            'type' => 'object',
            'properties' => $properties,
            'additionalProperties' => false,
        ];

        if ($bundleDefinition->description !== '') {
            $schema['description'] = $bundleDefinition->description;
        }

        if ($bundleDefinition->labelTemplate !== null) {
            $schema['x-phrame-label-template'] = $bundleDefinition->labelTemplate;
        }

        if ($required !== []) {
            $schema['required'] = $required;
        }

        if ($this->eventDispatcher !== null) {
            $event = new BundleSchemaAlterEvent($bundleDefinition, $schema);
            $this->eventDispatcher->dispatch($event);
            $schema = $event->schema;
        }

        return $schema;
    }

    public function compileAll(): array
    {
        $compiled = [];

        foreach ($this->schemaRegistry->listBundles() as $bundle) {
            $compiled[$bundle->entityType][$bundle->id] = $this->compile($bundle->entityType, $bundle->id);
        }

        return $compiled;
    }
}
