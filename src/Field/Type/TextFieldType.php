<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class TextFieldType extends AbstractFieldType
{
    /** @var list<string> */
    public const array ALLOWED_FORMATS = ['plain', 'markdown', 'html'];

    public function type(): string
    {
        return 'text';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        $minLength = $this->resolveNonNegativeInt('minLength', $storage, $instance);
        $maxLength = $this->resolveNonNegativeInt('maxLength', $storage, $instance);

        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            throw new EntityException(sprintf(
                'Constraint "minLength" (%d) cannot exceed "maxLength" (%d) on field "%s.%s".',
                $minLength,
                $maxLength,
                $storage->entityType,
                $storage->name,
            ));
        }

        $format = $this->resolveOption('format', $storage, $instance);
        if ($format !== null) {
            if (!is_string($format) || !in_array($format, self::ALLOWED_FORMATS, true)) {
                throw new EntityException(sprintf(
                    'Constraint "format" on text field "%s.%s" must be one of: %s.',
                    $storage->entityType,
                    $storage->name,
                    implode(', ', self::ALLOWED_FORMATS),
                ));
            }
        }

        $schema = ['type' => 'string'];

        if ($format !== null) {
            $schema['format'] = $format;
        }

        if ($minLength !== null) {
            $schema['minLength'] = $minLength;
        }

        if ($maxLength !== null) {
            $schema['maxLength'] = $maxLength;
        }

        return $schema;
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw $this->invalidValueException($storage, 'a string or null', $value);
        }

        return $value;
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        return $this->normalize($value, $storage);
    }
}
