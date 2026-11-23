<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use JsonException;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use stdClass;

final readonly class JsonFieldType extends AbstractFieldType
{
    public function type(): string
    {
        return 'json';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        $nestedSchema = $this->resolveOption('schema', $storage, $instance);

        if ($nestedSchema === null) {
            return [
                'type' => ['object', 'array'],
            ];
        }

        if (!is_array($nestedSchema) || $nestedSchema === []) {
            throw new EntityException(sprintf(
                'Constraint "schema" on json field "%s.%s" must be a non-empty JSON Schema array.',
                $storage->entityType,
                $storage->name,
            ));
        }

        /** @var array<string, mixed> $compiled */
        $compiled = [];
        foreach ($nestedSchema as $key => $value) {
            if (!is_string($key)) {
                throw new EntityException(sprintf(
                    'Constraint "schema" on json field "%s.%s" must use string keys.',
                    $storage->entityType,
                    $storage->name,
                ));
            }

            $compiled[$key] = $value;
        }

        if (!array_key_exists('type', $compiled)) {
            $compiled['type'] = ['object', 'array'];
        }

        return $compiled;
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_array($value) && !$value instanceof stdClass) {
            throw $this->invalidValueException($storage, 'an array, stdClass, or null', $value);
        }

        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new EntityException(
                sprintf(
                    'Failed to encode json field "%s.%s": %s',
                    $storage->entityType,
                    $storage->name,
                    $exception->getMessage(),
                ),
                0,
                $exception,
            );
        }
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if ($value instanceof stdClass) {
            try {
                $encoded = json_encode($value, JSON_THROW_ON_ERROR);
                $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new EntityException(
                    sprintf(
                        'Failed to denormalize json field "%s.%s": %s',
                        $storage->entityType,
                        $storage->name,
                        $exception->getMessage(),
                    ),
                    0,
                    $exception,
                );
            }

            if (!is_array($decoded)) {
                throw $this->invalidValueException($storage, 'a JSON object or array', $value);
            }

            return $decoded;
        }

        if (is_string($value)) {
            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new EntityException(
                    sprintf(
                        'Failed to decode json field "%s.%s": %s',
                        $storage->entityType,
                        $storage->name,
                        $exception->getMessage(),
                    ),
                    0,
                    $exception,
                );
            }

            if (!is_array($decoded)) {
                throw $this->invalidValueException($storage, 'a JSON object or array payload', $decoded);
            }

            return $decoded;
        }

        throw $this->invalidValueException($storage, 'a JSON string, array, stdClass, or null', $value);
    }
}
