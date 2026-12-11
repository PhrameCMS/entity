<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Internal;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Parses strict RFC 3339 / SQL UTC datetimes and canonicalizes them to fixed-width UTC microseconds
 * (Y-m-d\TH:i:s.u\Z) so ASCII byte-order comparisons and SQL ORDER BY match exact chronological order.
 *
 * @internal
 */
final class DateTimeCanonicalizer
{
    public const string FIXED_UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    private const string RFC3339_REGEX = '/\A(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,9}))?(?:[Zz]|([+-])(\d{2}):(\d{2}))\z/';

    private const string SQL_UTC_REGEX = '/\A(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?\z/';

    /**
     * Canonicalizes a DateTimeInterface or valid RFC 3339 / SQL UTC string to fixed-width UTC microseconds
     * (e.g. "2026-01-01T12:00:00.000000Z"), or returns null if the value is not a valid datetime.
     */
    public static function toFixedWidthUtc(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format(self::FIXED_UTC_FORMAT);
        }

        if (!is_string($value)) {
            return null;
        }

        $parsed = self::parseStrictRfc3339($value) ?? self::parseSqlUtc($value);

        if ($parsed === null) {
            return null;
        }

        return $parsed
            ->setTimezone(new DateTimeZone('UTC'))
            ->format(self::FIXED_UTC_FORMAT);
    }

    public static function parseStrictRfc3339(string $value): ?DateTimeImmutable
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

    public static function parseSqlUtc(string $value): ?DateTimeImmutable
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

        return new DateTimeImmutable('now', $timezone)
            ->setDate($year, $month, $day)
            ->setTime($hour, $minute, $second, $microsecond);
    }
}
