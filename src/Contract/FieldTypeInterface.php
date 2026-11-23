<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Contract;

use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

interface FieldTypeInterface
{
    public const string SERVICE_TAG = 'phrame.field_type';

    public function type(): string;

    /**
     * @return array<string, mixed>
     */
    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array;

    public function validate(mixed $value, FieldStorageDefinition $storage, FieldInstanceDefinition $instance): ValidationResult;

    public function normalize(mixed $value, FieldStorageDefinition $storage): mixed;

    public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed;
}
