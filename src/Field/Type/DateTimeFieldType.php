<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class DateTimeFieldType extends AbstractFieldType
{
    public const string JSON_SCHEMA_PATTERN = '^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:[Zz]|[+-]\d{2}:\d{2})$';

    private const string RFC3339_REGEX = '/\A(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,9}))?(?:[Zz]|([+-])(\d{2}):(\d{2}))\z/';

    private const string SQL_UTC_REGEX = '/\A(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?\z/';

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

        if (!is_string($value) || $this->parseStrictRfc3339($value) === null) {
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
            $parsed = $this->parseStrictRfc3339($value);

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
            $parsed = $this->parseStrictRfc3339($value) ?? $this->parseSqlUtc($value);

            if ($parsed !== null) {
                return self::formatUtc($parsed);
            }
        }

        throw $this->invalidValueException($storage, 'a stored datetime string, DateTimeInterface, or null', $value);
    }

    private function parseStrictRfc3339(string $value): ?DateTimeImmutable
    {
        if (preg_match(self::RFC3339_REGEX, $value, $matches) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];
        $second = (int) $matches[6];
        $fraction = $matches[7] ?? '';

        if (!self::isValidCalendarTime($year, $month, $day, $hour, $minute, $second)) {
            return null;
        }

        if (isset($matches[8], $matches[9], $matches[10]) && $matches[8] !== '') {
            $offsetHour = (int) $matches[9];
            $offsetMinute = (int) $matches[10];

            if ($offsetHour > 23 || $offsetMinute > 59) {
                return null;
            }

            $timezone = new DateTimeZone(sprintf('%s%02d:%02d', $matches[8], $offsetHour, $offsetMinute));
        } else {
            $timezone = new DateTimeZone('UTC');
        }

        return self::buildDateTime($year, $month, $day, $hour, $minute, $second, $fraction, $timezone);
    }

    private function parseSqlUtc(string $value): ?DateTimeImmutable
    {
        if (preg_match(self::SQL_UTC_REGEX, $value, $matches) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];
        $second = (int) $matches[6];
        $fraction = $matches[7] ?? '';

        if (!self::isValidCalendarTime($year, $month, $day, $hour, $minute, $second)) {
            return null;
        }

        return self::buildDateTime($year, $month, $day, $hour, $minute, $second, $fraction, new DateTimeZone('UTC'));
    }

    private static function isValidCalendarTime(
        int $year,
        int $month,
        int $day,
        int $hour,
        int $minute,
        int $second,
    ): bool {
        if (!checkdate($month, $day, $year)) {
            return false;
        }

        return $hour <= 23 && $minute <= 59 && $second <= 59;
    }

    private static function buildDateTime(
        int $year,
        int $month,
        int $day,
        int $hour,
        int $minute,
        int $second,
        string $fraction,
        DateTimeZone $timezone,
    ): DateTimeImmutable {
        $microsecond = (int) substr(str_pad($fraction, 6, '0'), 0, 6);
        $dateTime = new DateTimeImmutable('now', $timezone)
            ->setDate($year, $month, $day)
            ->setTime($hour, $minute, $second, $microsecond);

        return $dateTime;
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
