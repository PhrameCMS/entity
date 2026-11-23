<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Schema;

use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final class InMemoryEntitySchemaRegistry implements EntitySchemaRegistryInterface
{
    /** @var array<string, EntityTypeDefinition> */
    private array $entityTypes = [];

    /** @var array<string, array<string, BundleDefinition>> */
    private array $bundles = [];

    /** @var array<string, array<string, FieldStorageDefinition>> */
    private array $storages = [];

    /** @var array<string, array<string, array<string, FieldInstanceDefinition>>> */
    private array $instances = [];

    public function saveEntityType(EntityTypeDefinition $definition): void
    {
        $this->entityTypes[$definition->id] = $definition;
    }

    public function getEntityType(string $id): ?EntityTypeDefinition
    {
        return $this->entityTypes[$id] ?? null;
    }

    public function deleteEntityType(string $id): void
    {
        unset($this->entityTypes[$id], $this->bundles[$id], $this->storages[$id], $this->instances[$id]);
    }

    public function listEntityTypes(): array
    {
        return array_values($this->entityTypes);
    }

    public function saveBundle(BundleDefinition $definition): void
    {
        $this->bundles[$definition->entityType][$definition->id] = $definition;
    }

    public function getBundle(string $entityType, string $id): ?BundleDefinition
    {
        return $this->bundles[$entityType][$id] ?? null;
    }

    public function deleteBundle(string $entityType, string $id): void
    {
        unset($this->bundles[$entityType][$id], $this->instances[$entityType][$id]);
    }

    public function listBundles(?string $entityType = null): array
    {
        if ($entityType !== null) {
            return array_values($this->bundles[$entityType] ?? []);
        }

        $all = [];
        foreach ($this->bundles as $bundles) {
            foreach ($bundles as $bundle) {
                $all[] = $bundle;
            }
        }

        return $all;
    }

    public function saveFieldStorage(FieldStorageDefinition $definition): void
    {
        $this->storages[$definition->entityType][$definition->name] = $definition;
    }

    public function getFieldStorage(string $entityType, string $name): ?FieldStorageDefinition
    {
        return $this->storages[$entityType][$name] ?? null;
    }

    public function deleteFieldStorage(string $entityType, string $name): void
    {
        unset($this->storages[$entityType][$name]);
    }

    public function listFieldStorages(?string $entityType = null): array
    {
        if ($entityType !== null) {
            return array_values($this->storages[$entityType] ?? []);
        }

        $all = [];
        foreach ($this->storages as $storages) {
            foreach ($storages as $storage) {
                $all[] = $storage;
            }
        }

        return $all;
    }

    public function saveFieldInstance(FieldInstanceDefinition $definition): void
    {
        $this->instances[$definition->entityType][$definition->bundle][$definition->fieldName] = $definition;
    }

    public function getFieldInstance(string $entityType, string $bundle, string $fieldName): ?FieldInstanceDefinition
    {
        return $this->instances[$entityType][$bundle][$fieldName] ?? null;
    }

    public function deleteFieldInstance(string $entityType, string $bundle, string $fieldName): void
    {
        unset($this->instances[$entityType][$bundle][$fieldName]);
    }

    public function listFieldInstances(string $entityType, string $bundle): array
    {
        return array_values($this->instances[$entityType][$bundle] ?? []);
    }
}
