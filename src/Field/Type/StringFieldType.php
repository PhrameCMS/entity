<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class StringFieldType extends AbstractFieldType
{
    public const int DEFAULT_MAX_LENGTH = 255;

    public function type(): string
    {
        return 'string';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        $minLength = $this->resolveNonNegativeInt('minLength', $storage, $instance);
        $maxLength = $this->resolveNonNegativeInt('maxLength', $storage, $instance) ?? self::DEFAULT_MAX_LENGTH;

        if ($minLength !== null && $minLength > $maxLength) {
            throw new EntityException(sprintf(
                'Constraint "minLength" (%d) cannot exceed "maxLength" (%d) on field "%s.%s".',
                $minLength,
                $maxLength,
                $storage->entityType,
                $storage->name,
            ));
        }

        $schema = [
            'type' => 'string',
            'maxLength' => $maxLength,
        ];

        if ($minLength !== null) {
            $schema['minLength'] = $minLength;
        }

        $pattern = $this->resolveOption('pattern', $storage, $instance);
        if ($pattern !== null) {
            if (!is_string($pattern) || $pattern === '') {
                throw new EntityException(sprintf(
                    'Constraint "pattern" on field "%s.%s" must be a non-empty string.',
                    $storage->entityType,
                    $storage->name,
                ));
            }

            try {
                $this->validateAgainstSchema('', ['pattern' => $pattern], $instance);
            } catch (CoreException $exception) {
                throw new EntityException(
                    sprintf(
                        'Constraint "pattern" (%s) on field "%s.%s" is not a valid regular expression: %s',
                        $pattern,
                        $storage->entityType,
                        $storage->name,
                        $exception->getMessage(),
                    ),
                    previous: $exception,
                );
            }

            $schema['pattern'] = $pattern;
        }

        $enum = $this->resolveOption('enum', $storage, $instance);
        if ($enum !== null) {
            if (!is_array($enum) || $enum === []) {
                throw new EntityException(sprintf(
                    'Constraint "enum" on field "%s.%s" must be a non-empty list of strings.',
                    $storage->entityType,
                    $storage->name,
                ));
            }

            $values = [];
            foreach ($enum as $candidate) {
                if (!is_string($candidate)) {
                    throw new EntityException(sprintf(
                        'Constraint "enum" on field "%s.%s" must contain only strings.',
                        $storage->entityType,
                        $storage->name,
                    ));
                }

                $values[] = $candidate;
            }

            $schema['enum'] = $values;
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
