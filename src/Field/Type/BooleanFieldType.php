<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class BooleanFieldType extends AbstractFieldType
{
    public function type(): string
    {
        return 'boolean';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        return ['type' => 'boolean'];
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (!is_bool($value)) {
            throw $this->invalidValueException($storage, 'a boolean or null', $value);
        }

        return $value;
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1') {
            return true;
        }

        if ($value === 0 || $value === '0') {
            return false;
        }

        throw $this->invalidValueException($storage, 'a boolean, 0/1, or null', $value);
    }
}
