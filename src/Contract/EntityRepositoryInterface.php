<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Contract;

use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Model\EntityRevision;
use PhrameCms\Entity\Workflow\WorkflowState;

interface EntityRepositoryInterface
{
    public function findById(string $id): ?EntityRecord;

    public function list(EntityQuery $query): EntityPage;

    /**
     * @return list<EntityRevision>
     *
     * @throws EntityNotFoundException
     */
    public function revisions(string $entityId): array;

    /**
     * @param array<string, mixed> $fields
     *
     * @throws EntityException|ValidationException
     */
    public function create(
        string $entityType,
        string $bundle,
        array $fields,
        string $actorId,
        ActorType $actorType,
        ?WorkflowState $state = null,
        string $logMessage = '',
        ?string $id = null,
    ): EntityRecord;

    /**
     * @param array<string, mixed> $fields
     *
     * @throws EntityException|EntityNotFoundException|ValidationException
     */
    public function update(
        string $entityId,
        array $fields,
        string $actorId,
        ActorType $actorType,
        string $logMessage = '',
    ): EntityRecord;

    /**
     * @throws EntityNotFoundException|InvalidWorkflowTransitionException
     */
    public function transition(
        string $entityId,
        WorkflowState $target,
        string $actorId,
        ActorType $actorType,
        string $logMessage = '',
    ): EntityRecord;

    /**
     * @throws EntityNotFoundException
     */
    public function delete(string $entityId): void;

    /**
     * Looks up the entity ID currently owning a unique field value within a bundle, or null if unused.
     *
     * @throws EntityException
     */
    public function findEntityIdByUniqueValue(
        string $entityType,
        string $bundle,
        string $fieldName,
        mixed $normalizedValue,
    ): ?string;

    /**
     * Validates all per-bundle unique field constraints for normalized fields without mutating storage.
     *
     * @param array<string, mixed> $normalizedFields
     *
     * @throws EntityException|ValidationException
     */
    public function assertUniqueConstraints(
        string $entityType,
        string $bundle,
        array $normalizedFields,
        ?string $excludeEntityId = null,
    ): void;
}
