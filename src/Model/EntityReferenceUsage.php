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
     *     sourceId: string,
     *     sourceEntityType: string,
     *     sourceBundle: string,
     *     sourceDisplayLabel: string,
     *     sourceState: string,
     *     fieldName: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'sourceId' => $this->sourceId,
            'sourceEntityType' => $this->sourceEntityType,
            'sourceBundle' => $this->sourceBundle,
            'sourceDisplayLabel' => $this->sourceDisplayLabel,
            'sourceState' => $this->sourceState->value,
            'fieldName' => $this->fieldName,
        ];
    }

    /**
     * @return array{
     *     sourceId: string,
     *     sourceEntityType: string,
     *     sourceBundle: string,
     *     sourceDisplayLabel: string,
     *     sourceState: string,
     *     fieldName: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
