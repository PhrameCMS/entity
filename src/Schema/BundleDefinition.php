<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use JsonSerializable;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class BundleDefinition implements JsonSerializable
{
    /**
     * @throws EntityException
     */
    public function __construct(
        public string $entityType,
        public string $id,
        public string $label,
        public string $description = '',
        public WorkflowState $defaultState = WorkflowState::Draft,
    ) {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($id, 'bundle');
    }

    /**
     * @return array{
     *     entityType: string,
     *     id: string,
     *     label: string,
     *     description: string,
     *     defaultState: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'entityType' => $this->entityType,
            'id' => $this->id,
            'label' => $this->label,
            'description' => $this->description,
            'defaultState' => $this->defaultState->value,
        ];
    }

    /**
     * @return array{
     *     entityType: string,
     *     id: string,
     *     label: string,
     *     description: string,
     *     defaultState: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
