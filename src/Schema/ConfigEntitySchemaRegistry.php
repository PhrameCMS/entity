<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Field\Type\EmailFieldType;
use PhrameCms\Entity\Field\Type\SlugFieldType;
use PhrameCms\Entity\Field\Type\StringFieldType;
use PhrameCms\Entity\Field\Type\UrlFieldType;
use PhrameCms\Entity\Schema\Config\BundleConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\EntityTypeConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldInstanceConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldStorageConfigSchemaProvider;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class ConfigEntitySchemaRegistry implements EntitySchemaRegistryInterface
{
    public const int MAX_INDEXED_STRING_LENGTH = 255;

    /** @var list<string> */
    public const array BOUNDED_INDEXED_STRING_TYPES = [
        'string',
        'slug',
        'url',
        'email',
    ];

    /** @var list<string> */
    public const array UNIQUE_ELIGIBLE_FIELD_TYPES = [
        'slug',
        'string',
        'integer',
        'entity_reference',
        'url',
        'email',
        'color',
    ];

    private FieldTypeRegistryInterface $fieldTypeRegistry;

    public function __construct(
        private ConfigManager $configManager,
        ?FieldTypeRegistryInterface $fieldTypeRegistry = null,
        private string $actorId = 'system',
    ) {
        $this->fieldTypeRegistry = $fieldTypeRegistry ?? FieldTypeRegistry::withBuiltInTypes();
    }

    public static function isUniqueEligibleFieldType(string $fieldType): bool
    {
        return in_array($fieldType, self::UNIQUE_ELIGIBLE_FIELD_TYPES, true);
    }

    /**
     * Validates that a field storage is compatible with a per-bundle unique constraint.
     *
     * @throws SchemaConflictException
     */
    public static function assertUniqueConstraintSupported(
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): void {
        if ($storage->isMultiple()) {
            throw new SchemaConflictException(sprintf(
                'Cannot mark field instance "%s.%s.%s" as unique: field storage "%s.%s" has cardinality %d (only single-value fields with cardinality 1 support unique constraints).',
                $instance->entityType,
                $instance->bundle,
                $instance->fieldName,
                $storage->entityType,
                $storage->name,
                $storage->cardinality,
            ));
        }

        if (!self::isUniqueEligibleFieldType($storage->type)) {
            throw new SchemaConflictException(sprintf(
                'Cannot mark field instance "%s.%s.%s" as unique: field type "%s" is not eligible for unique constraints (allowed: %s).',
                $instance->entityType,
                $instance->bundle,
                $instance->fieldName,
                $storage->type,
                implode(', ', self::UNIQUE_ELIGIBLE_FIELD_TYPES),
            ));
        }
    }

    /**
     * Validates that an indexed string-mapped field storage or instance enforces a <= 255 maxLength bound
     * matching phrame_entity_field_index.value_string (VARCHAR(255)).
     *
     * @param array<string, mixed> $compiledSchema
     *
     * @throws EntityException
     */
    public static function assertIndexedStringLengthSupported(
        FieldStorageDefinition $storage,
        array $compiledSchema,
        ?FieldInstanceDefinition $instance = null,
    ): void {
        if (
            !$storage->isIndexed()
            || !in_array($storage->type, self::BOUNDED_INDEXED_STRING_TYPES, true)
        ) {
            return;
        }

        $maxLength = $compiledSchema['maxLength'] ?? null;
        if (is_int($maxLength) && $maxLength <= self::MAX_INDEXED_STRING_LENGTH) {
            return;
        }

        $target = $instance !== null
            ? sprintf('field instance "%s.%s.%s"', $instance->entityType, $instance->bundle, $instance->fieldName)
            : sprintf('field storage "%s.%s"', $storage->entityType, $storage->name);

        if (!is_int($maxLength)) {
            throw new EntityException(sprintf(
                'Indexed %s of type "%s" requires an explicit "maxLength" <= %d to fit in the VARCHAR(%d) field index.',
                $target,
                $storage->type,
                self::MAX_INDEXED_STRING_LENGTH,
                self::MAX_INDEXED_STRING_LENGTH,
            ));
        }

        throw new EntityException(sprintf(
            'Indexed %s of type "%s" has "maxLength" %d, which exceeds the maximum indexed length of %d.',
            $target,
            $storage->type,
            $maxLength,
            self::MAX_INDEXED_STRING_LENGTH,
        ));
    }

    /**
     * Returns the 4 ConfigSchemaProviderInterface implementations for all entity content-model config prefixes.
     *
     * @return list<ConfigSchemaProviderInterface>
     */
    public static function schemaProviders(): array
    {
        return [
            new EntityTypeConfigSchemaProvider(),
            new BundleConfigSchemaProvider(),
            new FieldStorageConfigSchemaProvider(),
            new FieldInstanceConfigSchemaProvider(),
        ];
    }

    public function saveEntityType(EntityTypeDefinition $definition): void
    {
        $name = self::entityTypeConfigName($definition->id);

        try {
            $this->configManager->set(
                name: $name,
                data: $definition->toArray(),
                actorId: $this->actorId,
                reason: sprintf('Save entity type "%s"', $definition->id),
            );
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to save entity type "%s": %s', $definition->id, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function getEntityType(string $id): ?EntityTypeDefinition
    {
        MachineNameValidator::assertValid($id, 'entity type');
        $name = self::entityTypeConfigName($id);

        try {
            $data = $this->configManager->get($name);
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to read entity type "%s": %s', $id, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        if ($data === null) {
            return null;
        }

        $definition = self::hydrateEntityType($name, $data);

        if ($definition->id !== $id) {
            throw new EntityException(sprintf(
                'Entity type configuration "%s" has mismatched id "%s".',
                $name,
                $definition->id,
            ));
        }

        return $definition;
    }

    public function deleteEntityType(string $id): void
    {
        MachineNameValidator::assertValid($id, 'entity type');

        $bundles = $this->listBundles($id);
        if ($bundles !== []) {
            throw new SchemaConflictException(sprintf(
                'Cannot delete entity type "%s" while bundle "%s" still exists.',
                $id,
                $bundles[0]->id,
            ));
        }

        $storages = $this->listFieldStorages($id);
        if ($storages !== []) {
            throw new SchemaConflictException(sprintf(
                'Cannot delete entity type "%s" while field storage "%s" still exists.',
                $id,
                $storages[0]->name,
            ));
        }

        try {
            $this->configManager->delete(
                name: self::entityTypeConfigName($id),
                actorId: $this->actorId,
                reason: sprintf('Delete entity type "%s"', $id),
            );
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to delete entity type "%s": %s', $id, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function listEntityTypes(): array
    {
        $entries = $this->configManager->readAll(EntityTypeConfigSchemaProvider::PREFIX);
        $definitions = [];

        foreach ($entries as $name => $data) {
            $definitions[] = self::hydrateEntityType($name, $data);
        }

        return $definitions;
    }

    public function saveBundle(BundleDefinition $definition): void
    {
        if ($this->getEntityType($definition->entityType) === null) {
            throw new SchemaConflictException(sprintf(
                'Cannot save bundle "%s.%s": parent entity type "%s" does not exist.',
                $definition->entityType,
                $definition->id,
                $definition->entityType,
            ));
        }

        $name = self::bundleConfigName($definition->entityType, $definition->id);

        try {
            $this->configManager->set(
                name: $name,
                data: $definition->toArray(),
                actorId: $this->actorId,
                reason: sprintf('Save bundle "%s.%s"', $definition->entityType, $definition->id),
            );
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to save bundle "%s.%s": %s', $definition->entityType, $definition->id, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function getBundle(string $entityType, string $id): ?BundleDefinition
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($id, 'bundle');
        $name = self::bundleConfigName($entityType, $id);

        try {
            $data = $this->configManager->get($name);
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to read bundle "%s.%s": %s', $entityType, $id, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        if ($data === null) {
            return null;
        }

        $definition = self::hydrateBundle($name, $data);

        if ($definition->entityType !== $entityType || $definition->id !== $id) {
            throw new EntityException(sprintf(
                'Bundle configuration "%s" has mismatched entityType/id ("%s.%s").',
                $name,
                $definition->entityType,
                $definition->id,
            ));
        }

        return $definition;
    }

    public function deleteBundle(string $entityType, string $id): void
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($id, 'bundle');

        $instances = $this->listFieldInstances($entityType, $id);
        if ($instances !== []) {
            throw new SchemaConflictException(sprintf(
                'Cannot delete bundle "%s.%s" while field instance "%s" is still attached.',
                $entityType,
                $id,
                $instances[0]->fieldName,
            ));
        }

        try {
            $this->configManager->delete(
                name: self::bundleConfigName($entityType, $id),
                actorId: $this->actorId,
                reason: sprintf('Delete bundle "%s.%s"', $entityType, $id),
            );
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to delete bundle "%s.%s": %s', $entityType, $id, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function listBundles(?string $entityType = null): array
    {
        if ($entityType !== null) {
            MachineNameValidator::assertValid($entityType, 'entity type');
            $prefix = BundleConfigSchemaProvider::PREFIX . $entityType . '.';
        } else {
            $prefix = BundleConfigSchemaProvider::PREFIX;
        }

        $entries = $this->configManager->readAll($prefix);
        $definitions = [];

        foreach ($entries as $name => $data) {
            $definitions[] = self::hydrateBundle($name, $data);
        }

        return $definitions;
    }

    public function saveFieldStorage(FieldStorageDefinition $definition): void
    {
        if ($this->getEntityType($definition->entityType) === null) {
            throw new SchemaConflictException(sprintf(
                'Cannot save field storage "%s.%s": parent entity type "%s" does not exist.',
                $definition->entityType,
                $definition->name,
                $definition->entityType,
            ));
        }

        if (!$this->fieldTypeRegistry->has($definition->type)) {
            throw UnknownFieldTypeException::forType($definition->type, availableTypes: array_keys($this->fieldTypeRegistry->all()));
        }

        $existing = $this->getFieldStorage($definition->entityType, $definition->name);
        if ($existing !== null && $existing->type !== $definition->type) {
            $attachedBundles = $this->findAttachedBundleNames($definition->entityType, $definition->name);
            if ($attachedBundles !== []) {
                throw new SchemaConflictException(sprintf(
                    'Cannot change field storage "%s.%s" type from "%s" to "%s" while attached to bundles (%s).',
                    $definition->entityType,
                    $definition->name,
                    $existing->type,
                    $definition->type,
                    implode(', ', $attachedBundles),
                ));
            }
        }

        if ($existing !== null && ($definition->isMultiple() || !self::isUniqueEligibleFieldType($definition->type))) {
            $uniqueBundles = $this->findUniqueAttachedBundleNames($definition->entityType, $definition->name);
            if ($uniqueBundles !== []) {
                throw new SchemaConflictException(sprintf(
                    'Cannot update field storage "%s.%s" to type "%s" with cardinality %d while unique field instance(s) are attached to bundles (%s).',
                    $definition->entityType,
                    $definition->name,
                    $definition->type,
                    $definition->cardinality,
                    implode(', ', $uniqueBundles),
                ));
            }
        }

        $fieldType = $this->fieldTypeRegistry->get($definition->type);
        self::validateStorageSettings($fieldType, $definition);

        if ($existing !== null && $definition->isIndexed()) {
            foreach ($this->findAttachedInstances($definition->entityType, $definition->name) as $attachedInstance) {
                $instanceSchema = $fieldType->jsonSchema($definition, $attachedInstance);
                self::assertIndexedStringLengthSupported($definition, $instanceSchema, $attachedInstance);
            }
        }

        $configName = self::fieldStorageConfigName($definition->entityType, $definition->name);

        try {
            $this->configManager->set(
                name: $configName,
                data: $definition->toArray(),
                actorId: $this->actorId,
                reason: sprintf('Save field storage "%s.%s"', $definition->entityType, $definition->name),
            );
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to save field storage "%s.%s": %s', $definition->entityType, $definition->name, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function getFieldStorage(string $entityType, string $name): ?FieldStorageDefinition
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($name, 'field name');
        $configName = self::fieldStorageConfigName($entityType, $name);

        try {
            $data = $this->configManager->get($configName);
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to read field storage "%s.%s": %s', $entityType, $name, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        if ($data === null) {
            return null;
        }

        $definition = self::hydrateFieldStorage($configName, $data);

        if ($definition->entityType !== $entityType || $definition->name !== $name) {
            throw new EntityException(sprintf(
                'Field storage configuration "%s" has mismatched entityType/name ("%s.%s").',
                $configName,
                $definition->entityType,
                $definition->name,
            ));
        }

        return $definition;
    }

    public function deleteFieldStorage(string $entityType, string $name): void
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($name, 'field name');

        $attachedBundles = $this->findAttachedBundleNames($entityType, $name);
        if ($attachedBundles !== []) {
            throw new SchemaConflictException(sprintf(
                'Cannot delete field storage "%s.%s": still attached to bundle(s) %s.',
                $entityType,
                $name,
                implode(', ', $attachedBundles),
            ));
        }

        try {
            $this->configManager->delete(
                name: self::fieldStorageConfigName($entityType, $name),
                actorId: $this->actorId,
                reason: sprintf('Delete field storage "%s.%s"', $entityType, $name),
            );
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to delete field storage "%s.%s": %s', $entityType, $name, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function listFieldStorages(?string $entityType = null): array
    {
        if ($entityType !== null) {
            MachineNameValidator::assertValid($entityType, 'entity type');
            $prefix = FieldStorageConfigSchemaProvider::PREFIX . $entityType . '.';
        } else {
            $prefix = FieldStorageConfigSchemaProvider::PREFIX;
        }

        $entries = $this->configManager->readAll($prefix);
        $definitions = [];

        foreach ($entries as $name => $data) {
            $definitions[] = self::hydrateFieldStorage($name, $data);
        }

        return $definitions;
    }

    public function saveFieldInstance(FieldInstanceDefinition $definition): void
    {
        if ($this->getBundle($definition->entityType, $definition->bundle) === null) {
            throw new SchemaConflictException(sprintf(
                'Cannot attach field instance "%s.%s.%s": bundle "%s.%s" does not exist.',
                $definition->entityType,
                $definition->bundle,
                $definition->fieldName,
                $definition->entityType,
                $definition->bundle,
            ));
        }

        $storage = $this->getFieldStorage($definition->entityType, $definition->fieldName);
        if ($storage === null) {
            throw new SchemaConflictException(sprintf(
                'Cannot attach field instance "%s.%s.%s": field storage "%s.%s" does not exist.',
                $definition->entityType,
                $definition->bundle,
                $definition->fieldName,
                $definition->entityType,
                $definition->fieldName,
            ));
        }

        if ($definition->isUnique()) {
            self::assertUniqueConstraintSupported($storage, $definition);
        }

        $compiledSchema = $this->fieldTypeRegistry->get($storage->type)->jsonSchema($storage, $definition);
        self::assertIndexedStringLengthSupported($storage, $compiledSchema, $definition);

        $configName = self::fieldInstanceConfigName($definition->entityType, $definition->bundle, $definition->fieldName);

        try {
            $this->configManager->set(
                name: $configName,
                data: $definition->toArray(),
                actorId: $this->actorId,
                reason: sprintf(
                    'Save field instance "%s.%s.%s"',
                    $definition->entityType,
                    $definition->bundle,
                    $definition->fieldName,
                ),
            );
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf(
                    'Failed to save field instance "%s.%s.%s": %s',
                    $definition->entityType,
                    $definition->bundle,
                    $definition->fieldName,
                    $e->getMessage(),
                ),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function getFieldInstance(string $entityType, string $bundle, string $fieldName): ?FieldInstanceDefinition
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');
        $configName = self::fieldInstanceConfigName($entityType, $bundle, $fieldName);

        try {
            $data = $this->configManager->get($configName);
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf(
                    'Failed to read field instance "%s.%s.%s": %s',
                    $entityType,
                    $bundle,
                    $fieldName,
                    $e->getMessage(),
                ),
                (int) $e->getCode(),
                $e,
            );
        }

        if ($data === null) {
            return null;
        }

        $definition = self::hydrateFieldInstance($configName, $data);

        if (
            $definition->entityType !== $entityType
            || $definition->bundle !== $bundle
            || $definition->fieldName !== $fieldName
        ) {
            throw new EntityException(sprintf(
                'Field instance configuration "%s" has mismatched identifiers ("%s.%s.%s").',
                $configName,
                $definition->entityType,
                $definition->bundle,
                $definition->fieldName,
            ));
        }

        return $definition;
    }

    public function deleteFieldInstance(string $entityType, string $bundle, string $fieldName): void
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');

        try {
            $this->configManager->delete(
                name: self::fieldInstanceConfigName($entityType, $bundle, $fieldName),
                actorId: $this->actorId,
                reason: sprintf('Delete field instance "%s.%s.%s"', $entityType, $bundle, $fieldName),
            );
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf(
                    'Failed to delete field instance "%s.%s.%s": %s',
                    $entityType,
                    $bundle,
                    $fieldName,
                    $e->getMessage(),
                ),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function listFieldInstances(string $entityType, string $bundle): array
    {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');

        $prefix = FieldInstanceConfigSchemaProvider::PREFIX . $entityType . '.' . $bundle . '.';
        $entries = $this->configManager->readAll($prefix);
        $definitions = [];

        foreach ($entries as $name => $data) {
            $definitions[] = self::hydrateFieldInstance($name, $data);
        }

        usort(
            $definitions,
            static fn(FieldInstanceDefinition $a, FieldInstanceDefinition $b): int => ($a->weight <=> $b->weight) ?: strcmp($a->fieldName, $b->fieldName),
        );

        return $definitions;
    }

    /**
     * Atomically validates and applies an additive batch of entity types, bundles,
     * field storages, and field instances in a single ConfigManager::import() batch.
     *
     * @param list<EntityTypeDefinition>    $entityTypes
     * @param list<BundleDefinition>        $bundles
     * @param list<FieldStorageDefinition>  $fieldStorages
     * @param list<FieldInstanceDefinition> $fieldInstances
     *
     * @throws EntityException
     * @throws SchemaConflictException
     * @throws UnknownFieldTypeException
     */
    public function applySchemaBatch(
        array $entityTypes = [],
        array $bundles = [],
        array $fieldStorages = [],
        array $fieldInstances = [],
        ?string $actorId = null,
        bool $dryRun = false,
    ): SchemaApplyResult {
        /** @var array<string, EntityTypeDefinition> $incomingEntityTypes */
        $incomingEntityTypes = [];
        foreach ($entityTypes as $entityType) {
            if (isset($incomingEntityTypes[$entityType->id])) {
                throw new SchemaConflictException(sprintf(
                    'Duplicate entity type "%s" in schema.apply batch.',
                    $entityType->id,
                ));
            }
            $incomingEntityTypes[$entityType->id] = $entityType;
        }

        /** @var array<string, BundleDefinition> $incomingBundles */
        $incomingBundles = [];
        foreach ($bundles as $bundle) {
            $bundleKey = $bundle->entityType . '.' . $bundle->id;
            if (isset($incomingBundles[$bundleKey])) {
                throw new SchemaConflictException(sprintf(
                    'Duplicate bundle "%s" in schema.apply batch.',
                    $bundleKey,
                ));
            }
            $incomingBundles[$bundleKey] = $bundle;
        }

        /** @var array<string, FieldStorageDefinition> $incomingStorages */
        $incomingStorages = [];
        foreach ($fieldStorages as $storage) {
            $storageKey = $storage->entityType . '.' . $storage->name;
            if (isset($incomingStorages[$storageKey])) {
                throw new SchemaConflictException(sprintf(
                    'Duplicate field storage "%s" in schema.apply batch.',
                    $storageKey,
                ));
            }
            $incomingStorages[$storageKey] = $storage;
        }

        /** @var array<string, FieldInstanceDefinition> $incomingInstances */
        $incomingInstances = [];
        foreach ($fieldInstances as $instance) {
            $instanceKey = $instance->entityType . '.' . $instance->bundle . '.' . $instance->fieldName;
            if (isset($incomingInstances[$instanceKey])) {
                throw new SchemaConflictException(sprintf(
                    'Duplicate field instance "%s" in schema.apply batch.',
                    $instanceKey,
                ));
            }
            $incomingInstances[$instanceKey] = $instance;
        }

        /** @var array<string, EntityTypeDefinition> $existingEntityTypes */
        $existingEntityTypes = [];
        foreach ($this->listEntityTypes() as $existingType) {
            $existingEntityTypes[$existingType->id] = $existingType;
        }

        /** @var array<string, BundleDefinition> $existingBundles */
        $existingBundles = [];
        foreach ($this->listBundles() as $existingBundle) {
            $existingBundles[$existingBundle->entityType . '.' . $existingBundle->id] = $existingBundle;
        }

        /** @var array<string, FieldStorageDefinition> $existingStorages */
        $existingStorages = [];
        foreach ($this->listFieldStorages() as $existingStorage) {
            $existingStorages[$existingStorage->entityType . '.' . $existingStorage->name] = $existingStorage;
        }

        /** @var array<string, FieldInstanceDefinition> $existingInstances */
        $existingInstances = [];
        foreach ($this->configManager->readAll(FieldInstanceConfigSchemaProvider::PREFIX) as $configName => $data) {
            $existingInstance = self::hydrateFieldInstance($configName, $data);
            $existingInstances[$existingInstance->entityType . '.' . $existingInstance->bundle . '.' . $existingInstance->fieldName] = $existingInstance;
        }

        $mergedEntityTypes = array_merge($existingEntityTypes, $incomingEntityTypes);
        $mergedBundles = array_merge($existingBundles, $incomingBundles);
        $mergedStorages = array_merge($existingStorages, $incomingStorages);

        foreach ($incomingBundles as $bundle) {
            if (!isset($mergedEntityTypes[$bundle->entityType])) {
                throw new SchemaConflictException(sprintf(
                    'Cannot save bundle "%s.%s": parent entity type "%s" does not exist.',
                    $bundle->entityType,
                    $bundle->id,
                    $bundle->entityType,
                ));
            }
        }

        foreach ($incomingStorages as $storageKey => $storage) {
            if (!isset($mergedEntityTypes[$storage->entityType])) {
                throw new SchemaConflictException(sprintf(
                    'Cannot save field storage "%s.%s": parent entity type "%s" does not exist.',
                    $storage->entityType,
                    $storage->name,
                    $storage->entityType,
                ));
            }

            if (!$this->fieldTypeRegistry->has($storage->type)) {
                throw UnknownFieldTypeException::forType(
                    $storage->type,
                    availableTypes: array_keys($this->fieldTypeRegistry->all()),
                );
            }

            $existingStorage = $existingStorages[$storageKey] ?? null;
            if ($existingStorage !== null && $existingStorage->type !== $storage->type) {
                $attachedBundles = self::attachedBundlesForStorage($existingInstances, $storage->entityType, $storage->name);
                if ($attachedBundles !== []) {
                    throw new SchemaConflictException(sprintf(
                        'Cannot change field storage "%s.%s" type from "%s" to "%s" while attached to bundles (%s).',
                        $storage->entityType,
                        $storage->name,
                        $existingStorage->type,
                        $storage->type,
                        implode(', ', $attachedBundles),
                    ));
                }
            }

            $fieldType = $this->fieldTypeRegistry->get($storage->type);
            self::validateStorageSettings($fieldType, $storage);

            foreach ($existingInstances as $instanceKey => $existingInstance) {
                if (
                    isset($incomingInstances[$instanceKey])
                    || $existingInstance->entityType !== $storage->entityType
                    || $existingInstance->fieldName !== $storage->name
                ) {
                    continue;
                }

                if ($existingInstance->isUnique()) {
                    self::assertUniqueConstraintSupported($storage, $existingInstance);
                }

                $instanceSchema = $fieldType->jsonSchema($storage, $existingInstance);
                self::assertIndexedStringLengthSupported($storage, $instanceSchema, $existingInstance);
            }
        }

        foreach ($incomingInstances as $instance) {
            $bundleKey = $instance->entityType . '.' . $instance->bundle;
            if (!isset($mergedBundles[$bundleKey])) {
                throw new SchemaConflictException(sprintf(
                    'Cannot attach field instance "%s.%s.%s": bundle "%s.%s" does not exist.',
                    $instance->entityType,
                    $instance->bundle,
                    $instance->fieldName,
                    $instance->entityType,
                    $instance->bundle,
                ));
            }

            $storageKey = $instance->entityType . '.' . $instance->fieldName;
            $storage = $mergedStorages[$storageKey] ?? null;
            if ($storage === null) {
                throw new SchemaConflictException(sprintf(
                    'Cannot attach field instance "%s.%s.%s": field storage "%s.%s" does not exist.',
                    $instance->entityType,
                    $instance->bundle,
                    $instance->fieldName,
                    $instance->entityType,
                    $instance->fieldName,
                ));
            }

            if ($instance->isUnique()) {
                self::assertUniqueConstraintSupported($storage, $instance);
            }

            $instanceSchema = $this->fieldTypeRegistry->get($storage->type)->jsonSchema($storage, $instance);
            self::assertIndexedStringLengthSupported($storage, $instanceSchema, $instance);
        }

        /** @var array<string, array<string, mixed>> $configs */
        $configs = [];

        foreach ($incomingEntityTypes as $entityType) {
            $configs[self::entityTypeConfigName($entityType->id)] = $entityType->toArray();
        }

        foreach ($incomingBundles as $bundle) {
            $configs[self::bundleConfigName($bundle->entityType, $bundle->id)] = $bundle->toArray();
        }

        foreach ($incomingStorages as $storage) {
            $configs[self::fieldStorageConfigName($storage->entityType, $storage->name)] = $storage->toArray();
        }

        foreach ($incomingInstances as $instance) {
            $configs[self::fieldInstanceConfigName($instance->entityType, $instance->bundle, $instance->fieldName)] = $instance->toArray();
        }

        try {
            $mutation = $this->configManager->import(
                configs: $configs,
                actorId: $actorId ?? $this->actorId,
                dryRun: $dryRun,
                deleteMissing: false,
                reason: 'schema.apply',
            );
        } catch (ConfigException $e) {
            throw new EntityException(
                sprintf('Failed to apply schema batch: %s', $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        $created = [];
        $changedNames = [];
        foreach ($mutation->diff->created as $change) {
            $created[] = $change->name;
            $changedNames[$change->name] = true;
        }

        $updated = [];
        foreach ($mutation->diff->updated as $change) {
            $updated[] = $change->name;
            $changedNames[$change->name] = true;
        }

        $unchanged = [];
        foreach (array_keys($configs) as $configName) {
            if (!isset($changedNames[$configName])) {
                $unchanged[] = $configName;
            }
        }

        sort($unchanged, SORT_STRING);

        return new SchemaApplyResult(
            mutation: $mutation,
            entityTypeCount: count($incomingEntityTypes),
            bundleCount: count($incomingBundles),
            fieldStorageCount: count($incomingStorages),
            fieldInstanceCount: count($incomingInstances),
            created: $created,
            updated: $updated,
            unchanged: $unchanged,
        );
    }

    /**
     * @throws EntityException
     */
    private static function validateStorageSettings(FieldTypeInterface $fieldType, FieldStorageDefinition $storage): void
    {
        if (
            $fieldType instanceof StringFieldType
            || $fieldType instanceof SlugFieldType
            || $fieldType instanceof UrlFieldType
            || $fieldType instanceof EmailFieldType
        ) {
            $compiledSchema = $fieldType->jsonSchema(
                $storage,
                new FieldInstanceDefinition($storage->entityType, 'validation', $storage->name, $storage->name),
            );
            self::assertIndexedStringLengthSupported($storage, $compiledSchema);
        }
    }

    /**
     * @param array<string, FieldInstanceDefinition> $instances
     *
     * @return list<string>
     */
    private static function attachedBundlesForStorage(array $instances, string $entityType, string $fieldName): array
    {
        $bundles = [];

        foreach ($instances as $instance) {
            if ($instance->entityType === $entityType && $instance->fieldName === $fieldName) {
                $bundles[] = $instance->bundle;
            }
        }

        sort($bundles, SORT_STRING);

        return $bundles;
    }

    /**
     * @return list<string>
     *
     * @throws EntityException
     */
    private function findAttachedBundleNames(string $entityType, string $fieldName): array
    {
        $prefix = FieldInstanceConfigSchemaProvider::PREFIX . $entityType . '.';
        $entries = $this->configManager->readAll($prefix);
        $bundles = [];

        foreach ($entries as $configName => $data) {
            $instance = self::hydrateFieldInstance($configName, $data);
            if ($instance->entityType === $entityType && $instance->fieldName === $fieldName) {
                $bundles[] = $instance->bundle;
            }
        }

        sort($bundles, SORT_STRING);

        return array_values(array_unique($bundles));
    }

    /**
     * @return list<FieldInstanceDefinition>
     *
     * @throws EntityException
     */
    private function findAttachedInstances(string $entityType, string $fieldName): array
    {
        $prefix = FieldInstanceConfigSchemaProvider::PREFIX . $entityType . '.';
        $entries = $this->configManager->readAll($prefix);
        $instances = [];

        foreach ($entries as $configName => $data) {
            $instance = self::hydrateFieldInstance($configName, $data);
            if ($instance->entityType === $entityType && $instance->fieldName === $fieldName) {
                $instances[] = $instance;
            }
        }

        usort(
            $instances,
            static fn(FieldInstanceDefinition $a, FieldInstanceDefinition $b): int => strcmp($a->bundle, $b->bundle),
        );

        return $instances;
    }

    /**
     * @return list<string>
     *
     * @throws EntityException
     */
    private function findUniqueAttachedBundleNames(string $entityType, string $fieldName): array
    {
        $prefix = FieldInstanceConfigSchemaProvider::PREFIX . $entityType . '.';
        $entries = $this->configManager->readAll($prefix);
        $bundles = [];

        foreach ($entries as $configName => $data) {
            $instance = self::hydrateFieldInstance($configName, $data);
            if ($instance->entityType === $entityType && $instance->fieldName === $fieldName && $instance->isUnique()) {
                $bundles[] = $instance->bundle;
            }
        }

        sort($bundles, SORT_STRING);

        return array_values(array_unique($bundles));
    }

    private static function entityTypeConfigName(string $id): string
    {
        return EntityTypeConfigSchemaProvider::PREFIX . $id;
    }

    private static function bundleConfigName(string $entityType, string $id): string
    {
        return BundleConfigSchemaProvider::PREFIX . $entityType . '.' . $id;
    }

    private static function fieldStorageConfigName(string $entityType, string $name): string
    {
        return FieldStorageConfigSchemaProvider::PREFIX . $entityType . '.' . $name;
    }

    private static function fieldInstanceConfigName(string $entityType, string $bundle, string $fieldName): string
    {
        return FieldInstanceConfigSchemaProvider::PREFIX . $entityType . '.' . $bundle . '.' . $fieldName;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws EntityException
     */
    private static function hydrateEntityType(string $configName, array $data): EntityTypeDefinition
    {
        $id = self::requireString($data, 'id', $configName);
        $label = self::requireString($data, 'label', $configName);
        $description = self::optionalString($data, 'description', '', $configName);
        $revisionable = self::optionalBool($data, 'revisionable', true, $configName);
        $translatable = self::optionalBool($data, 'translatable', false, $configName);

        return new EntityTypeDefinition(
            id: $id,
            label: $label,
            description: $description,
            revisionable: $revisionable,
            translatable: $translatable,
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws EntityException
     */
    private static function hydrateBundle(string $configName, array $data): BundleDefinition
    {
        $entityType = self::requireString($data, 'entityType', $configName);
        $id = self::requireString($data, 'id', $configName);
        $label = self::requireString($data, 'label', $configName);
        $description = self::optionalString($data, 'description', '', $configName);
        $defaultStateRaw = self::optionalString($data, 'defaultState', WorkflowState::Draft->value, $configName);
        $labelTemplate = self::optionalNullableString($data, 'labelTemplate', $configName);

        $defaultState = WorkflowState::tryFrom($defaultStateRaw);
        if ($defaultState === null) {
            throw new EntityException(sprintf(
                'Configuration "%s" has invalid defaultState "%s".',
                $configName,
                $defaultStateRaw,
            ));
        }

        return new BundleDefinition(
            entityType: $entityType,
            id: $id,
            label: $label,
            description: $description,
            defaultState: $defaultState,
            labelTemplate: $labelTemplate,
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws EntityException
     */
    private static function hydrateFieldStorage(string $configName, array $data): FieldStorageDefinition
    {
        $entityType = self::requireString($data, 'entityType', $configName);
        $name = self::requireString($data, 'name', $configName);
        $type = self::requireString($data, 'type', $configName);
        $cardinality = self::optionalInt($data, 'cardinality', 1, $configName);
        $settings = self::optionalStringKeyedMap($data, 'settings', $configName);

        return new FieldStorageDefinition(
            entityType: $entityType,
            name: $name,
            type: $type,
            cardinality: $cardinality,
            settings: $settings,
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws EntityException
     */
    private static function hydrateFieldInstance(string $configName, array $data): FieldInstanceDefinition
    {
        $entityType = self::requireString($data, 'entityType', $configName);
        $bundle = self::requireString($data, 'bundle', $configName);
        $fieldName = self::requireString($data, 'fieldName', $configName);
        $label = self::requireString($data, 'label', $configName);
        $description = self::optionalString($data, 'description', '', $configName);
        $required = self::optionalBool($data, 'required', false, $configName);
        $defaultValue = $data['defaultValue'] ?? null;
        $constraints = self::optionalStringKeyedMap($data, 'constraints', $configName);
        $apiVisible = self::optionalBool($data, 'apiVisible', true, $configName);
        $weight = self::optionalInt($data, 'weight', 0, $configName);

        return new FieldInstanceDefinition(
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
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws EntityException
     */
    private static function requireString(array $data, string $key, string $configName): string
    {
        if (!array_key_exists($key, $data) || !is_string($data[$key])) {
            throw new EntityException(sprintf(
                'Configuration "%s" requires string property "%s".',
                $configName,
                $key,
            ));
        }

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws EntityException
     */
    private static function optionalString(array $data, string $key, string $default, string $configName): string
    {
        if (!array_key_exists($key, $data)) {
            return $default;
        }

        if (!is_string($data[$key])) {
            throw new EntityException(sprintf(
                'Configuration "%s" property "%s" must be a string.',
                $configName,
                $key,
            ));
        }

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws EntityException
     */
    private static function optionalNullableString(array $data, string $key, string $configName): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        if (!is_string($data[$key])) {
            throw new EntityException(sprintf(
                'Configuration "%s" property "%s" must be a string or null.',
                $configName,
                $key,
            ));
        }

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws EntityException
     */
    private static function optionalBool(array $data, string $key, bool $default, string $configName): bool
    {
        if (!array_key_exists($key, $data)) {
            return $default;
        }

        if (!is_bool($data[$key])) {
            throw new EntityException(sprintf(
                'Configuration "%s" property "%s" must be a boolean.',
                $configName,
                $key,
            ));
        }

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws EntityException
     */
    private static function optionalInt(array $data, string $key, int $default, string $configName): int
    {
        if (!array_key_exists($key, $data)) {
            return $default;
        }

        if (!is_int($data[$key])) {
            throw new EntityException(sprintf(
                'Configuration "%s" property "%s" must be an integer.',
                $configName,
                $key,
            ));
        }

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    private static function optionalStringKeyedMap(array $data, string $key, string $configName): array
    {
        if (!array_key_exists($key, $data)) {
            return [];
        }

        $raw = $data[$key];
        if (!is_array($raw)) {
            throw new EntityException(sprintf(
                'Configuration "%s" property "%s" must be an object/map.',
                $configName,
                $key,
            ));
        }

        $normalized = [];
        foreach ($raw as $k => $v) {
            $normalized[(string) $k] = $v;
        }

        return $normalized;
    }
}
