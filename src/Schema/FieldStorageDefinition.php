<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use JsonSerializable;
use PhrameCms\Entity\Exception\EntityException;

final readonly class FieldStorageDefinition implements JsonSerializable
{
    public const int UNLIMITED_CARDINALITY = -1;

    /**
     * Base entity column names reserved by entity storage and query semantics.
     *
     * @var list<string>
     */
    public const array RESERVED_FIELD_NAMES = [
        'id',
        'entity_type',
        'bundle',
        'revision_id',
        'state',
        'created_at',
        'updated_at',
        'created_by',
        'updated_by',
    ];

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

        if (self::isReservedFieldName($name)) {
            throw new EntityException(sprintf(
                'Field name "%s" on entity type "%s" is reserved for base entity columns (%s).',
                $name,
                $entityType,
                implode(', ', self::RESERVED_FIELD_NAMES),
            ));
        }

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

    public static function isReservedFieldName(string $name): bool
    {
        return in_array($name, self::RESERVED_FIELD_NAMES, true);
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
     *     entity_type: string,
     *     name: string,
     *     type: string,
     *     cardinality: int,
     *     settings: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            'entity_type' => $this->entityType,
            'name' => $this->name,
            'type' => $this->type,
            'cardinality' => $this->cardinality,
            'settings' => $this->settings,
        ];
    }

    /**
     * @return array{
     *     entity_type: string,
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
