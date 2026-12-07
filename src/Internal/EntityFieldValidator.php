<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Internal;

use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

/**
 * Applies defaults, merges update patches, validates against compiled bundle schemas and field types,
 * normalizes field payloads, and verifies entity_reference targets.
 *
 * @internal
 */
final readonly class EntityFieldValidator
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
        private FieldTypeRegistryInterface $fieldTypeRegistry,
        private BundleSchemaCompilerInterface $schemaCompiler,
        private SchemaValidatorInterface $schemaValidator,
    ) {}

    /**
     * Applies non-null field instance defaults for omitted fields on entity creation.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    public function applyDefaultValues(string $entityType, string $bundle, array $fields): array
    {
        $resolved = $fields;

        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            if (!array_key_exists($instance->fieldName, $resolved) && $instance->defaultValue !== null) {
                $resolved[$instance->fieldName] = $instance->defaultValue;
            }
        }

        return $resolved;
    }

    /**
     * Merges a partial update field patch onto existing fields, removing optional fields set to null.
     *
     * @param array<string, mixed> $existingFields
     * @param array<string, mixed> $patchFields
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    public function mergeUpdateFields(
        string $entityType,
        string $bundle,
        array $existingFields,
        array $patchFields,
    ): array {
        $instancesByName = [];
        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            $instancesByName[$instance->fieldName] = $instance;
        }

        $merged = [];
        foreach ($existingFields as $fieldName => $value) {
            if (isset($instancesByName[$fieldName])) {
                $merged[$fieldName] = $value;
            }
        }

        foreach ($patchFields as $fieldName => $value) {
            if ($value === null && isset($instancesByName[$fieldName]) && !$instancesByName[$fieldName]->required) {
                unset($merged[$fieldName]);
                continue;
            }

            $merged[$fieldName] = $value;
        }

        return $merged;
    }

    /**
     * Validates fields against the compiled bundle JSON Schema, runs per-field validation and normalization,
     * and checks entity_reference targets.
     *
     * @param array<string, mixed> $fields
     * @param callable(string): ?EntityRecord $findTargetById
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    public function validateAndNormalize(
        string $entityType,
        string $bundle,
        array $fields,
        callable $findTargetById,
    ): array {
        $compiledSchema = $this->schemaCompiler->compile($entityType, $bundle);

        try {
            $schemaResult = $this->schemaValidator->validate($fields, $compiledSchema);
        } catch (EntityException $exception) {
            throw $exception;
        } catch (CoreException $exception) {
            throw new EntityException(
                sprintf('Entity fields validation failed for "%s.%s": %s', $entityType, $bundle, $exception->getMessage()),
                previous: $exception,
            );
        }

        if (!$schemaResult->isValid()) {
            $messages = [];
            foreach ($schemaResult->errors as $error) {
                $messages[] = sprintf('%s: %s', $error->path !== '' ? $error->path : '/', $error->message);
            }

            throw new EntityException(sprintf(
                'Entity fields validation failed for "%s.%s": %s',
                $entityType,
                $bundle,
                implode('; ', $messages),
            ));
        }

        $normalized = $fields;

        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            $fieldName = $instance->fieldName;
            if (!array_key_exists($fieldName, $fields)) {
                continue;
            }

            $storage = $this->schemaRegistry->getFieldStorage($entityType, $fieldName);
            if ($storage === null) {
                throw new EntityException(sprintf(
                    'Field storage "%s.%s" referenced by bundle "%s" was not found.',
                    $entityType,
                    $fieldName,
                    $bundle,
                ));
            }

            $fieldType = $this->fieldTypeRegistry->get($storage->type);
            $rawValue = $fields[$fieldName];

            if ($storage->isMultiple()) {
                if (!is_array($rawValue) || !array_is_list($rawValue)) {
                    throw new EntityException(sprintf(
                        'Multi-value field "%s" expects a list array, got %s.',
                        $fieldName,
                        get_debug_type($rawValue),
                    ));
                }

                $normalizedItems = [];
                foreach ($rawValue as $index => $item) {
                    $this->validateFieldValue($fieldType, $item, $storage, $instance, sprintf('%s[%d]', $fieldName, $index));

                    $normalizedItem = $fieldType->normalize($item, $storage);
                    if ($storage->type === 'entity_reference') {
                        $this->validateEntityReferenceTarget($normalizedItem, $storage, $instance, $findTargetById);
                    }

                    $normalizedItems[] = $normalizedItem;
                }

                $normalized[$fieldName] = $normalizedItems;
                continue;
            }

            $this->validateFieldValue($fieldType, $rawValue, $storage, $instance, $fieldName);

            $normalizedValue = $fieldType->normalize($rawValue, $storage);
            if ($storage->type === 'entity_reference') {
                $this->validateEntityReferenceTarget($normalizedValue, $storage, $instance, $findTargetById);
            }

            $normalized[$fieldName] = $normalizedValue;
        }

        return $normalized;
    }

    /**
     * @throws EntityException
     */
    private function validateFieldValue(
        FieldTypeInterface $fieldType,
        mixed $value,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
        string $fieldLabel,
    ): void {
        try {
            $result = $fieldType->validate($value, $storage, $instance);
        } catch (EntityException $exception) {
            throw $exception;
        } catch (CoreException $exception) {
            throw new EntityException(
                sprintf('Field "%s" validation failed: %s', $fieldLabel, $exception->getMessage()),
                previous: $exception,
            );
        }

        if (!$result->isValid()) {
            $messages = [];
            foreach ($result->errors as $error) {
                $messages[] = $error->message;
            }

            throw new EntityException(sprintf(
                'Field "%s" validation failed: %s',
                $fieldLabel,
                implode('; ', $messages),
            ));
        }
    }

    /**
     * @param callable(string): ?EntityRecord $findTargetById
     *
     * @throws EntityException
     */
    private function validateEntityReferenceTarget(
        mixed $targetId,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
        callable $findTargetById,
    ): void {
        if ($targetId === null) {
            return;
        }

        if (!is_string($targetId) || trim($targetId) === '') {
            throw new EntityException(sprintf(
                'Entity reference field "%s" expects a non-empty target entity ID.',
                $instance->fieldName,
            ));
        }

        $targetEntityType = $instance->constraints['target_entity_type']
            ?? $storage->settings['target_entity_type']
            ?? null;
        $targetBundles = $instance->constraints['target_bundles']
            ?? $storage->settings['target_bundles']
            ?? null;

        $target = $findTargetById($targetId);
        if ($target === null) {
            throw new EntityException(sprintf(
                'Referenced entity "%s" for field "%s" does not exist.',
                $targetId,
                $instance->fieldName,
            ));
        }

        if (is_string($targetEntityType) && $target->entityType !== $targetEntityType) {
            throw new EntityException(sprintf(
                'Referenced entity "%s" has type "%s", expected "%s" for field "%s".',
                $targetId,
                $target->entityType,
                $targetEntityType,
                $instance->fieldName,
            ));
        }

        if (is_array($targetBundles) && !in_array($target->bundle, $targetBundles, true)) {
            $allowed = [];
            foreach ($targetBundles as $bundleName) {
                if (is_string($bundleName)) {
                    $allowed[] = $bundleName;
                }
            }

            throw new EntityException(sprintf(
                'Referenced entity "%s" has bundle "%s", expected one of [%s] for field "%s".',
                $targetId,
                $target->bundle,
                implode(', ', $allowed),
                $instance->fieldName,
            ));
        }
    }
}
