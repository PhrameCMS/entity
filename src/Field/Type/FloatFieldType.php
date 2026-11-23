<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class FloatFieldType extends AbstractFieldType
{
    public function type(): string
    {
        return 'float';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        $minimum = $this->resolveBound('minimum', $storage, $instance);
        $maximum = $this->resolveBound('maximum', $storage, $instance);

        if ($minimum !== null && $maximum !== null && $minimum > $maximum) {
            throw new EntityException(sprintf(
                'Constraint "minimum" (%s) cannot exceed "maximum" (%s) on field "%s.%s".',
                (string) $minimum,
                (string) $maximum,
                $storage->entityType,
                $storage->name,
            ));
        }

        $schema = ['type' => 'number'];

        if ($minimum !== null) {
            $schema['minimum'] = $minimum;
        }

        if ($maximum !== null) {
            $schema['maximum'] = $maximum;
        }

        return $schema;
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): ?float
    {
        if ($value === null) {
            return null;
        }

        if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
            return (float) $value;
        }

        throw $this->invalidValueException($storage, 'a finite number or null', $value);
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?float
    {
        if ($value === null) {
            return null;
        }

        if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
            return (float) $value;
        }

        if (is_string($value) && preg_match('/\A-?(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?\z/', $value) === 1) {
            $float = (float) $value;

            if (is_finite($float)) {
                return $float;
            }
        }

        throw $this->invalidValueException($storage, 'a finite number, numeric string, or null', $value);
    }

    private function resolveBound(
        string $key,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): int|float|null {
        $raw = $this->resolveOption($key, $storage, $instance);

        if ($raw === null) {
            return null;
        }

        if ((!is_int($raw) && !is_float($raw)) || !is_finite((float) $raw)) {
            throw new EntityException(sprintf(
                'Constraint "%s" on float field "%s.%s" must be a finite number.',
                $key,
                $storage->entityType,
                $storage->name,
            ));
        }

        return $raw;
    }
}
