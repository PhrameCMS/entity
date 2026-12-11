<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Contract;

use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;

/**
 * Synchronizes secondary entity index tables (entity_references, entity_unique_values,
 * and entity_field_index) when field instances are detached or unique constraints are toggled.
 */
interface EntitySecondaryIndexSynchronizerInterface
{
    /**
     * Purges all secondary index rows (references, unique values, and field index entries)
     * belonging to entities of (entity_type, bundle) for the specified field_name.
     *
     * Historical entity revisions and persisted entity JSON payloads are never mutated.
     *
     * @throws EntityException
     */
    public function purgeFieldInstance(string $entityType, string $bundle, string $fieldName): void;

    /**
     * Scans existing entities of (entity_type, bundle) and verifies no duplicate non-null values
     * exist for field_name before enabling constraints.unique = true.
     *
     * Read-only and safe to invoke during dry-run validation.
     *
     * @throws EntityException|SchemaConflictException
     */
    public function assertNoUniqueDuplicates(string $entityType, string $bundle, string $fieldName): void;

    /**
     * Rebuilds (backfills) unique-value index entries for all existing entities of (entity_type, bundle)
     * for field_name, rejecting pre-existing duplicate non-null values with SchemaConflictException.
     *
     * @return int Total number of unique values indexed for the field instance.
     *
     * @throws EntityException|SchemaConflictException
     */
    public function backfillUniqueFieldInstance(string $entityType, string $bundle, string $fieldName): int;

    /**
     * Purges all unique-value index entries for (entity_type, bundle, field_name)
     * when constraints.unique is disabled (true -> false).
     *
     * @throws EntityException
     */
    public function purgeUniqueFieldInstance(string $entityType, string $bundle, string $fieldName): void;
}
