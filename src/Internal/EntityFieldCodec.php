<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Internal;

use JsonException;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\MachineNameValidator;

/**
 * Encodes, decodes, and denormalizes entity field payloads for persistence, dry-run previews, and indexing.
 *
 * @internal
 */
final readonly class EntityFieldCodec
{
    public function __construct(
        private EntitySchemaRegistryInterface $schemaRegistry,
        private FieldTypeRegistryInterface $fieldTypeRegistry,
    ) {}

    /**
     * @param array<string, mixed> $fields
     *
     * @throws EntityException
     */
    public function encode(array $fields): string
    {
        $payload = $fields === [] ? (object) [] : $fields;

        try {
            return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            throw new EntityException(
                sprintf('Failed to encode entity fields JSON: %s', $e->getMessage()),
                $e->getCode(),
                $e,
            );
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    public function decodeAndDenormalize(string $entityType, string $fieldsJson): array
    {
        try {
            $decoded = json_decode($fieldsJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new EntityException(
                sprintf('Failed to decode entity fields JSON: %s', $e->getMessage()),
                $e->getCode(),
                $e,
            );
        }

        if (!is_array($decoded)) {
            throw new EntityException(sprintf(
                'Decoded entity fields JSON must be an object/array, got %s.',
                get_debug_type($decoded),
            ));
        }

        $fields = [];
        foreach ($decoded as $fieldName => $rawValue) {
            $key = (string) $fieldName;
            $storage = MachineNameValidator::isValid($key)
                ? $this->schemaRegistry->getFieldStorage($entityType, $key)
                : null;

            if ($storage === null || !$this->fieldTypeRegistry->has($storage->type)) {
                $fields[$key] = $rawValue;
                continue;
            }

            $fieldType = $this->fieldTypeRegistry->get($storage->type);

            if ($storage->isMultiple() && is_array($rawValue)) {
                $items = [];
                foreach ($rawValue as $item) {
                    $items[] = $fieldType->denormalize($item, $storage);
                }
                $fields[$key] = $items;
                continue;
            }

            $fields[$key] = $fieldType->denormalize($rawValue, $storage);
        }

        return $fields;
    }

    /**
     * Round-trips a normalized field map through JSON serialization and field-type denormalization.
     *
     * @param array<string, mixed> $normalized
     *
     * @return array<string, mixed>
     *
     * @throws EntityException
     */
    public function roundTripAndDenormalize(string $entityType, array $normalized): array
    {
        return $this->decodeAndDenormalize($entityType, $this->encode($normalized));
    }
}
