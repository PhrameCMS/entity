<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class EmailFieldType extends AbstractFieldType
{
    public const int DEFAULT_MAX_LENGTH = 254;

    private const string CONTROL_CHAR_REGEX = '/[\x00-\x1F\x7F]/';

    public function type(): string
    {
        return 'email';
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
            'format' => 'email',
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

        $errorMessage = is_string($value)
            ? self::validateEmailString($value)
            : 'Value must be a valid email address.';

        if ($errorMessage !== null) {
            return ValidationResult::invalid([
                new ValidationError(
                    path: '/' . $instance->fieldName,
                    message: $errorMessage,
                    keyword: 'format',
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

        if (!is_string($value) || self::validateEmailString($value) !== null) {
            throw $this->invalidValueException($storage, 'a valid email address or null', $value);
        }

        return $value;
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        return $this->normalize($value, $storage);
    }

    private static function validateEmailString(string $value): ?string
    {
        if (trim($value) !== $value || preg_match(self::CONTROL_CHAR_REGEX, $value) !== 0) {
            return 'Email address must not contain leading/trailing whitespace or control characters.';
        }

        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return 'Value must be a valid email address.';
        }

        return null;
    }
}
