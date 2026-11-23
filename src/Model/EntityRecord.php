<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Model;

use DateTimeImmutable;
use DateTimeInterface;
use JsonSerializable;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityRecord implements JsonSerializable
{
    /**
     * @param array<string, mixed> $fields
     *
     * @throws EntityException
     */
    public function __construct(
        public string $id,
        public string $entityType,
        public string $bundle,
        public string $revisionId,
        public WorkflowState $state,
        public array $fields,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public string $createdBy,
        public string $updatedBy,
    ) {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
    }

    /**
     * @return array{
     *     id: string,
     *     entityType: string,
     *     bundle: string,
     *     revisionId: string,
     *     state: string,
     *     fields: array<string, mixed>,
     *     createdAt: string,
     *     updatedAt: string,
     *     createdBy: string,
     *     updatedBy: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'entityType' => $this->entityType,
            'bundle' => $this->bundle,
            'revisionId' => $this->revisionId,
            'state' => $this->state->value,
            'fields' => $this->fields,
            'createdAt' => $this->createdAt->format(DateTimeInterface::ATOM),
            'updatedAt' => $this->updatedAt->format(DateTimeInterface::ATOM),
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     entityType: string,
     *     bundle: string,
     *     revisionId: string,
     *     state: string,
     *     fields: array<string, mixed>,
     *     createdAt: string,
     *     updatedAt: string,
     *     createdBy: string,
     *     updatedBy: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
