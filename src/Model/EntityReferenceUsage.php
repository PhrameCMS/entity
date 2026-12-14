<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Model;

use JsonSerializable;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityReferenceUsage implements JsonSerializable
{
    /**
     * @throws EntityException
     */
    public function __construct(
        public string $sourceId,
        public string $sourceEntityType,
        public string $sourceBundle,
        public string $sourceDisplayLabel,
        public WorkflowState $sourceState,
        public string $fieldName,
    ) {
        if (trim($sourceId) === '') {
            throw new EntityException('Source entity ID must be a non-empty string.');
        }

        MachineNameValidator::assertValid($sourceEntityType, 'entity type');
        MachineNameValidator::assertValid($sourceBundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');
    }

    /**
     * @return array{
     *     source_id: string,
     *     source_entity_type: string,
     *     source_bundle: string,
     *     source_display_label: string,
     *     source_state: string,
     *     field_name: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'source_id' => $this->sourceId,
            'source_entity_type' => $this->sourceEntityType,
            'source_bundle' => $this->sourceBundle,
            'source_display_label' => $this->sourceDisplayLabel,
            'source_state' => $this->sourceState->value,
            'field_name' => $this->fieldName,
        ];
    }

    /**
     * @return array{
     *     source_id: string,
     *     source_entity_type: string,
     *     source_bundle: string,
     *     source_display_label: string,
     *     source_state: string,
     *     field_name: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
