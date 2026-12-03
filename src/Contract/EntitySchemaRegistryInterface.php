<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Contract;

use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

interface EntitySchemaRegistryInterface
{
    public function saveEntityType(EntityTypeDefinition $definition): void;

    /**
     * @throws EntityException
     */
    public function getEntityType(string $id): ?EntityTypeDefinition;

    /**
     * @throws EntityException|SchemaConflictException
     */
    public function deleteEntityType(string $id): void;

    /**
     * @return list<EntityTypeDefinition>
     */
    public function listEntityTypes(): array;

    /**
     * @throws SchemaConflictException If the parent entity type does not exist
     */
    public function saveBundle(BundleDefinition $definition): void;

    /**
     * @throws EntityException
     */
    public function getBundle(string $entityType, string $id): ?BundleDefinition;

    /**
     * @throws EntityException|SchemaConflictException
     */
    public function deleteBundle(string $entityType, string $id): void;

    /**
     * @return list<BundleDefinition>
     *
     * @throws EntityException
     */
    public function listBundles(?string $entityType = null): array;

    /**
     * @throws SchemaConflictException|UnknownFieldTypeException
     */
    public function saveFieldStorage(FieldStorageDefinition $definition): void;

    /**
     * @throws EntityException
     */
    public function getFieldStorage(string $entityType, string $name): ?FieldStorageDefinition;

    /**
     * @throws EntityException|SchemaConflictException If the field storage is still attached to a bundle
     */
    public function deleteFieldStorage(string $entityType, string $name): void;

    /**
     * @return list<FieldStorageDefinition>
     *
     * @throws EntityException
     */
    public function listFieldStorages(?string $entityType = null): array;

    /**
     * @throws SchemaConflictException If the bundle or field storage does not exist
     */
    public function saveFieldInstance(FieldInstanceDefinition $definition): void;

    /**
     * @throws EntityException
     */
    public function getFieldInstance(string $entityType, string $bundle, string $fieldName): ?FieldInstanceDefinition;

    /**
     * @throws EntityException
     */
    public function deleteFieldInstance(string $entityType, string $bundle, string $fieldName): void;

    /**
     * Returns attached field instances for the bundle, ordered by (weight ASC, fieldName ASC).
     *
     * @return list<FieldInstanceDefinition>
     *
     * @throws EntityException
     */
    public function listFieldInstances(string $entityType, string $bundle): array;
}
