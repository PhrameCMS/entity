<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use JsonSerializable;
use PhrameCms\Entity\Exception\EntityException;

final readonly class FieldInstanceDefinition implements JsonSerializable
{
    /**
     * @param array<string, mixed> $constraints
     *
     * @throws EntityException
     */
    public function __construct(
        public string $entityType,
        public string $bundle,
        public string $fieldName,
        public string $label,
        public string $description = '',
        public bool $required = false,
        public mixed $defaultValue = null,
        public array $constraints = [],
        public bool $apiVisible = true,
    ) {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');
    }

    /**
     * @return array{
     *     entityType: string,
     *     bundle: string,
     *     fieldName: string,
     *     label: string,
     *     description: string,
     *     required: bool,
     *     defaultValue: mixed,
     *     constraints: array<string, mixed>,
     *     apiVisible: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'entityType' => $this->entityType,
            'bundle' => $this->bundle,
            'fieldName' => $this->fieldName,
            'label' => $this->label,
            'description' => $this->description,
            'required' => $this->required,
            'defaultValue' => $this->defaultValue,
            'constraints' => $this->constraints,
            'apiVisible' => $this->apiVisible,
        ];
    }

    /**
     * @return array{
     *     entityType: string,
     *     bundle: string,
     *     fieldName: string,
     *     label: string,
     *     description: string,
     *     required: bool,
     *     defaultValue: mixed,
     *     constraints: array<string, mixed>,
     *     apiVisible: bool,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
