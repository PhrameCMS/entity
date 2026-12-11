<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Internal;

use PhrameCms\Entity\Exception\EntityException;

/**
 * Normalizes and validates EntityQuery filter conditions into canonical operator/operand tuples
 * shared by both SQL query planning and the PHP fallback evaluator.
 *
 * @internal
 */
final class EntityFilterNormalizer
{
    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, list<array{0: '='|'!='|'<'|'<='|'>'|'>=', 1: mixed}|array{0: 'in', 1: array<array-key, mixed>}|array{0: 'contains', 1: string}>>
     *
     * @throws EntityException
     */
    public static function normalizeAll(array $filters): array
    {
        $normalized = [];

        foreach ($filters as $rawField => $condition) {
            $field = (string) $rawField;
            $normalized[$field] = self::normalize($condition, $field);
        }

        return $normalized;
    }

    /**
     * @return list<array{0: '='|'!='|'<'|'<='|'>'|'>=', 1: mixed}|array{0: 'in', 1: array<array-key, mixed>}|array{0: 'contains', 1: string}>
     *
     * @throws EntityException
     */
    public static function normalize(mixed $condition, string $field): array
    {
        if (!is_array($condition)) {
            return [['=', $condition]];
        }

        if (array_is_list($condition)) {
            return [['in', $condition]];
        }

        $operations = [];
        foreach ($condition as $rawOperator => $operand) {
            $op = strtolower(trim((string) $rawOperator));

            if ($op === 'in') {
                if (!is_array($operand)) {
                    throw new EntityException(sprintf('Filter operator "in" on field "%s" requires an array.', $field));
                }

                $operations[] = ['in', $operand];
                continue;
            }

            if ($op === 'contains') {
                if (!is_string($operand)) {
                    throw new EntityException(sprintf(
                        'Filter operator "contains" on field "%s" requires a string operand, got %s.',
                        $field,
                        get_debug_type($operand),
                    ));
                }

                $operations[] = ['contains', $operand];
                continue;
            }

            $normalizedOp = match ($op) {
                '=', 'eq' => '=',
                '!=', 'neq' => '!=',
                '<', 'lt' => '<',
                '<=', 'lte' => '<=',
                '>', 'gt' => '>',
                '>=', 'gte' => '>=',
                default => throw new EntityException(sprintf(
                    'Unsupported filter operator "%s" on field "%s".',
                    (string) $rawOperator,
                    $field,
                )),
            };

            $operations[] = [$normalizedOp, $operand];
        }

        return $operations;
    }
}
