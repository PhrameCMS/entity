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
        public int $weight = 0,
    ) {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');
        MachineNameValidator::assertValid($fieldName, 'field name');

        if (array_key_exists('unique', $constraints) && !is_bool($constraints['unique'])) {
            throw new EntityException(sprintf(
                'Constraint "unique" for field "%s.%s.%s" must be a boolean, got %s.',
                $entityType,
                $bundle,
                $fieldName,
                get_debug_type($constraints['unique']),
            ));
        }
    }

    public function isUnique(): bool
    {
        return ($this->constraints['unique'] ?? false) === true;
    }

    /**
     * @return array{
     *     entity_type: string,
     *     bundle: string,
     *     field_name: string,
     *     label: string,
     *     description: string,
     *     required: bool,
     *     default_value: mixed,
     *     constraints: array<string, mixed>,
     *     api_visible: bool,
     *     weight: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'entity_type' => $this->entityType,
            'bundle' => $this->bundle,
            'field_name' => $this->fieldName,
            'label' => $this->label,
            'description' => $this->description,
            'required' => $this->required,
            'default_value' => $this->defaultValue,
            'constraints' => $this->constraints,
            'api_visible' => $this->apiVisible,
            'weight' => $this->weight,
        ];
    }

    /**
     * @return array{
     *     entity_type: string,
     *     bundle: string,
     *     field_name: string,
     *     label: string,
     *     description: string,
     *     required: bool,
     *     default_value: mixed,
     *     constraints: array<string, mixed>,
     *     api_visible: bool,
     *     weight: int,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
