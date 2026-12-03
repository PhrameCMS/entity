<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class ColorFieldType extends AbstractFieldType
{
    public const string JSON_SCHEMA_PATTERN = '^#[0-9a-fA-F]{6}$';

    private const string STRICT_REGEX = '/\A#[0-9a-fA-F]{6}\z/';

    public function type(): string
    {
        return 'color';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        return [
            'type' => 'string',
            'pattern' => self::JSON_SCHEMA_PATTERN,
        ];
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
            throw $this->invalidValueException($storage, 'a valid 6-digit hex color (#rrggbb) or null', $value);
        }

        return strtolower($value);
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        return $this->normalize($value, $storage);
    }
}
