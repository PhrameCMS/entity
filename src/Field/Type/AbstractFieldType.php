<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

abstract readonly class AbstractFieldType implements FieldTypeInterface
{
    private JsonSchemaValidator $validator;

    public function __construct(?JsonSchemaValidator $validator = null)
    {
        $this->validator = $validator ?? new JsonSchemaValidator();
    }

    public function validate(
        mixed $value,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): ValidationResult {
        return $this->validateAgainstSchema($value, $this->jsonSchema($storage, $instance), $instance);
    }

    /**
     * @param array<string, mixed> $valueSchema
     */
    final protected function validateAgainstSchema(
        mixed $value,
        array $valueSchema,
        FieldInstanceDefinition $instance,
    ): ValidationResult {
        return $this->validator->validate(
            [$instance->fieldName => $value],
            [
                'type' => 'object',
                'properties' => [
                    $instance->fieldName => $valueSchema,
                ],
            ],
        );
    }

    final protected function resolveOption(
        string $key,
        FieldStorageDefinition $storage,
        ?FieldInstanceDefinition $instance = null,
    ): mixed {
        if ($instance !== null && array_key_exists($key, $instance->constraints)) {
            return $instance->constraints[$key];
        }

        if (array_key_exists($key, $storage->settings)) {
            return $storage->settings[$key];
        }

        return null;
    }

    final protected function resolveNonNegativeInt(
        string $key,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): ?int {
        $raw = $this->resolveOption($key, $storage, $instance);

        if ($raw === null) {
            return null;
        }

        if (!is_int($raw) || $raw < 0) {
            throw new EntityException(sprintf(
                'Constraint "%s" on field "%s.%s" must be a non-negative integer.',
                $key,
                $storage->entityType,
                $storage->name,
            ));
        }

        return $raw;
    }

    final protected function invalidValueException(
        FieldStorageDefinition $storage,
        string $expected,
        mixed $actual,
    ): EntityException {
        return new EntityException(sprintf(
            'Field "%s.%s" of type "%s" expects %s, got %s.',
            $storage->entityType,
            $storage->name,
            $this->type(),
            $expected,
            get_debug_type($actual),
        ));
    }
}
