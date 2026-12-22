<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class SlugFieldType extends AbstractFieldType
{
    public const int DEFAULT_MAX_LENGTH = 255;

    public const string JSON_SCHEMA_PATTERN = '^[a-z0-9]+(?:-[a-z0-9]+)*$';

    private const string STRICT_REGEX = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    public function type(): string
    {
        return 'slug';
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
            'pattern' => self::JSON_SCHEMA_PATTERN,
        ];

        if ($minLength !== null) {
            $schema['minLength'] = $minLength;
        }

        $schema['maxLength'] = $maxLength;

        return $schema;
    }

    public function validate(
        mixed $value,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): ValidationResult {
        $schemaResult = parent::validate($value, $storage, $instance);

        if (!$schemaResult->isValid()) {
            return $schemaResult;
        }

        if (!is_string($value) || preg_match(self::STRICT_REGEX, $value) !== 1) {
            return ValidationResult::invalid([
                new ValidationError(
                    path: '/' . $instance->fieldName,
                    message: sprintf('Must match pattern "%s".', self::JSON_SCHEMA_PATTERN),
                    keyword: 'pattern',
                ),
            ]);
        }

        return ValidationResult::valid();
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || preg_match(self::STRICT_REGEX, $value) !== 1) {
            throw $this->invalidValueException($storage, 'a valid lowercase URL-safe slug or null', $value);
        }

        return $value;
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        return $this->normalize($value, $storage);
    }
}
