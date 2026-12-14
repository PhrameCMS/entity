<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Model\EntityRecord;

/**
 * @internal
 */
final class EntityOperationSchemas
{
    public const string MACHINE_NAME_PATTERN = '^[a-z][a-z0-9_]*$';

    /**
     * @return array<string, mixed>
     */
    public static function diffSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['before', 'after'],
            'properties' => [
                'before' => ['type' => ['object', 'null']],
                'after' => ['type' => ['object', 'null']],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function entityRecordSchema(): array
    {
        return [
            'type' => 'object',
            'required' => [
                'id',
                'entity_type',
                'bundle',
                'revision_id',
                'state',
                'display_label',
                'fields',
                'created_at',
                'updated_at',
                'created_by',
                'updated_by',
            ],
            'properties' => [
                'id' => ['type' => 'string'],
                'entity_type' => ['type' => 'string'],
                'bundle' => ['type' => 'string'],
                'revision_id' => ['type' => 'string'],
                'state' => ['type' => 'string'],
                'display_label' => ['type' => 'string'],
                'fields' => ['type' => 'object'],
                'created_at' => ['type' => 'string'],
                'updated_at' => ['type' => 'string'],
                'created_by' => ['type' => 'string'],
                'updated_by' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     *
     * @return array{before: array<string, mixed>|null, after: array<string, mixed>|null}
     */
    public static function buildDiff(?array $before, ?array $after): array
    {
        return [
            'before' => $before,
            'after' => $after,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws EntityException
     */
    public static function hashArray(array $data): string
    {
        try {
            return Canonicalizer::hash($data);
        } catch (ConfigException $e) {
            throw new EntityException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @param array<array-key, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public static function normalizeObject(array $raw): array
    {
        $result = [];
        foreach ($raw as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws EntityException
     */
    public static function requireString(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value)) {
            throw new EntityException(sprintf('Input "%s" must be a string.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws EntityException
     */
    public static function optionalPresentString(array $input, string $key): ?string
    {
        if (!array_key_exists($key, $input)) {
            return null;
        }

        return self::requireString($input, $key);
    }

    /**
     * @throws EntityNotFoundException
     */
    public static function assertMatchesScope(
        EntityRecord $entity,
        ?string $expectedEntityType,
        ?string $expectedBundle,
    ): void {
        if (
            ($expectedEntityType !== null && $entity->entityType !== $expectedEntityType)
            || ($expectedBundle !== null && $entity->bundle !== $expectedBundle)
        ) {
            throw EntityNotFoundException::forId($entity->id, $expectedEntityType);
        }
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws EntityException
     */
    public static function optionalString(array $input, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $input)) {
            return $default;
        }

        $value = $input[$key];
        if (!is_string($value)) {
            throw new EntityException(sprintf('Input "%s" must be a string.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws EntityException
     */
    public static function optionalNullableString(array $input, string $key): ?string
    {
        if (!array_key_exists($key, $input) || $input[$key] === null) {
            return null;
        }

        $value = $input[$key];
        if (!is_string($value)) {
            throw new EntityException(sprintf('Input "%s" must be a string or null.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws EntityException
     */
    public static function requireBool(array $input, string $key): bool
    {
        $value = $input[$key] ?? null;
        if (!is_bool($value)) {
            throw new EntityException(sprintf('Input "%s" must be a boolean.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws EntityException
     */
    public static function optionalPresentInt(array $input, string $key): ?int
    {
        if (!array_key_exists($key, $input)) {
            return null;
        }

        $value = $input[$key];
        if (!is_int($value)) {
            throw new EntityException(sprintf('Input "%s" must be an integer.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws EntityException
     */
    public static function optionalBool(array $input, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $input)) {
            return $default;
        }

        $value = $input[$key];
        if (!is_bool($value)) {
            throw new EntityException(sprintf('Input "%s" must be a boolean.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    public static function requireObject(array $input, string $key): array
    {
        $value = $input[$key] ?? null;
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new EntityException(sprintf('Input "%s" must be an object/associative array.', $key));
        }

        return self::normalizeObject($value);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    public static function optionalObject(array $input, string $key): array
    {
        if (!array_key_exists($key, $input)) {
            return [];
        }

        $value = $input[$key];
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new EntityException(sprintf('Input "%s" must be an object/associative array.', $key));
        }

        return self::normalizeObject($value);
    }
}
