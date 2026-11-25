<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use JsonSerializable;
use PhrameCms\Entity\Exception\EntityException;

final readonly class FieldStorageDefinition implements JsonSerializable
{
    public const int UNLIMITED_CARDINALITY = -1;

    /**
     * @param array<string, mixed> $settings
     *
     * @throws EntityException
     */
    public function __construct(
        public string $entityType,
        public string $name,
        public string $type,
        public int $cardinality = 1,
        public array $settings = [],
    ) {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($name, 'field name');

        if (trim($type) === '') {
            throw new EntityException('Field type must be a non-empty string.');
        }

        if ($cardinality === 0 || $cardinality < self::UNLIMITED_CARDINALITY) {
            throw new EntityException(sprintf(
                'Invalid cardinality %d for field "%s.%s". Cardinality must be 1, greater than 1, or -1 (unlimited).',
                $cardinality,
                $entityType,
                $name,
            ));
        }

        if (array_key_exists('indexed', $settings) && !is_bool($settings['indexed'])) {
            throw new EntityException(sprintf(
                'Setting "indexed" for field "%s.%s" must be a boolean, got %s.',
                $entityType,
                $name,
                get_debug_type($settings['indexed']),
            ));
        }
    }

    public function isMultiple(): bool
    {
        return $this->cardinality !== 1;
    }

    public function isUnlimited(): bool
    {
        return $this->cardinality === self::UNLIMITED_CARDINALITY;
    }

    public function isIndexed(): bool
    {
        return ($this->settings['indexed'] ?? false) === true;
    }

    /**
     * @return array{
     *     entityType: string,
     *     name: string,
     *     type: string,
     *     cardinality: int,
     *     settings: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            'entityType' => $this->entityType,
            'name' => $this->name,
            'type' => $this->type,
            'cardinality' => $this->cardinality,
            'settings' => $this->settings,
        ];
    }

    /**
     * @return array{
     *     entityType: string,
     *     name: string,
     *     type: string,
     *     cardinality: int,
     *     settings: array<string, mixed>,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
