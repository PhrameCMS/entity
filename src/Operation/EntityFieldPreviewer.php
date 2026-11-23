<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use JsonException;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Schema\MachineNameValidator;

/**
 * Validates, normalizes, and denormalizes entity field payloads for dry-run previews without mutating storage.
 *
 * @internal
 */
final readonly class EntityFieldPreviewer
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
        private FieldTypeRegistryInterface $fieldTypeRegistry,
        private BundleSchemaCompilerInterface $schemaCompiler,
        private SchemaValidatorInterface $schemaValidator,
        private EntityRepositoryInterface $repository,
    ) {}

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    public function previewCreateFields(string $entityType, string $bundle, array $fields): array
    {
        $resolved = $fields;
        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            if (!array_key_exists($instance->fieldName, $resolved) && $instance->defaultValue !== null) {
                $resolved[$instance->fieldName] = $instance->defaultValue;
            }
        }

        $normalized = $this->validateAndNormalize($entityType, $bundle, $resolved);

        return $this->roundTripAndDenormalize($entityType, $normalized);
    }

    /**
     * @param array<string, mixed> $existingFields
     * @param array<string, mixed> $patchFields
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    public function previewUpdateFields(
        string $entityType,
        string $bundle,
        array $existingFields,
        array $patchFields,
    ): array {
        $instancesByName = [];
        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            $instancesByName[$instance->fieldName] = $instance;
        }

        $merged = $existingFields;
        foreach ($patchFields as $fieldName => $value) {
            if ($value === null && isset($instancesByName[$fieldName]) && !$instancesByName[$fieldName]->required) {
                unset($merged[$fieldName]);
                continue;
            }

            $merged[$fieldName] = $value;
        }

        $normalized = $this->validateAndNormalize($entityType, $bundle, $merged);

        return $this->roundTripAndDenormalize($entityType, $normalized);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    private function validateAndNormalize(string $entityType, string $bundle, array $fields): array
    {
        $compiledSchema = $this->schemaCompiler->compile($entityType, $bundle);
        $schemaResult = $this->schemaValidator->validate($fields, $compiledSchema);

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
                    $itemResult = $fieldType->validate($item, $storage, $instance);
                    if (!$itemResult->isValid()) {
                        $itemMessages = [];
                        foreach ($itemResult->errors as $error) {
                            $itemMessages[] = $error->message;
                        }

                        throw new EntityException(sprintf(
                            'Field "%s[%d]" validation failed: %s',
                            $fieldName,
                            $index,
                            implode('; ', $itemMessages),
                        ));
                    }

                    $normalizedItem = $fieldType->normalize($item, $storage);
                    if ($storage->type === 'entity_reference') {
                        $this->validateEntityReferenceTarget($normalizedItem, $storage, $instance);
                    }

                    $normalizedItems[] = $normalizedItem;
                }

                $normalized[$fieldName] = $normalizedItems;
                continue;
            }

            $fieldResult = $fieldType->validate($rawValue, $storage, $instance);
            if (!$fieldResult->isValid()) {
                $fieldMessages = [];
                foreach ($fieldResult->errors as $error) {
                    $fieldMessages[] = $error->message;
                }

                throw new EntityException(sprintf(
                    'Field "%s" validation failed: %s',
                    $fieldName,
                    implode('; ', $fieldMessages),
                ));
            }

            $normalizedValue = $fieldType->normalize($rawValue, $storage);
            if ($storage->type === 'entity_reference') {
                $this->validateEntityReferenceTarget($normalizedValue, $storage, $instance);
            }

            $normalized[$fieldName] = $normalizedValue;
        }

        return $normalized;
    }

    /**
     * @throws EntityException
     */
    private function validateEntityReferenceTarget(
        mixed $targetId,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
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

        $target = $this->repository->findById($targetId);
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

    /**
     * @param array<string, mixed> $normalized
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    private function roundTripAndDenormalize(string $entityType, array $normalized): array
    {
        $payload = $normalized === [] ? (object) [] : $normalized;

        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new EntityException(
                sprintf('Failed to serialize entity fields: %s', $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        if (!is_array($decoded)) {
            throw new EntityException('Decoded entity fields must be an object/array.');
        }

        $fields = [];
        foreach ($decoded as $fieldName => $rawValue) {
            $key = (string) $fieldName;
            $storage = MachineNameValidator::isValid($key)
                ? $this->schemaRegistry->getFieldStorage($entityType, $key)
                : null;

            if ($storage === null || !$this->fieldTypeRegistry->has($storage->type)) {
                $fields[$key] = $rawValue;
                continue;
            }

            $fieldType = $this->fieldTypeRegistry->get($storage->type);

            if ($storage->isMultiple() && is_array($rawValue)) {
                $items = [];
                foreach ($rawValue as $item) {
                    $items[] = $fieldType->denormalize($item, $storage);
                }
                $fields[$key] = $items;
                continue;
            }

            $fields[$key] = $fieldType->denormalize($rawValue, $storage);
        }

        return $fields;
    }
}
