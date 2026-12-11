<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Internal\DateTimeCanonicalizer;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class DateTimeFieldType extends AbstractFieldType
{
    public const string JSON_SCHEMA_PATTERN = '^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:[Zz]|[+-]\d{2}:\d{2})$';

    public function type(): string
    {
        return 'datetime';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        return [
            'type' => 'string',
            'format' => 'date-time',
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

        if (!is_string($value) || DateTimeCanonicalizer::parseStrictRfc3339($value) === null) {
            return ValidationResult::invalid([
                new ValidationError(
                    path: '/' . $instance->fieldName,
                    message: 'Value must be a valid ISO-8601 / RFC 3339 datetime with timezone.',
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

        if ($value instanceof DateTimeInterface) {
            return self::formatUtc(DateTimeImmutable::createFromInterface($value));
        }

        if (is_string($value)) {
            $parsed = DateTimeCanonicalizer::parseStrictRfc3339($value);

            if ($parsed !== null) {
                return self::formatUtc($parsed);
            }
        }

        throw $this->invalidValueException($storage, 'a valid ISO-8601/RFC 3339 string, DateTimeInterface, or null', $value);
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return self::formatUtc(DateTimeImmutable::createFromInterface($value));
        }

        if (is_string($value)) {
            $parsed = DateTimeCanonicalizer::parseStrictRfc3339($value) ?? DateTimeCanonicalizer::parseSqlUtc($value);

            if ($parsed !== null) {
                return self::formatUtc($parsed);
            }
        }

        throw $this->invalidValueException($storage, 'a stored datetime string, DateTimeInterface, or null', $value);
    }

    private static function formatUtc(DateTimeImmutable $dateTime): string
    {
        $utc = $dateTime->setTimezone(new DateTimeZone('UTC'));

        if ((int) $utc->format('u') === 0) {
            return $utc->format('Y-m-d\TH:i:s\Z');
        }

        return rtrim($utc->format('Y-m-d\TH:i:s.u'), '0') . 'Z';
    }
}
