<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class IntegerFieldType extends AbstractFieldType
{
    public function type(): string
    {
        return 'integer';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        $minimum = $this->resolveBound('minimum', $storage, $instance);
        $maximum = $this->resolveBound('maximum', $storage, $instance);

        if ($minimum !== null && $maximum !== null && $minimum > $maximum) {
            throw new EntityException(sprintf(
                'Constraint "minimum" (%d) cannot exceed "maximum" (%d) on field "%s.%s".',
                $minimum,
                $maximum,
                $storage->entityType,
                $storage->name,
            ));
        }

        $schema = ['type' => 'integer'];

        if ($minimum !== null) {
            $schema['minimum'] = $minimum;
        }

        if ($maximum !== null) {
            $schema['maximum'] = $maximum;
        }

        return $schema;
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): ?int
    {
        if ($value === null) {
            return null;
        }

        if (!is_int($value)) {
            throw $this->invalidValueException($storage, 'an integer or null', $value);
        }

        return $value;
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/\A-?(?:0|[1-9]\d*)\z/', $value) === 1) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT);

            if ($parsed !== false) {
                return $parsed;
            }
        }

        throw $this->invalidValueException($storage, 'an integer or integer string or null', $value);
    }

    private function resolveBound(
        string $key,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): ?int {
        $raw = $this->resolveOption($key, $storage, $instance);

        if ($raw === null) {
            return null;
        }

        if (!is_int($raw)) {
            throw new EntityException(sprintf(
                'Constraint "%s" on integer field "%s.%s" must be an integer.',
                $key,
                $storage->entityType,
                $storage->name,
            ));
        }

        return $raw;
    }
}
