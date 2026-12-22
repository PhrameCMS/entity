<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Storage;

use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\IdentifierValidator;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Internal\DateTimeCanonicalizer;
use PhrameCms\Entity\Internal\EntityFilterNormalizer;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final class SqlEntityQueryPlanner
{
    /** @var array<string, string> */
    private const array BASE_COLUMN_MAP = [
        'id' => 'id',
        'entityType' => 'entity_type',
        'entity_type' => 'entity_type',
        'bundle' => 'bundle',
        'revisionId' => 'revision_id',
        'revision_id' => 'revision_id',
        'state' => 'state',
        'createdAt' => 'created_at',
        'created_at' => 'created_at',
        'updatedAt' => 'updated_at',
        'updated_at' => 'updated_at',
        'createdBy' => 'created_by',
        'created_by' => 'created_by',
        'updatedBy' => 'updated_by',
        'updated_by' => 'updated_by',
    ];

    /**
     * Compiles an EntityQuery into parameterized DB-agnostic SQL when all filters and sorts
     * target base entity columns or indexed dynamic fields.
     *
     * Returns null when any filter or sort requires the PHP fallback path.
     *
     * @param array<string, FieldStorageDefinition> $attachedStorages
     *
     * @throws EntityException
     */
    public static function plan(
        EntityQuery $query,
        string $entitiesTable,
        string $fieldIndexTable,
        string $driverName,
        array $attachedStorages,
    ): ?SqlEntityQueryPlan {
        try {
            IdentifierValidator::assertValid($entitiesTable, 'table');
            IdentifierValidator::assertValid($fieldIndexTable, 'table');
        } catch (SchemaException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $normalizedFilters = EntityFilterNormalizer::normalizeAll($query->filters);
        $normalizedAnyOf = array_map(
            static fn(array $branch): array => EntityFilterNormalizer::normalizeAll($branch),
            $query->anyOf,
        );

        $quote = static fn(string $identifier): string => self::quoteIdentifier($identifier, $driverName);

        $qEntities = $quote($entitiesTable);
        $qFieldIndex = $quote($fieldIndexTable);

        $whereParts = [
            sprintf('e.%s = ?', $quote('entity_type')),
            sprintf('e.%s = ?', $quote('bundle')),
        ];
        /** @var list<mixed> $whereParams */
        $whereParams = [$query->entityType, $query->bundle];

        if ($query->state !== null) {
            $whereParts[] = sprintf('e.%s = ?', $quote('state'));
            $whereParams[] = $query->state->value;
        }

        $filterAliasCounter = 0;

        $compiledFilters = self::compileFilterMap(
            query: $query,
            normalizedMap: $normalizedFilters,
            attachedStorages: $attachedStorages,
            qFieldIndex: $qFieldIndex,
            quote: $quote,
            driverName: $driverName,
            aliasCounter: $filterAliasCounter,
        );
        if ($compiledFilters === null) {
            return null;
        }

        foreach ($compiledFilters[0] as $part) {
            $whereParts[] = $part;
        }
        foreach ($compiledFilters[1] as $param) {
            $whereParams[] = $param;
        }

        if ($normalizedAnyOf !== []) {
            $branchSqlParts = [];
            /** @var list<mixed> $branchParams */
            $branchParams = [];

            foreach ($normalizedAnyOf as $normalizedBranch) {
                $compiledBranch = self::compileFilterMap(
                    query: $query,
                    normalizedMap: $normalizedBranch,
                    attachedStorages: $attachedStorages,
                    qFieldIndex: $qFieldIndex,
                    quote: $quote,
                    driverName: $driverName,
                    aliasCounter: $filterAliasCounter,
                );
                if ($compiledBranch === null) {
                    return null;
                }

                $branchSqlParts[] = '(' . implode(' AND ', $compiledBranch[0]) . ')';
                foreach ($compiledBranch[1] as $param) {
                    $branchParams[] = $param;
                }
            }

            $whereParts[] = '(' . implode(' OR ', $branchSqlParts) . ')';
            foreach ($branchParams as $param) {
                $whereParams[] = $param;
            }
        }

        /** @var array<string, array{alias: string, valueColumn: string, sql: string, params: list<mixed>}> $sortJoins */
        $sortJoins = [];
        $orderByParts = [];

        foreach ($query->sort as $clause) {
            $field = $clause['field'];
            $direction = $clause['direction'] === 'desc' ? 'DESC' : 'ASC';

            if (isset(self::BASE_COLUMN_MAP[$field])) {
                $baseRef = 'e.' . $quote(self::BASE_COLUMN_MAP[$field]);
                $orderByParts[] = sprintf('%s %s', self::stringComparisonExpr($baseRef, $driverName), $direction);
                continue;
            }

            if (!isset($attachedStorages[$field])) {
                return null;
            }

            $storage = $attachedStorages[$field];
            $valueColumn = DatabaseEntityFieldIndex::valueColumnForType($storage->type);

            if (!$storage->isIndexed() || $valueColumn === null || $storage->isMultiple()) {
                return null;
            }

            if (!isset($sortJoins[$field])) {
                $alias = 's' . count($sortJoins);
                $joinSql = sprintf(
                    'LEFT JOIN %s AS %s ON %s.%s = e.%s AND %s.%s = ? AND %s.%s = ? AND %s.%s = ? AND %s.%s = 0',
                    $qFieldIndex,
                    $alias,
                    $alias,
                    $quote('entity_id'),
                    $quote('id'),
                    $alias,
                    $quote('entity_type'),
                    $alias,
                    $quote('bundle'),
                    $alias,
                    $quote('field_name'),
                    $alias,
                    $quote('delta'),
                );

                $sortJoins[$field] = [
                    'alias' => $alias,
                    'valueColumn' => $valueColumn,
                    'sql' => $joinSql,
                    'params' => [$query->entityType, $query->bundle, $field],
                ];
            }

            $join = $sortJoins[$field];
            $valueRef = sprintf('%s.%s', $join['alias'], $quote($join['valueColumn']));

            // Enforce NULLS FIRST on ASC and NULLS LAST on DESC portably across SQLite, PostgreSQL, and MariaDB.
            $orderByParts[] = $direction === 'ASC'
                ? sprintf('CASE WHEN %s IS NULL THEN 0 ELSE 1 END ASC', $valueRef)
                : sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END ASC', $valueRef);
            $sortExpr = $join['valueColumn'] === 'value_string'
                ? self::stringComparisonExpr($valueRef, $driverName)
                : $valueRef;
            $orderByParts[] = sprintf('%s %s', $sortExpr, $direction);
        }

        // Deterministic tie-breaker matching PHP fallback strcmp($left->id, $right->id).
        $orderByParts[] = sprintf('%s ASC', self::stringComparisonExpr('e.' . $quote('id'), $driverName));

        $whereSql = implode(' AND ', $whereParts);
        $countSql = sprintf(
            'SELECT COUNT(*) AS aggregate_count FROM %s AS e WHERE %s',
            $qEntities,
            $whereSql,
        );

        $selectColumns = implode(', ', [
            'e.' . $quote('id'),
            'e.' . $quote('entity_type'),
            'e.' . $quote('bundle'),
            'e.' . $quote('revision_id'),
            'e.' . $quote('state'),
            'e.' . $quote('fields'),
            'e.' . $quote('created_at'),
            'e.' . $quote('updated_at'),
            'e.' . $quote('created_by'),
            'e.' . $quote('updated_by'),
        ]);

        $joinSqlSegments = [];
        /** @var list<mixed> $joinParams */
        $joinParams = [];
        foreach ($sortJoins as $join) {
            $joinSqlSegments[] = $join['sql'];
            foreach ($join['params'] as $param) {
                $joinParams[] = $param;
            }
        }

        $fromClause = $joinSqlSegments === []
            ? sprintf('%s AS e', $qEntities)
            : sprintf('%s AS e %s', $qEntities, implode(' ', $joinSqlSegments));

        $selectSql = sprintf(
            'SELECT %s FROM %s WHERE %s ORDER BY %s LIMIT ? OFFSET ?',
            $selectColumns,
            $fromClause,
            $whereSql,
            implode(', ', $orderByParts),
        );

        $selectParams = [
            ...$joinParams,
            ...$whereParams,
            $query->limit,
            $query->offset,
        ];

        return new SqlEntityQueryPlan(
            countSql: $countSql,
            countParams: $whereParams,
            selectSql: $selectSql,
            selectParams: $selectParams,
        );
    }

    /**
     * Compiles a normalized filter map into AND-able SQL predicate parts and bound parameters.
     * Returns null when any predicate in the map requires the PHP fallback path.
     *
     * @param array<string, list<array{0: '='|'!='|'<'|'<='|'>'|'>=', 1: mixed}|array{0: 'in', 1: array<array-key, mixed>}|array{0: 'contains', 1: string}>> $normalizedMap
     * @param array<string, FieldStorageDefinition> $attachedStorages
     * @param callable(string): string $quote
     *
     * @return array{list<string>, list<mixed>}|null
     */
    private static function compileFilterMap(
        EntityQuery $query,
        array $normalizedMap,
        array $attachedStorages,
        string $qFieldIndex,
        callable $quote,
        string $driverName,
        int &$aliasCounter,
    ): ?array {
        $parts = [];
        /** @var list<mixed> $params */
        $params = [];

        foreach ($normalizedMap as $field => $operations) {
            if (isset(self::BASE_COLUMN_MAP[$field])) {
                $baseColumn = self::BASE_COLUMN_MAP[$field];
                $columnRef = 'e.' . $quote($baseColumn);
                $isDatetimeColumn = $baseColumn === 'created_at' || $baseColumn === 'updated_at';

                foreach ($operations as $operation) {
                    $compiled = self::compileBaseColumnPredicate($columnRef, $operation, $driverName, $isDatetimeColumn);
                    if ($compiled === null) {
                        return null;
                    }

                    $parts[] = $compiled[0];
                    foreach ($compiled[1] as $param) {
                        $params[] = $param;
                    }
                }

                continue;
            }

            if (!isset($attachedStorages[$field])) {
                return null;
            }

            $storage = $attachedStorages[$field];
            $valueColumn = DatabaseEntityFieldIndex::valueColumnForType($storage->type);

            if (!$storage->isIndexed() || $valueColumn === null) {
                return null;
            }

            foreach ($operations as $operation) {
                $compiled = self::compileIndexedFieldPredicate(
                    query: $query,
                    fieldName: $field,
                    storage: $storage,
                    valueColumn: $valueColumn,
                    operation: $operation,
                    qFieldIndex: $qFieldIndex,
                    quote: $quote,
                    driverName: $driverName,
                    aliasCounter: $aliasCounter,
                );

                if ($compiled === null) {
                    return null;
                }

                $parts[] = $compiled[0];
                foreach ($compiled[1] as $param) {
                    $params[] = $param;
                }
            }
        }

        return [$parts, $params];
    }

    /**
     * @param array{0: '='|'!='|'<'|'<='|'>'|'>=', 1: mixed}|array{0: 'in', 1: array<array-key, mixed>}|array{0: 'contains', 1: string} $operation
     *
     * @return array{string, list<mixed>}|null
     */
    private static function compileBaseColumnPredicate(
        string $columnRef,
        array $operation,
        string $driverName,
        bool $isDatetimeColumn = false,
    ): ?array {
        $cmpRef = self::stringComparisonExpr($columnRef, $driverName);
        $placeholder = self::stringParamPlaceholder($driverName);

        if ($operation[0] === '=') {
            $operand = $operation[1];
            if (!is_string($operand)) {
                return ['1 = 0', []];
            }

            $bound = $isDatetimeColumn ? (DateTimeCanonicalizer::toFixedWidthUtc($operand) ?? $operand) : $operand;

            return [sprintf('%s = %s', $cmpRef, $placeholder), [$bound]];
        }

        if ($operation[0] === '!=') {
            $operand = $operation[1];
            if (!is_string($operand)) {
                return ['1 = 1', []];
            }

            $bound = $isDatetimeColumn ? (DateTimeCanonicalizer::toFixedWidthUtc($operand) ?? $operand) : $operand;

            return [sprintf('%s != %s', $cmpRef, $placeholder), [$bound]];
        }

        if ($operation[0] === '<' || $operation[0] === '<=' || $operation[0] === '>' || $operation[0] === '>=') {
            $operand = $operation[1];
            if (!is_string($operand)) {
                return ['1 = 0', []];
            }

            $bound = $isDatetimeColumn ? (DateTimeCanonicalizer::toFixedWidthUtc($operand) ?? $operand) : $operand;

            return [sprintf('%s %s %s', $cmpRef, $operation[0], $placeholder), [$bound]];
        }

        if ($operation[0] === 'in') {
            $candidates = [];
            foreach ($operation[1] as $item) {
                if (is_string($item)) {
                    $candidates[] = $isDatetimeColumn ? (DateTimeCanonicalizer::toFixedWidthUtc($item) ?? $item) : $item;
                }
            }

            if ($candidates === []) {
                return ['1 = 0', []];
            }

            $placeholders = implode(', ', array_fill(0, count($candidates), $placeholder));

            return [sprintf('%s IN (%s)', $cmpRef, $placeholders), $candidates];
        }

        // contains
        $needle = $operation[1];
        if ($needle === '') {
            return ['1 = 1', []];
        }

        if (!self::isAscii($needle)) {
            return null;
        }

        return [
            self::containsPredicate($columnRef, $driverName),
            ['%' . self::escapeLike(strtolower($needle)) . '%'],
        ];
    }

    /**
     * @param 'value_string'|'value_int'|'value_float'|'value_bool' $valueColumn
     * @param array{0: '='|'!='|'<'|'<='|'>'|'>=', 1: mixed}|array{0: 'in', 1: array<array-key, mixed>}|array{0: 'contains', 1: string} $operation
     * @param callable(string): string $quote
     *
     * @return array{string, list<mixed>}|null
     */
    private static function compileIndexedFieldPredicate(
        EntityQuery $query,
        string $fieldName,
        FieldStorageDefinition $storage,
        string $valueColumn,
        array $operation,
        string $qFieldIndex,
        callable $quote,
        string $driverName,
        int &$aliasCounter,
    ): ?array {
        $alias = 'f' . $aliasCounter++;
        $qValueCol = $quote($valueColumn);
        $rawValueRef = sprintf('%s.%s', $alias, $qValueCol);
        $cmpValueRef = $valueColumn === 'value_string'
            ? self::stringComparisonExpr($rawValueRef, $driverName)
            : $rawValueRef;
        $cmpPlaceholder = $valueColumn === 'value_string'
            ? self::stringParamPlaceholder($driverName)
            : '?';
        $existsBase = sprintf(
            'SELECT 1 FROM %s AS %s WHERE %s.%s = e.%s AND %s.%s = ? AND %s.%s = ? AND %s.%s = ?',
            $qFieldIndex,
            $alias,
            $alias,
            $quote('entity_id'),
            $quote('id'),
            $alias,
            $quote('entity_type'),
            $alias,
            $quote('bundle'),
            $alias,
            $quote('field_name'),
        );
        /** @var list<mixed> $baseParams */
        $baseParams = [$query->entityType, $query->bundle, $fieldName];

        if ($operation[0] === '=') {
            $operand = $operation[1];
            if ($operand === null) {
                if ($storage->isMultiple()) {
                    return null;
                }

                return [sprintf('NOT EXISTS (%s)', $existsBase), $baseParams];
            }

            if ($storage->isMultiple() && is_array($operand)) {
                return null;
            }

            $bound = self::coerceExactOperand($operand, $valueColumn, $storage->type);
            if ($bound === null) {
                return ['1 = 0', []];
            }

            return [
                sprintf('EXISTS (%s AND %s = %s)', $existsBase, $cmpValueRef, $cmpPlaceholder),
                [...$baseParams, $bound],
            ];
        }

        if ($operation[0] === '!=') {
            $operand = $operation[1];
            if ($operand === null) {
                if ($storage->isMultiple()) {
                    return null;
                }

                return [sprintf('EXISTS (%s)', $existsBase), $baseParams];
            }

            if ($storage->isMultiple() && is_array($operand)) {
                return null;
            }

            $bound = self::coerceExactOperand($operand, $valueColumn, $storage->type);
            if ($bound === null) {
                return ['1 = 1', []];
            }

            return [
                sprintf('NOT EXISTS (%s AND %s = %s)', $existsBase, $cmpValueRef, $cmpPlaceholder),
                [...$baseParams, $bound],
            ];
        }

        if ($operation[0] === '<' || $operation[0] === '<=' || $operation[0] === '>' || $operation[0] === '>=') {
            $operand = $operation[1];
            if ($storage->isMultiple() || $valueColumn === 'value_bool') {
                return ['1 = 0', []];
            }

            if ($valueColumn === 'value_string') {
                if (!is_string($operand)) {
                    return ['1 = 0', []];
                }

                $bound = $storage->type === 'datetime'
                    ? (DateTimeCanonicalizer::toFixedWidthUtc($operand) ?? $operand)
                    : $operand;

                return [
                    sprintf('EXISTS (%s AND %s %s %s)', $existsBase, $cmpValueRef, $operation[0], $cmpPlaceholder),
                    [...$baseParams, $bound],
                ];
            }

            if ($valueColumn === 'value_int') {
                return self::compileIntegerComparisonPredicate(
                    $existsBase,
                    $baseParams,
                    $alias,
                    $qValueCol,
                    $operation[0],
                    $operand,
                );
            }

            // value_float
            if ((!is_int($operand) && !is_float($operand)) || !is_finite((float) $operand)) {
                return ['1 = 0', []];
            }

            return [
                sprintf('EXISTS (%s AND %s.%s %s ?)', $existsBase, $alias, $qValueCol, $operation[0]),
                [...$baseParams, (float) $operand],
            ];
        }

        if ($operation[0] === 'in') {
            $operand = $operation[1];
            if ($operand === []) {
                return ['1 = 0', []];
            }

            $hasNull = false;
            /** @var list<string|int|float|bool> $typedValues */
            $typedValues = [];

            foreach ($operand as $item) {
                if ($item === null) {
                    $hasNull = true;
                    continue;
                }

                $bound = self::coerceExactOperand($item, $valueColumn, $storage->type);
                if ($bound !== null) {
                    $typedValues[] = $bound;
                }
            }

            if ($hasNull && $storage->isMultiple()) {
                return null;
            }

            if ($typedValues === [] && !$hasNull) {
                return ['1 = 0', []];
            }

            if ($typedValues === []) {
                return [sprintf('NOT EXISTS (%s)', $existsBase), $baseParams];
            }

            $placeholders = implode(', ', array_fill(0, count($typedValues), $cmpPlaceholder));
            $existsInSql = sprintf(
                'EXISTS (%s AND %s IN (%s))',
                $existsBase,
                $cmpValueRef,
                $placeholders,
            );
            $existsInParams = [...$baseParams, ...$typedValues];

            if (!$hasNull) {
                return [$existsInSql, $existsInParams];
            }

            $nullAlias = 'f' . $aliasCounter++;
            $nullExistsBase = sprintf(
                'SELECT 1 FROM %s AS %s WHERE %s.%s = e.%s AND %s.%s = ? AND %s.%s = ? AND %s.%s = ?',
                $qFieldIndex,
                $nullAlias,
                $nullAlias,
                $quote('entity_id'),
                $quote('id'),
                $nullAlias,
                $quote('entity_type'),
                $nullAlias,
                $quote('bundle'),
                $nullAlias,
                $quote('field_name'),
            );

            return [
                sprintf('(%s OR NOT EXISTS (%s))', $existsInSql, $nullExistsBase),
                [...$existsInParams, ...$baseParams],
            ];
        }

        // contains
        $needle = $operation[1];
        if ($valueColumn !== 'value_string') {
            return ['1 = 0', []];
        }

        if ($storage->type === 'datetime') {
            return null;
        }

        if ($needle === '') {
            return [
                sprintf('EXISTS (%s AND %s.%s IS NOT NULL)', $existsBase, $alias, $qValueCol),
                $baseParams,
            ];
        }

        if (!self::isAscii($needle)) {
            return null;
        }

        return [
            sprintf('EXISTS (%s AND %s)', $existsBase, self::containsPredicate($rawValueRef, $driverName)),
            [...$baseParams, '%' . self::escapeLike(strtolower($needle)) . '%'],
        ];
    }

    /**
     * @param list<mixed> $baseParams
     * @param '<'|'<='|'>'|'>=' $operator
     *
     * @return array{string, list<mixed>}
     */
    private static function compileIntegerComparisonPredicate(
        string $existsBase,
        array $baseParams,
        string $alias,
        string $qValueCol,
        string $operator,
        mixed $operand,
    ): array {
        if (is_int($operand)) {
            return [
                sprintf('EXISTS (%s AND %s.%s %s ?)', $existsBase, $alias, $qValueCol, $operator),
                [...$baseParams, $operand],
            ];
        }

        if (!is_float($operand) || !is_finite($operand)) {
            return ['1 = 0', []];
        }

        if ($operand < (float) PHP_INT_MIN) {
            return ($operator === '>' || $operator === '>=')
                ? [sprintf('EXISTS (%s)', $existsBase), $baseParams]
                : ['1 = 0', []];
        }

        if ($operand >= (float) PHP_INT_MAX) {
            return ($operator === '<' || $operator === '<=')
                ? [sprintf('EXISTS (%s)', $existsBase), $baseParams]
                : ['1 = 0', []];
        }

        if (floor($operand) === $operand) {
            return [
                sprintf('EXISTS (%s AND %s.%s %s ?)', $existsBase, $alias, $qValueCol, $operator),
                [...$baseParams, (int) $operand],
            ];
        }

        if ($operator === '<' || $operator === '<=') {
            return [
                sprintf('EXISTS (%s AND %s.%s <= ?)', $existsBase, $alias, $qValueCol),
                [...$baseParams, (int) floor($operand)],
            ];
        }

        return [
            sprintf('EXISTS (%s AND %s.%s >= ?)', $existsBase, $alias, $qValueCol),
            [...$baseParams, (int) ceil($operand)],
        ];
    }

    /**
     * Coerces an equality/IN operand to a SQL-bindable typed scalar for $valueColumn,
     * or returns null when the operand cannot equal any value stored in $valueColumn.
     *
     * @param 'value_string'|'value_int'|'value_float'|'value_bool' $valueColumn
     */
    private static function coerceExactOperand(
        mixed $operand,
        string $valueColumn,
        string $fieldType = '',
    ): string|int|float|bool|null {
        return match ($valueColumn) {
            'value_string' => match (true) {
                !is_string($operand) => null,
                $fieldType === 'datetime' => DateTimeCanonicalizer::toFixedWidthUtc($operand),
                default => $operand,
            },
            'value_bool' => is_bool($operand) ? $operand : null,
            'value_float' => (is_int($operand) || is_float($operand)) && is_finite((float) $operand)
                ? (float) $operand
                : null,
            'value_int' => match (true) {
                is_int($operand) => $operand,
                is_float($operand)
                    && is_finite($operand)
                    && floor($operand) === $operand
                    && $operand >= (float) PHP_INT_MIN
                    && $operand < (float) PHP_INT_MAX => (int) $operand,
                default => null,
            },
        };
    }

    private static function quoteIdentifier(string $identifier, string $driverName): string
    {
        return $driverName === 'mysql'
            ? '`' . $identifier . '`'
            : '"' . $identifier . '"';
    }

    private static function stringComparisonExpr(string $columnRef, string $driverName): string
    {
        return match ($driverName) {
            'mysql' => sprintf('CAST(%s AS BINARY)', $columnRef),
            'pgsql' => sprintf('%s COLLATE "C"', $columnRef),
            default => $columnRef,
        };
    }

    private static function stringParamPlaceholder(string $driverName): string
    {
        return $driverName === 'mysql' ? 'CAST(? AS BINARY)' : '?';
    }

    private static function containsPredicate(string $columnRef, string $driverName): string
    {
        return $driverName === 'mysql'
            ? sprintf("CAST(LOWER(%s) AS BINARY) LIKE CAST(? AS BINARY) ESCAPE '!'", $columnRef)
            : sprintf("LOWER(%s) LIKE ? ESCAPE '!'", $columnRef);
    }

    private static function isAscii(string $value): bool
    {
        return preg_match('/\A[\x00-\x7F]*\z/', $value) === 1;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
