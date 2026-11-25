<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

final class EntityLabelResolver
{
    private const string PLACEHOLDER_PATTERN = '/\{([a-z][a-z0-9_]*)\}/';

    /** @var list<string> */
    private const array FALLBACK_FIELDS = ['title', 'name', 'label', 'slug'];

    /**
     * Resolves a human-readable display label from an optional `{placeholder}` template,
     * entity fields, built-in metadata (`id`, `entity_type`, `bundle`, `state`), and fallback heuristics.
     *
     * @param array<string, mixed> $fields
     */
    public static function resolve(
        ?string $labelTemplate,
        array $fields,
        string $id,
        ?string $entityType = null,
        ?string $bundle = null,
        ?string $state = null,
    ): string {
        if ($labelTemplate !== null && trim($labelTemplate) !== '') {
            $placeholderCount = 0;
            $nonEmptyPlaceholderCount = 0;

            $interpolated = preg_replace_callback(
                self::PLACEHOLDER_PATTERN,
                static function (array $matches) use (
                    $fields,
                    $id,
                    $entityType,
                    $bundle,
                    $state,
                    &$placeholderCount,
                    &$nonEmptyPlaceholderCount,
                ): string {
                    ++$placeholderCount;
                    $key = $matches[1];

                    if (array_key_exists($key, $fields)) {
                        $raw = $fields[$key];
                    } else {
                        $raw = match ($key) {
                            'id' => $id,
                            'entity_type' => $entityType,
                            'bundle' => $bundle,
                            'state' => $state,
                            default => null,
                        };
                    }

                    $formatted = self::normalizeWhitespace(self::formatValue($raw));
                    if ($formatted !== '') {
                        ++$nonEmptyPlaceholderCount;
                    }

                    return $formatted;
                },
                $labelTemplate,
            );

            $rendered = self::normalizeWhitespace($interpolated ?? $labelTemplate);

            $allPlaceholdersEmpty = $placeholderCount > 0 && $nonEmptyPlaceholderCount === 0;
            $hasAlphanumeric = preg_match('/[\p{L}\p{N}]/u', $rendered) === 1;

            if ($rendered !== '' && (!$allPlaceholdersEmpty || $hasAlphanumeric)) {
                return $rendered;
            }
        }

        foreach (self::FALLBACK_FIELDS as $candidate) {
            if (!array_key_exists($candidate, $fields)) {
                continue;
            }

            $formatted = self::normalizeWhitespace(self::formatValue($fields[$candidate]));
            if ($formatted !== '') {
                return $formatted;
            }
        }

        return $id;
    }

    private static function formatValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value) && array_is_list($value)) {
            $parts = [];

            foreach ($value as $item) {
                if (is_string($item)) {
                    $normalized = self::normalizeWhitespace($item);
                    if ($normalized !== '') {
                        $parts[] = $normalized;
                    }
                } elseif (is_int($item) || is_float($item)) {
                    $parts[] = (string) $item;
                } elseif (is_bool($item)) {
                    $parts[] = $item ? 'true' : 'false';
                }
            }

            return implode(', ', $parts);
        }

        return '';
    }

    private static function normalizeWhitespace(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', $value);

        return trim($collapsed ?? $value);
    }
}
