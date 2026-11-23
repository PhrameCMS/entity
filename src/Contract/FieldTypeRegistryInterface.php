<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Contract;

use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;

interface FieldTypeRegistryInterface
{
    /**
     * @throws EntityException If the field type name is invalid or already registered
     */
    public function register(FieldTypeInterface $fieldType): void;

    /**
     * @throws UnknownFieldTypeException
     */
    public function get(string $type): FieldTypeInterface;

    public function has(string $type): bool;

    /**
     * @return array<string, FieldTypeInterface>
     */
    public function all(): array;
}
