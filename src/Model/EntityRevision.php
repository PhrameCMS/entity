<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Model;

use DateTimeImmutable;
use DateTimeInterface;
use JsonSerializable;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityRevision implements JsonSerializable
{
    /**
     * @param array<string, mixed> $fields
     *
     * @throws EntityException
     */
    public function __construct(
        public string $revisionId,
        public string $entityId,
        public string $entityType,
        public string $bundle,
        public WorkflowState $state,
        public array $fields,
        public string $logMessage,
        public string $actorId,
        public ActorType $actorType,
        public DateTimeImmutable $createdAt,
    ) {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
    }

    /**
     * @return array{
     *     revision_id: string,
     *     entity_id: string,
     *     entity_type: string,
     *     bundle: string,
     *     state: string,
     *     fields: array<string, mixed>,
     *     log_message: string,
     *     actor_id: string,
     *     actor_type: string,
     *     created_at: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'revision_id' => $this->revisionId,
            'entity_id' => $this->entityId,
            'entity_type' => $this->entityType,
            'bundle' => $this->bundle,
            'state' => $this->state->value,
            'fields' => $this->fields,
            'log_message' => $this->logMessage,
            'actor_id' => $this->actorId,
            'actor_type' => $this->actorType->value,
            'created_at' => $this->createdAt->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array{
     *     revision_id: string,
     *     entity_id: string,
     *     entity_type: string,
     *     bundle: string,
     *     state: string,
     *     fields: array<string, mixed>,
     *     log_message: string,
     *     actor_id: string,
     *     actor_type: string,
     *     created_at: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
