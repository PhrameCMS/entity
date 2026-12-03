<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Field;

use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Field\Type\StringFieldType;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PHPUnit\Framework\TestCase;

final class FieldTypeRegistryTest extends TestCase
{
    public function testEmptyRegistryRegisterLookupAndAll(): void
    {
        $registry = new FieldTypeRegistry();
        self::assertInstanceOf(FieldTypeRegistryInterface::class, $registry);
        self::assertSame([], $registry->all());
        self::assertFalse($registry->has('string'));

        $stringType = new StringFieldType();
        $registry->register($stringType);

        self::assertTrue($registry->has('string'));
        self::assertSame($stringType, $registry->get('string'));
        self::assertSame(['string' => $stringType], $registry->all());
    }

    public function testConstructorAcceptsIterableOfFieldTypes(): void
    {
        $stringType = new StringFieldType();
        $registry = new FieldTypeRegistry([$stringType]);

        self::assertTrue($registry->has('string'));
        self::assertSame($stringType, $registry->get('string'));
    }

    public function testGetThrowsUnknownFieldTypeExceptionWhenMissing(): void
    {
        $registry = new FieldTypeRegistry();

        $this->expectException(UnknownFieldTypeException::class);
        $this->expectExceptionMessage('Field type "nonexistent" is not registered.');
        $registry->get('nonexistent');
    }

    public function testGetListsAvailableFieldTypesWhenRegistryIsNonEmpty(): void
    {
        $registry = FieldTypeRegistry::withBuiltInTypes();

        $this->expectException(UnknownFieldTypeException::class);
        $this->expectExceptionMessage(
            'Field type "long_text" is not registered. Available field types: boolean, color, datetime, email, entity_reference, float, integer, json, slug, string, text, url.',
        );
        $registry->get('long_text');
    }

    public function testRegisterThrowsOnDuplicateType(): void
    {
        $registry = new FieldTypeRegistry([new StringFieldType()]);

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Field type "string" is already registered.');
        $registry->register(new StringFieldType());
    }

    public function testRegisterRejectsInvalidMachineName(): void
    {
        $registry = new FieldTypeRegistry();
        $invalid = new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'Invalid-Type';
            }

            public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
            {
                return ['type' => 'string'];
            }

            public function validate(
                mixed $value,
                FieldStorageDefinition $storage,
                FieldInstanceDefinition $instance,
            ): ValidationResult {
                return ValidationResult::valid();
            }

            public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return $value;
            }

            public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return $value;
            }
        };

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Invalid field type');
        $registry->register($invalid);
    }

    public function testWithBuiltInTypesRegistersAllTwelveCoreTypes(): void
    {
        $registry = FieldTypeRegistry::withBuiltInTypes();

        $expectedTypes = [
            'string',
            'text',
            'integer',
            'float',
            'boolean',
            'datetime',
            'json',
            'slug',
            'url',
            'email',
            'color',
            'entity_reference',
        ];

        self::assertCount(12, $registry->all());

        foreach ($expectedTypes as $type) {
            self::assertTrue($registry->has($type), sprintf('Expected built-in field type "%s" to be registered.', $type));
            self::assertSame($type, $registry->get($type)->type());
        }
    }
}
