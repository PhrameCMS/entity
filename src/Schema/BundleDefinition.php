<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use JsonSerializable;
use PhrameCms\Core\Contract\DisplayableInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class BundleDefinition implements DisplayableInterface, JsonSerializable
{
    public const int MAX_LABEL_TEMPLATE_LENGTH = 255;

    public ?string $labelTemplate;

    /**
     * @throws EntityException
     */
    public function __construct(
        public string $entityType,
        public string $id,
        public string $label,
        public string $description = '',
        public WorkflowState $defaultState = WorkflowState::Draft,
        ?string $labelTemplate = null,
    ) {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($id, 'bundle');
        $this->labelTemplate = self::normalizeLabelTemplate($labelTemplate);
    }

    public function displayLabel(): string
    {
        return $this->label !== '' ? $this->label : $this->id;
    }

    /**
     * @return array{
     *     entity_type: string,
     *     id: string,
     *     label: string,
     *     description: string,
     *     default_state: string,
     *     label_template?: string,
     * }
     */
    public function toArray(): array
    {
        $data = [
            'entity_type' => $this->entityType,
            'id' => $this->id,
            'label' => $this->label,
            'description' => $this->description,
            'default_state' => $this->defaultState->value,
        ];

        if ($this->labelTemplate !== null) {
            $data['label_template'] = $this->labelTemplate;
        }

        return $data;
    }

    /**
     * @return array{
     *     entity_type: string,
     *     id: string,
     *     label: string,
     *     description: string,
     *     default_state: string,
     *     label_template?: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @throws EntityException
     */
    private static function normalizeLabelTemplate(?string $labelTemplate): ?string
    {
        if ($labelTemplate === null) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $labelTemplate) === 1) {
            throw new EntityException('Bundle labelTemplate must not contain control characters.');
        }

        $trimmed = trim($labelTemplate);
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_LABEL_TEMPLATE_LENGTH) {
            throw new EntityException(sprintf(
                'Bundle labelTemplate must not exceed %d characters.',
                self::MAX_LABEL_TEMPLATE_LENGTH,
            ));
        }

        return $trimmed;
    }
}
