<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Internal;

use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Field\Type\EntityReferenceFieldType;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

/**
 * Validates field storage settings against any built-in or custom FieldTypeInterface
 * without modifying the public FieldTypeInterface contract.
 *
 * @internal
 */
final class FieldStorageSettingsValidator
{
    /**
     * @throws EntityException
     */
    public static function validate(FieldTypeInterface $fieldType, FieldStorageDefinition $storage): void
    {
        $validationConstraints = [];
        if (
            $fieldType instanceof EntityReferenceFieldType
            && !array_key_exists('target_entity_type', $storage->settings)
        ) {
            // target_entity_type may be configured at the FieldInstanceDefinition level.
            $validationConstraints['target_entity_type'] = 'validation';
        }

        $compiledSchema = $fieldType->jsonSchema(
            $storage,
            new FieldInstanceDefinition(
                entityType: $storage->entityType,
                bundle: 'validation',
                fieldName: $storage->name,
                label: $storage->name,
                constraints: $validationConstraints,
            ),
        );

        ConfigEntitySchemaRegistry::assertIndexedStringLengthSupported($storage, $compiledSchema);
    }
}
