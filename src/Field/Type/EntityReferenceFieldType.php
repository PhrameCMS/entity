<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Schema\MachineNameValidator;

final readonly class EntityReferenceFieldType extends AbstractFieldType
{
    public function type(): string
    {
        return 'entity_reference';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        $targetEntityType = $this->resolveTargetEntityType($storage, $instance);
        $targetBundles = $this->resolveTargetBundles($storage, $instance);

        $schema = [
            'type' => 'string',
            'minLength' => 1,
            'x-target-entity-type' => $targetEntityType,
        ];

        if ($targetBundles !== null) {
            $schema['x-target-bundles'] = $targetBundles;
        }

        return $schema;
    }

    public function validate(
        mixed $value,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): ValidationResult {
        $schemaResult = parent::validate($value, $storage, $instance);

        if (!$schemaResult->isValid()) {
            return $schemaResult;
        }

        if (!is_string($value) || trim($value) === '') {
            return ValidationResult::invalid([
                new ValidationError(
                    path: '/' . $instance->fieldName,
                    message: 'Entity reference ID must be a non-blank string.',
                    keyword: 'minLength',
                ),
            ]);
        }

        return ValidationResult::valid();
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        if (array_key_exists('target_entity_type', $storage->settings)) {
            $this->resolveTargetEntityType($storage, null);
        }

        if (array_key_exists('target_bundles', $storage->settings)) {
            $this->resolveTargetBundles($storage, null);
        }

        if ($value === null) {
            return null;
        }

        if (!is_string($value) || trim($value) === '') {
            throw $this->invalidValueException($storage, 'a non-blank entity ID string or null', $value);
        }

        return $value;
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        return $this->normalize($value, $storage);
    }

    private function resolveTargetEntityType(
        FieldStorageDefinition $storage,
        ?FieldInstanceDefinition $instance,
    ): string {
        $targetEntityType = $this->resolveOption('target_entity_type', $storage, $instance);

        if (!is_string($targetEntityType) || !MachineNameValidator::isValid($targetEntityType)) {
            throw new EntityException(sprintf(
                'Entity reference field "%s.%s" requires a valid "target_entity_type" machine name.',
                $storage->entityType,
                $storage->name,
            ));
        }

        return $targetEntityType;
    }

    /**
     * @return list<string>|null
     */
    private function resolveTargetBundles(
        FieldStorageDefinition $storage,
        ?FieldInstanceDefinition $instance,
    ): ?array {
        $targetBundles = $this->resolveOption('target_bundles', $storage, $instance);

        if ($targetBundles === null) {
            return null;
        }

        if (!is_array($targetBundles) || $targetBundles === []) {
            throw new EntityException(sprintf(
                'Constraint "target_bundles" on entity reference field "%s.%s" must be a non-empty list of bundle machine names.',
                $storage->entityType,
                $storage->name,
            ));
        }

        $bundles = [];
        foreach ($targetBundles as $bundle) {
            if (!is_string($bundle) || !MachineNameValidator::isValid($bundle)) {
                throw new EntityException(sprintf(
                    'Invalid bundle machine name "%s" in "target_bundles" on field "%s.%s".',
                    is_string($bundle) ? $bundle : get_debug_type($bundle),
                    $storage->entityType,
                    $storage->name,
                ));
            }

            $bundles[] = $bundle;
        }

        return array_values(array_unique($bundles));
    }
}
