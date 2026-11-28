<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Field\Type;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Field\Type\BooleanFieldType;
use PhrameCms\Entity\Field\Type\DateTimeFieldType;
use PhrameCms\Entity\Field\Type\EntityReferenceFieldType;
use PhrameCms\Entity\Field\Type\FloatFieldType;
use PhrameCms\Entity\Field\Type\IntegerFieldType;
use PhrameCms\Entity\Field\Type\JsonFieldType;
use PhrameCms\Entity\Field\Type\SlugFieldType;
use PhrameCms\Entity\Field\Type\StringFieldType;
use PhrameCms\Entity\Field\Type\TextFieldType;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BuiltInFieldTypesTest extends TestCase
{
    public function testStringFieldTypeSchemaValidationAndNormalization(): void
    {
        $type = new StringFieldType();
        self::assertSame('string', $type->type());

        $defaultStorage = new FieldStorageDefinition('content', 'title', 'string');
        $defaultInstance = new FieldInstanceDefinition('content', 'article', 'title', 'Title');

        self::assertSame(['type' => 'string', 'maxLength' => 255], $type->jsonSchema($defaultStorage, $defaultInstance));
        self::assertTrue($type->validate(str_repeat('a', 255), $defaultStorage, $defaultInstance)->isValid());
        self::assertFalse($type->validate(str_repeat('a', 256), $defaultStorage, $defaultInstance)->isValid());

        $constrainedStorage = new FieldStorageDefinition('content', 'code', 'string', settings: ['maxLength' => 20]);
        $constrainedInstance = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'code',
            label: 'Code',
            constraints: [
                'minLength' => 3,
                'maxLength' => 6,
                'pattern' => '^[A-Z]+$',
                'enum' => ['ABC', 'ABCD'],
            ],
        );

        $schema = $type->jsonSchema($constrainedStorage, $constrainedInstance);
        self::assertSame([
            'type' => 'string',
            'maxLength' => 6,
            'minLength' => 3,
            'pattern' => '^[A-Z]+$',
            'enum' => ['ABC', 'ABCD'],
        ], $schema);

        $validator = new JsonSchemaValidator();
        self::assertTrue($validator->validate(['code' => 'ABC'], ['type' => 'object', 'properties' => ['code' => $schema]])->isValid());
        self::assertTrue($type->validate('ABC', $constrainedStorage, $constrainedInstance)->isValid());
        self::assertFalse($type->validate('AB', $constrainedStorage, $constrainedInstance)->isValid());
        self::assertFalse($type->validate('ABCDEFG', $constrainedStorage, $constrainedInstance)->isValid());
        self::assertFalse($type->validate('abc', $constrainedStorage, $constrainedInstance)->isValid());
        self::assertFalse($type->validate('ZZZZ', $constrainedStorage, $constrainedInstance)->isValid());
        self::assertFalse($type->validate(123, $constrainedStorage, $constrainedInstance)->isValid());
        self::assertFalse($type->validate(null, $constrainedStorage, $constrainedInstance)->isValid());

        self::assertSame('hello', $type->normalize('hello', $defaultStorage));
        self::assertNull($type->normalize(null, $defaultStorage));
        self::assertSame('hello', $type->denormalize('hello', $defaultStorage));
        self::assertNull($type->denormalize(null, $defaultStorage));
    }

    public function testStringFieldTypeRejectsInvalidNormalizationAndConstraints(): void
    {
        $type = new StringFieldType();
        $storage = new FieldStorageDefinition('content', 'title', 'string');

        try {
            $type->normalize(123, $storage);
            self::fail('Expected EntityException for non-string value.');
        } catch (EntityException $exception) {
            self::assertStringContainsString('expects a string or null', $exception->getMessage());
        }

        $cases = [
            ['minLength' => -1],
            ['minLength' => 10, 'maxLength' => 5],
            ['pattern' => ''],
            ['pattern' => 123],
            ['enum' => []],
            ['enum' => 'not-array'],
            ['enum' => ['ok', 42]],
        ];

        foreach ($cases as $constraints) {
            $instance = new FieldInstanceDefinition('content', 'article', 'title', 'Title', constraints: $constraints);

            try {
                $type->jsonSchema($storage, $instance);
                self::fail('Expected EntityException for invalid string constraints.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStringFieldTypePatternValidationAcceptsDelimitersAndUnicodeAndRejectsMalformedRegex(): void
    {
        $type = new StringFieldType();

        $validCases = [
            'slash' => ['^[a-z]+/[a-z]+$', 'foo/bar', 'foo-bar'],
            'escaped_slash' => ['^[a-z]+\/[a-z]+$', 'foo/bar', 'foo-bar'],
            'hash' => ['^[a-z]+#[0-9]+$', 'item#42', 'item42'],
            'tilde' => ['^[a-z]+~[0-9]+$', 'tag~1', 'tag1'],
            'combined_delimiters' => ['^[a-z]+/[a-z]+#[0-9]+~[a-z]+$', 'a/b#1~c', 'a/b#1-c'],
            'unicode_class' => ['^\p{L}+$', 'Æble', '123'],
            'utf8_literal' => ['^café/[a-z]+$', 'café/latte', 'cafe/latte'],
        ];

        foreach ($validCases as $name => [$pattern, $matchingValue, $nonMatchingValue]) {
            $storage = new FieldStorageDefinition('content', 'code', 'string', settings: ['pattern' => $pattern]);
            $instance = new FieldInstanceDefinition('content', 'article', 'code', 'Code');
            $schema = $type->jsonSchema($storage, $instance);
            self::assertSame($pattern, $schema['pattern'], sprintf('Expected pattern preserved on storage for "%s".', $name));
            self::assertTrue($type->validate($matchingValue, $storage, $instance)->isValid(), sprintf('Expected matching value for "%s".', $name));
            self::assertFalse($type->validate($nonMatchingValue, $storage, $instance)->isValid(), sprintf('Expected non-matching value for "%s".', $name));

            $overrideStorage = new FieldStorageDefinition('content', 'code', 'string');
            $overrideInstance = new FieldInstanceDefinition('content', 'article', 'code', 'Code', constraints: ['pattern' => $pattern]);
            $overrideSchema = $type->jsonSchema($overrideStorage, $overrideInstance);
            self::assertSame($pattern, $overrideSchema['pattern'], sprintf('Expected pattern preserved on instance for "%s".', $name));
            self::assertTrue($type->validate($matchingValue, $overrideStorage, $overrideInstance)->isValid());
            self::assertFalse($type->validate($nonMatchingValue, $overrideStorage, $overrideInstance)->isValid());
        }

        $malformedPatterns = [
            '[unclosed',
            '(abc',
            '*invalid',
            'abc\\',
        ];

        foreach ($malformedPatterns as $badPattern) {
            $storage = new FieldStorageDefinition('content', 'title', 'string');
            $instance = new FieldInstanceDefinition('content', 'article', 'title', 'Title', constraints: ['pattern' => $badPattern]);

            try {
                $type->jsonSchema($storage, $instance);
                self::fail(sprintf('Expected EntityException for malformed pattern "%s".', $badPattern));
            } catch (EntityException $exception) {
                self::assertStringContainsString('Constraint "pattern"', $exception->getMessage());
                self::assertStringContainsString($badPattern, $exception->getMessage());
                self::assertStringContainsString('content.title', $exception->getMessage());
                self::assertInstanceOf(CoreException::class, $exception->getPrevious());
            }
        }
    }

    public function testTextFieldTypeSchemaValidationAndNormalization(): void
    {
        $type = new TextFieldType();
        self::assertSame('text', $type->type());

        $storage = new FieldStorageDefinition('content', 'body', 'text', settings: ['format' => 'markdown']);
        $instance = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'body',
            label: 'Body',
            constraints: ['minLength' => 5, 'maxLength' => 500],
        );

        self::assertSame([
            'type' => 'string',
            'format' => 'markdown',
            'minLength' => 5,
            'maxLength' => 500,
        ], $type->jsonSchema($storage, $instance));

        $longBody = str_repeat('word ', 60);
        self::assertTrue($type->validate($longBody, $storage, $instance)->isValid());
        self::assertFalse($type->validate('tiny', $storage, $instance)->isValid());
        self::assertFalse($type->validate(str_repeat('x', 501), $storage, $instance)->isValid());
        self::assertFalse($type->validate(['not', 'string'], $storage, $instance)->isValid());

        $unboundedStorage = new FieldStorageDefinition('content', 'notes', 'text');
        $unboundedInstance = new FieldInstanceDefinition('content', 'article', 'notes', 'Notes');
        self::assertSame(['type' => 'string'], $type->jsonSchema($unboundedStorage, $unboundedInstance));

        self::assertSame('Markdown **bold**', $type->normalize('Markdown **bold**', $storage));
        self::assertNull($type->normalize(null, $storage));
        self::assertSame('Markdown **bold**', $type->denormalize('Markdown **bold**', $storage));
        self::assertNull($type->denormalize(null, $storage));
    }

    public function testTextFieldTypeRejectsInvalidFormatConstraintsAndValues(): void
    {
        $type = new TextFieldType();
        $storage = new FieldStorageDefinition('content', 'body', 'text');

        foreach ([['format' => 'bbcode'], ['format' => 99], ['minLength' => 10, 'maxLength' => 5]] as $constraints) {
            $instance = new FieldInstanceDefinition('content', 'article', 'body', 'Body', constraints: $constraints);

            try {
                $type->jsonSchema($storage, $instance);
                self::fail('Expected EntityException for invalid text constraints.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(EntityException::class);
        $type->normalize(42, $storage);
    }

    public function testIntegerFieldTypeSchemaValidationAndNormalization(): void
    {
        $type = new IntegerFieldType();
        self::assertSame('integer', $type->type());

        $storage = new FieldStorageDefinition('content', 'views', 'integer');
        $instance = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'views',
            label: 'Views',
            constraints: ['minimum' => 0, 'maximum' => 100],
        );

        self::assertSame(['type' => 'integer', 'minimum' => 0, 'maximum' => 100], $type->jsonSchema($storage, $instance));
        self::assertTrue($type->validate(0, $storage, $instance)->isValid());
        self::assertTrue($type->validate(100, $storage, $instance)->isValid());
        self::assertFalse($type->validate(-1, $storage, $instance)->isValid());
        self::assertFalse($type->validate(101, $storage, $instance)->isValid());
        self::assertFalse($type->validate(10.0, $storage, $instance)->isValid());
        self::assertFalse($type->validate('10', $storage, $instance)->isValid());
        self::assertFalse($type->validate(null, $storage, $instance)->isValid());

        self::assertSame(42, $type->normalize(42, $storage));
        self::assertNull($type->normalize(null, $storage));
        self::assertSame(42, $type->denormalize(42, $storage));
        self::assertSame(42, $type->denormalize('42', $storage));
        self::assertSame(-7, $type->denormalize('-7', $storage));
        self::assertSame(0, $type->denormalize('0', $storage));
        self::assertNull($type->denormalize(null, $storage));
    }

    public function testIntegerFieldTypeRejectsInvalidInputsAndConstraints(): void
    {
        $type = new IntegerFieldType();
        $storage = new FieldStorageDefinition('content', 'views', 'integer');

        foreach ([['minimum' => '0'], ['maximum' => 1.5], ['minimum' => 10, 'maximum' => 5]] as $constraints) {
            $instance = new FieldInstanceDefinition('content', 'article', 'views', 'Views', constraints: $constraints);

            try {
                $type->jsonSchema($storage, $instance);
                self::fail('Expected EntityException for invalid integer constraints.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['42', 3.5, true] as $badNormalize) {
            try {
                $type->normalize($badNormalize, $storage);
                self::fail('Expected EntityException for invalid integer normalize.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['3.5', '07', 'abc', 3.5] as $badDenormalize) {
            try {
                $type->denormalize($badDenormalize, $storage);
                self::fail('Expected EntityException for invalid integer denormalize.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFloatFieldTypeSchemaValidationAndNormalization(): void
    {
        $type = new FloatFieldType();
        self::assertSame('float', $type->type());

        $storage = new FieldStorageDefinition('content', 'rating', 'float');
        $instance = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'rating',
            label: 'Rating',
            constraints: ['minimum' => 0.0, 'maximum' => 5.0],
        );

        self::assertSame(['type' => 'number', 'minimum' => 0.0, 'maximum' => 5.0], $type->jsonSchema($storage, $instance));
        self::assertTrue($type->validate(0, $storage, $instance)->isValid());
        self::assertTrue($type->validate(4.5, $storage, $instance)->isValid());
        self::assertTrue($type->validate(5.0, $storage, $instance)->isValid());
        self::assertFalse($type->validate(-0.1, $storage, $instance)->isValid());
        self::assertFalse($type->validate(5.1, $storage, $instance)->isValid());
        self::assertFalse($type->validate(INF, $storage, $instance)->isValid());
        self::assertFalse($type->validate(NAN, $storage, $instance)->isValid());
        self::assertFalse($type->validate('4.5', $storage, $instance)->isValid());
        self::assertFalse($type->validate(null, $storage, $instance)->isValid());

        self::assertSame(4.0, $type->normalize(4, $storage));
        self::assertSame(4.25, $type->normalize(4.25, $storage));
        self::assertNull($type->normalize(null, $storage));

        self::assertSame(4.0, $type->denormalize(4, $storage));
        self::assertSame(4.25, $type->denormalize('4.25', $storage));
        self::assertSame(-150.0, $type->denormalize('-1.5e2', $storage));
        self::assertNull($type->denormalize(null, $storage));
    }

    public function testFloatFieldTypeRejectsInvalidInputsAndConstraints(): void
    {
        $type = new FloatFieldType();
        $storage = new FieldStorageDefinition('content', 'rating', 'float');

        foreach ([['minimum' => '0'], ['maximum' => INF], ['minimum' => 5.0, 'maximum' => 1.0]] as $constraints) {
            $instance = new FieldInstanceDefinition('content', 'article', 'rating', 'Rating', constraints: $constraints);

            try {
                $type->jsonSchema($storage, $instance);
                self::fail('Expected EntityException for invalid float constraints.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([INF, NAN, '4.5', false] as $badNormalize) {
            try {
                $type->normalize($badNormalize, $storage);
                self::fail('Expected EntityException for invalid float normalize.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['abc', '1e999', true] as $badDenormalize) {
            try {
                $type->denormalize($badDenormalize, $storage);
                self::fail('Expected EntityException for invalid float denormalize.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testBooleanFieldTypeSchemaValidationAndNormalization(): void
    {
        $type = new BooleanFieldType();
        self::assertSame('boolean', $type->type());

        $storage = new FieldStorageDefinition('content', 'featured', 'boolean');
        $instance = new FieldInstanceDefinition('content', 'article', 'featured', 'Featured');

        self::assertSame(['type' => 'boolean'], $type->jsonSchema($storage, $instance));
        self::assertTrue($type->validate(true, $storage, $instance)->isValid());
        self::assertTrue($type->validate(false, $storage, $instance)->isValid());
        self::assertFalse($type->validate(1, $storage, $instance)->isValid());
        self::assertFalse($type->validate('true', $storage, $instance)->isValid());
        self::assertFalse($type->validate(null, $storage, $instance)->isValid());

        self::assertTrue($type->normalize(true, $storage));
        self::assertFalse($type->normalize(false, $storage));
        self::assertNull($type->normalize(null, $storage));

        self::assertTrue($type->denormalize(true, $storage));
        self::assertFalse($type->denormalize(false, $storage));
        self::assertTrue($type->denormalize(1, $storage));
        self::assertTrue($type->denormalize('1', $storage));
        self::assertFalse($type->denormalize(0, $storage));
        self::assertFalse($type->denormalize('0', $storage));
        self::assertNull($type->denormalize(null, $storage));

        try {
            $type->normalize(1, $storage);
            self::fail('Expected EntityException for non-bool normalize.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(EntityException::class);
        $type->denormalize('true', $storage);
    }

    public function testDateTimeFieldTypeSchemaValidationAndUtcNormalization(): void
    {
        $type = new DateTimeFieldType();
        self::assertSame('datetime', $type->type());

        $storage = new FieldStorageDefinition('content', 'published_at', 'datetime');
        $instance = new FieldInstanceDefinition('content', 'article', 'published_at', 'Published At');

        $schema = $type->jsonSchema($storage, $instance);
        self::assertSame('string', $schema['type']);
        self::assertSame('date-time', $schema['format']);
        self::assertIsString($schema['pattern']);

        self::assertTrue($type->validate('2026-11-23T15:00:00Z', $storage, $instance)->isValid());
        self::assertTrue($type->validate('2026-11-23t15:00:00+02:00', $storage, $instance)->isValid());
        self::assertTrue($type->validate('2024-02-29T12:34:56.789Z', $storage, $instance)->isValid());

        self::assertSame('2026-11-23T13:00:00Z', $type->normalize('2026-11-23T15:00:00+02:00', $storage));
        self::assertSame('2026-11-23T13:00:00.5Z', $type->normalize('2026-11-23T15:00:00.500+02:00', $storage));
        self::assertSame(
            '2026-11-23T14:00:00Z',
            $type->normalize(new DateTimeImmutable('2026-11-23 15:00:00', new DateTimeZone('Europe/Copenhagen')), $storage),
        );
        self::assertNull($type->normalize(null, $storage));

        self::assertSame('2026-11-23T13:00:00Z', $type->denormalize('2026-11-23T13:00:00Z', $storage));
        self::assertSame('2026-11-23T13:00:00Z', $type->denormalize('2026-11-23 13:00:00', $storage));
        self::assertSame('2026-11-23T13:00:00.25Z', $type->denormalize('2026-11-23 13:00:00.250000', $storage));
        self::assertSame(
            '2026-11-23T13:00:00Z',
            $type->denormalize(new DateTimeImmutable('2026-11-23T13:00:00Z'), $storage),
        );
        self::assertNull($type->denormalize(null, $storage));

        try {
            $type->denormalize('2026-02-30 13:00:00', $storage);
            self::fail('Expected EntityException for invalid SQL UTC calendar date.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }
    }

    #[DataProvider('malformedDatesProvider')]
    public function testDateTimeFieldTypeRejectsMalformedDates(mixed $malformed): void
    {
        $type = new DateTimeFieldType();
        $storage = new FieldStorageDefinition('content', 'published_at', 'datetime');
        $instance = new FieldInstanceDefinition('content', 'article', 'published_at', 'Published At');

        self::assertFalse($type->validate($malformed, $storage, $instance)->isValid());

        try {
            $type->normalize($malformed, $storage);
            self::fail('Expected EntityException for malformed date normalize.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(EntityException::class);
        $type->denormalize($malformed, $storage);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedDatesProvider(): iterable
    {
        yield 'feb 30' => ['2026-02-30T12:00:00Z'];
        yield 'non-leap feb 29' => ['2026-02-29T12:00:00Z'];
        yield 'month 13' => ['2026-13-01T12:00:00Z'];
        yield 'hour 24' => ['2026-11-23T24:00:00Z'];
        yield 'minute 60' => ['2026-11-23T12:60:00Z'];
        yield 'second 60' => ['2026-11-23T12:00:60Z'];
        yield 'bad offset hour' => ['2026-11-23T12:00:00+24:00'];
        yield 'bad offset minute' => ['2026-11-23T12:00:00+02:60'];
        yield 'date only' => ['2026-11-23'];
        yield 'missing timezone' => ['2026-11-23T12:00:00'];
        yield 'trailing newline' => ["2026-11-23T12:00:00Z\n"];
        yield 'garbage' => ['not-a-date'];
        yield 'integer' => [1700000000];
    }

    public function testJsonFieldTypeSchemaValidationAndNormalization(): void
    {
        $type = new JsonFieldType();
        self::assertSame('json', $type->type());

        $storage = new FieldStorageDefinition('content', 'metadata', 'json');
        $instance = new FieldInstanceDefinition('content', 'article', 'metadata', 'Metadata');

        self::assertSame(['type' => ['object', 'array']], $type->jsonSchema($storage, $instance));
        self::assertTrue($type->validate(['author' => 'tommy'], $storage, $instance)->isValid());
        self::assertTrue($type->validate(['a', 'b'], $storage, $instance)->isValid());
        self::assertTrue($type->validate((object) ['k' => 'v'], $storage, $instance)->isValid());
        self::assertFalse($type->validate('scalar', $storage, $instance)->isValid());
        self::assertFalse($type->validate(123, $storage, $instance)->isValid());
        self::assertFalse($type->validate(null, $storage, $instance)->isValid());

        $nestedInstance = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'metadata',
            label: 'Metadata',
            constraints: [
                'schema' => [
                    'type' => 'object',
                    'required' => ['source'],
                    'properties' => [
                        'source' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        );

        self::assertTrue($type->validate(['source' => 'web'], $storage, $nestedInstance)->isValid());
        self::assertFalse($type->validate(['other' => 'x'], $storage, $nestedInstance)->isValid());

        $schemaWithoutType = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'metadata',
            label: 'Metadata',
            constraints: ['schema' => ['properties' => ['source' => ['type' => 'string']]]],
        );
        self::assertSame(['object', 'array'], $type->jsonSchema($storage, $schemaWithoutType)['type']);

        $encoded = $type->normalize(['source' => 'web', 'count' => 2], $storage);
        self::assertSame('{"source":"web","count":2}', $encoded);
        self::assertSame(['source' => 'web', 'count' => 2], $type->denormalize($encoded, $storage));
        self::assertSame(['source' => 'web'], $type->denormalize(['source' => 'web'], $storage));
        self::assertSame(['k' => 'v'], $type->denormalize((object) ['k' => 'v'], $storage));
        self::assertNull($type->normalize(null, $storage));
        self::assertNull($type->denormalize(null, $storage));
    }

    public function testJsonFieldTypeRejectsInvalidSchemasAndPayloads(): void
    {
        $type = new JsonFieldType();
        $storage = new FieldStorageDefinition('content', 'metadata', 'json');

        foreach ([['schema' => []], ['schema' => 'bad'], ['schema' => [0 => 'bad']]] as $constraints) {
            $instance = new FieldInstanceDefinition('content', 'article', 'metadata', 'Metadata', constraints: $constraints);

            try {
                $type->jsonSchema($storage, $instance);
                self::fail('Expected EntityException for invalid nested schema.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['scalar', [INF]] as $badNormalize) {
            try {
                $type->normalize($badNormalize, $storage);
                self::fail('Expected EntityException for invalid json normalize.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['{broken', '123', '"hello"', 42] as $badDenormalize) {
            try {
                $type->denormalize($badDenormalize, $storage);
                self::fail('Expected EntityException for invalid json denormalize.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSlugFieldTypeSchemaValidationAndNormalization(): void
    {
        $type = new SlugFieldType();
        self::assertSame('slug', $type->type());

        $storage = new FieldStorageDefinition('content', 'slug', 'slug');
        $instance = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'slug',
            label: 'Slug',
            constraints: ['minLength' => 3, 'maxLength' => 64],
        );

        self::assertSame([
            'type' => 'string',
            'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
            'minLength' => 3,
            'maxLength' => 64,
        ], $type->jsonSchema($storage, $instance));

        self::assertTrue($type->validate('hello-world-2026', $storage, $instance)->isValid());
        self::assertTrue($type->validate('abc', $storage, $instance)->isValid());
        self::assertFalse($type->validate('ab', $storage, $instance)->isValid());

        self::assertSame('hello-world', $type->normalize('hello-world', $storage));
        self::assertSame('hello-world', $type->denormalize('hello-world', $storage));
        self::assertNull($type->normalize(null, $storage));
        self::assertNull($type->denormalize(null, $storage));
    }

    #[DataProvider('invalidSlugsProvider')]
    public function testSlugFieldTypeRejectsInvalidSlugs(mixed $invalid): void
    {
        $type = new SlugFieldType();
        $storage = new FieldStorageDefinition('content', 'slug', 'slug');
        $instance = new FieldInstanceDefinition('content', 'article', 'slug', 'Slug');

        self::assertFalse($type->validate($invalid, $storage, $instance)->isValid());

        $this->expectException(EntityException::class);
        $type->normalize($invalid, $storage);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidSlugsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'uppercase' => ['Hello-World'];
        yield 'spaces' => ['hello world'];
        yield 'slashes' => ['hello/world'];
        yield 'underscore' => ['hello_world'];
        yield 'leading hyphen' => ['-hello'];
        yield 'trailing hyphen' => ['hello-'];
        yield 'double hyphen' => ['hello--world'];
        yield 'trailing newline' => ["hello\n"];
        yield 'integer' => [123];
    }

    public function testSlugFieldTypeRejectsInvertedLengthBounds(): void
    {
        $type = new SlugFieldType();
        $storage = new FieldStorageDefinition('content', 'slug', 'slug');
        $instance = new FieldInstanceDefinition('content', 'article', 'slug', 'Slug', constraints: ['minLength' => 10, 'maxLength' => 4]);

        $this->expectException(EntityException::class);
        $type->jsonSchema($storage, $instance);
    }

    public function testEntityReferenceFieldTypeSchemaValidationAndNormalization(): void
    {
        $type = new EntityReferenceFieldType();
        self::assertSame('entity_reference', $type->type());

        $storage = new FieldStorageDefinition(
            entityType: 'content',
            name: 'tags',
            type: 'entity_reference',
            settings: ['target_entity_type' => 'taxonomy_term'],
        );
        $instance = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'tags',
            label: 'Tags',
            constraints: ['target_bundles' => ['topic', 'topic', 'category']],
        );

        self::assertSame([
            'type' => 'string',
            'minLength' => 1,
            'x-target-entity-type' => 'taxonomy_term',
            'x-target-bundles' => ['topic', 'category'],
        ], $type->jsonSchema($storage, $instance));

        self::assertTrue($type->validate('term_01', $storage, $instance)->isValid());
        self::assertFalse($type->validate('', $storage, $instance)->isValid());
        self::assertFalse($type->validate('   ', $storage, $instance)->isValid());
        self::assertFalse($type->validate(123, $storage, $instance)->isValid());
        self::assertFalse($type->validate(null, $storage, $instance)->isValid());

        self::assertSame('term_01', $type->normalize('term_01', $storage));
        self::assertSame('term_01', $type->denormalize('term_01', $storage));
        self::assertNull($type->normalize(null, $storage));
        self::assertNull($type->denormalize(null, $storage));
    }

    public function testEntityReferenceFieldTypeRejectsInvalidConfigurationAndValues(): void
    {
        $type = new EntityReferenceFieldType();

        $missingTargetStorage = new FieldStorageDefinition('content', 'author', 'entity_reference');
        $instance = new FieldInstanceDefinition('content', 'article', 'author', 'Author');

        try {
            $type->jsonSchema($missingTargetStorage, $instance);
            self::fail('Expected EntityException for missing target_entity_type.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        $validStorage = new FieldStorageDefinition(
            entityType: 'content',
            name: 'author',
            type: 'entity_reference',
            settings: ['target_entity_type' => 'user'],
        );

        foreach ([['target_bundles' => []], ['target_bundles' => 'user'], ['target_bundles' => ['Bad-Bundle']]] as $badConstraints) {
            $badInstance = new FieldInstanceDefinition('content', 'article', 'author', 'Author', constraints: $badConstraints);

            try {
                $type->jsonSchema($validStorage, $badInstance);
                self::fail('Expected EntityException for invalid target_bundles.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['', '   ', 42] as $badValue) {
            try {
                $type->normalize($badValue, $validStorage);
                self::fail('Expected EntityException for invalid entity reference value.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAllNineFieldTypesProduceJsonSchemasConsumableByJsonSchemaValidator(): void
    {
        $validator = new JsonSchemaValidator();
        /** @var list<array{0: FieldTypeInterface, 1: FieldStorageDefinition, 2: FieldInstanceDefinition, 3: mixed}> $cases */
        $cases = [
            [
                new StringFieldType(),
                new FieldStorageDefinition('content', 'f_string', 'string'),
                new FieldInstanceDefinition('content', 'article', 'f_string', 'String'),
                'Hello',
            ],
            [
                new TextFieldType(),
                new FieldStorageDefinition('content', 'f_text', 'text', settings: ['format' => 'markdown']),
                new FieldInstanceDefinition('content', 'article', 'f_text', 'Text'),
                "# Heading\n\nBody",
            ],
            [
                new IntegerFieldType(),
                new FieldStorageDefinition('content', 'f_int', 'integer'),
                new FieldInstanceDefinition('content', 'article', 'f_int', 'Int'),
                42,
            ],
            [
                new FloatFieldType(),
                new FieldStorageDefinition('content', 'f_float', 'float'),
                new FieldInstanceDefinition('content', 'article', 'f_float', 'Float'),
                3.14,
            ],
            [
                new BooleanFieldType(),
                new FieldStorageDefinition('content', 'f_bool', 'boolean'),
                new FieldInstanceDefinition('content', 'article', 'f_bool', 'Bool'),
                true,
            ],
            [
                new DateTimeFieldType(),
                new FieldStorageDefinition('content', 'f_dt', 'datetime'),
                new FieldInstanceDefinition('content', 'article', 'f_dt', 'DateTime'),
                '2026-11-23T15:00:00Z',
            ],
            [
                new JsonFieldType(),
                new FieldStorageDefinition('content', 'f_json', 'json'),
                new FieldInstanceDefinition('content', 'article', 'f_json', 'Json'),
                ['key' => 'value'],
            ],
            [
                new SlugFieldType(),
                new FieldStorageDefinition('content', 'f_slug', 'slug'),
                new FieldInstanceDefinition('content', 'article', 'f_slug', 'Slug'),
                'valid-slug-1',
            ],
            [
                new EntityReferenceFieldType(),
                new FieldStorageDefinition('content', 'f_ref', 'entity_reference', settings: ['target_entity_type' => 'user']),
                new FieldInstanceDefinition('content', 'article', 'f_ref', 'Ref'),
                'user_1',
            ],
        ];

        foreach ($cases as [$fieldType, $storage, $instance, $sampleValue]) {
            $schema = $fieldType->jsonSchema($storage, $instance);
            $result = $validator->validate(
                [$instance->fieldName => $sampleValue],
                [
                    'type' => 'object',
                    'properties' => [$instance->fieldName => $schema],
                    'required' => [$instance->fieldName],
                    'additionalProperties' => false,
                ],
            );
            self::assertTrue($result->isValid(), sprintf('Expected valid schema check for "%s".', $fieldType->type()));
        }
    }
}
