<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Model;

use DateTimeImmutable;
use DateTimeInterface;
use JsonSerializable;
use PhrameCms\Core\Contract\DisplayableInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\EntityLabelResolver;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityRecord implements DisplayableInterface, JsonSerializable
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
        public ?string $displayLabel = null,
    ) {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
    }

    public function displayLabel(): string
    {
        if ($this->displayLabel !== null && trim($this->displayLabel) !== '') {
            return $this->displayLabel;
        }

        return EntityLabelResolver::resolve(
            labelTemplate: null,
            fields: $this->fields,
            id: $this->id,
            entityType: $this->entityType,
            bundle: $this->bundle,
            state: $this->state->value,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     entity_type: string,
     *     bundle: string,
     *     revision_id: string,
     *     state: string,
     *     display_label: string,
     *     fields: array<string, mixed>,
     *     created_at: string,
     *     updated_at: string,
     *     created_by: string,
     *     updated_by: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'entity_type' => $this->entityType,
            'bundle' => $this->bundle,
            'revision_id' => $this->revisionId,
            'state' => $this->state->value,
            'display_label' => $this->displayLabel(),
            'fields' => $this->fields,
            'created_at' => $this->createdAt->format(DateTimeInterface::ATOM),
            'updated_at' => $this->updatedAt->format(DateTimeInterface::ATOM),
            'created_by' => $this->createdBy,
            'updated_by' => $this->updatedBy,
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     entity_type: string,
     *     bundle: string,
     *     revision_id: string,
     *     state: string,
     *     display_label: string,
     *     fields: array<string, mixed>,
     *     created_at: string,
     *     updated_at: string,
     *     created_by: string,
     *     updated_by: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
