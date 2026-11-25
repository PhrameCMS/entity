<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use JsonSerializable;
use PhrameCms\Core\Contract\DisplayableInterface;
use PhrameCms\Entity\Exception\EntityException;

final readonly class EntityTypeDefinition implements DisplayableInterface, JsonSerializable
{
    /**
     * @throws EntityException
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $description = '',
        public bool $revisionable = true,
        public bool $translatable = false,
    ) {
        MachineNameValidator::assertValid($id, 'entity type');
    }

    public function displayLabel(): string
    {
        return $this->label !== '' ? $this->label : $this->id;
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     revisionable: bool,
     *     translatable: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'description' => $this->description,
            'revisionable' => $this->revisionable,
            'translatable' => $this->translatable,
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     revisionable: bool,
     *     translatable: bool,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
