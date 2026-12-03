<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field;

use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Field\Type\BooleanFieldType;
use PhrameCms\Entity\Field\Type\ColorFieldType;
use PhrameCms\Entity\Field\Type\DateTimeFieldType;
use PhrameCms\Entity\Field\Type\EmailFieldType;
use PhrameCms\Entity\Field\Type\EntityReferenceFieldType;
use PhrameCms\Entity\Field\Type\FloatFieldType;
use PhrameCms\Entity\Field\Type\IntegerFieldType;
use PhrameCms\Entity\Field\Type\JsonFieldType;
use PhrameCms\Entity\Field\Type\SlugFieldType;
use PhrameCms\Entity\Field\Type\StringFieldType;
use PhrameCms\Entity\Field\Type\TextFieldType;
use PhrameCms\Entity\Field\Type\UrlFieldType;
use PhrameCms\Entity\Schema\MachineNameValidator;

final class FieldTypeRegistry implements FieldTypeRegistryInterface
{
    /** @var array<string, FieldTypeInterface> */
    private array $types = [];

    /**
     * @param iterable<FieldTypeInterface> $fieldTypes
     *
     * @throws EntityException
     */
    public function __construct(iterable $fieldTypes = [])
    {
        foreach ($fieldTypes as $fieldType) {
            $this->register($fieldType);
        }
    }

    public static function withBuiltInTypes(): self
    {
        return new self([
            new StringFieldType(),
            new TextFieldType(),
            new IntegerFieldType(),
            new FloatFieldType(),
            new BooleanFieldType(),
            new DateTimeFieldType(),
            new JsonFieldType(),
            new SlugFieldType(),
            new UrlFieldType(),
            new EmailFieldType(),
            new ColorFieldType(),
            new EntityReferenceFieldType(),
        ]);
    }

    public function register(FieldTypeInterface $fieldType): void
    {
        $type = $fieldType->type();
        MachineNameValidator::assertValid($type, 'field type');

        if (isset($this->types[$type])) {
            throw new EntityException(sprintf('Field type "%s" is already registered.', $type));
        }

        $this->types[$type] = $fieldType;
    }

    public function get(string $type): FieldTypeInterface
    {
        if (!isset($this->types[$type])) {
            throw UnknownFieldTypeException::forType($type, availableTypes: array_keys($this->types));
        }

        return $this->types[$type];
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    public function all(): array
    {
        return $this->types;
    }
}
