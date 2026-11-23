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
     *     revisionId: string,
     *     entityId: string,
     *     entityType: string,
     *     bundle: string,
     *     state: string,
     *     fields: array<string, mixed>,
     *     logMessage: string,
     *     actorId: string,
     *     actorType: string,
     *     createdAt: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'revisionId' => $this->revisionId,
            'entityId' => $this->entityId,
            'entityType' => $this->entityType,
            'bundle' => $this->bundle,
            'state' => $this->state->value,
            'fields' => $this->fields,
            'logMessage' => $this->logMessage,
            'actorId' => $this->actorId,
            'actorType' => $this->actorType->value,
            'createdAt' => $this->createdAt->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array{
     *     revisionId: string,
     *     entityId: string,
     *     entityType: string,
     *     bundle: string,
     *     state: string,
     *     fields: array<string, mixed>,
     *     logMessage: string,
     *     actorId: string,
     *     actorType: string,
     *     createdAt: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
