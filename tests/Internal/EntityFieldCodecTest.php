<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Internal;

use JsonException;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Internal\EntityFieldCodec;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Tests\Schema\InMemoryEntitySchemaRegistry;
use PHPUnit\Framework\TestCase;

final class EntityFieldCodecTest extends TestCase
{
    public function testEncodeEmptyUnicodeSlashesAndInvalidPayload(): void
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $codec = new EntityFieldCodec($registry, FieldTypeRegistry::withBuiltInTypes());

        self::assertSame('{}', $codec->encode([]));
        self::assertSame(
            '{"url":"https://example.com/æøå","count":42}',
            $codec->encode(['url' => 'https://example.com/æøå', 'count' => 42]),
        );

        try {
            $codec->encode(['invalid' => NAN]);
            self::fail('Expected EntityException for non-encodable float.');
        } catch (EntityException $e) {
            self::assertStringStartsWith('Failed to encode entity fields JSON:', $e->getMessage());
            $previous = $e->getPrevious();
            self::assertInstanceOf(JsonException::class, $previous);
            self::assertSame($previous->getCode(), $e->getCode());
        }
    }

    public function testDecodeAndDenormalizeScalarsMultiValueJsonDateTimeAndUnknownFields(): void
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));

        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'views', 'integer'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'rating', 'float'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'featured', 'boolean'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'slug', 'slug'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'published_at', 'datetime'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'meta', 'json'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'scores', 'float', cardinality: -1));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'blocks', 'json', cardinality: -1));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'removed_type', 'legacy_unregistered'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'trailing_rating', 'float'));

        $codec = new EntityFieldCodec($registry, FieldTypeRegistry::withBuiltInTypes());

        $json = json_encode([
            'Invalid-Key' => 'kept_raw',
            'orphan_field' => ['raw' => true],
            'removed_type' => 'legacy_raw',
            'title' => 'Hello',
            'views' => 12,
            'rating' => 5,
            'featured' => true,
            'slug' => 'hello-world',
            'published_at' => '2026-11-28 13:30:00',
            'meta' => '{"author":"Ada","tags":["php"]}',
            'scores' => [1, 2.5, 3],
            'blocks' => ['{"type":"hero"}', '{"type":"text","body":"hi"}'],
            'trailing_rating' => 9,
        ], JSON_THROW_ON_ERROR);

        $decoded = $codec->decodeAndDenormalize('node', $json);

        self::assertSame('kept_raw', $decoded['Invalid-Key']);
        self::assertSame(['raw' => true], $decoded['orphan_field']);
        self::assertSame('legacy_raw', $decoded['removed_type']);
        self::assertSame('Hello', $decoded['title']);
        self::assertSame(12, $decoded['views']);
        self::assertSame(5.0, $decoded['rating']);
        self::assertTrue($decoded['featured']);
        self::assertSame('hello-world', $decoded['slug']);
        self::assertSame('2026-11-28T13:30:00Z', $decoded['published_at']);
        self::assertSame(['author' => 'Ada', 'tags' => ['php']], $decoded['meta']);
        self::assertSame([1.0, 2.5, 3.0], $decoded['scores']);
        self::assertSame([['type' => 'hero'], ['type' => 'text', 'body' => 'hi']], $decoded['blocks']);
        self::assertSame(9.0, $decoded['trailing_rating']);

        // Multi-value field with scalar/null raw payload falls back to single denormalize.
        $nullMulti = $codec->decodeAndDenormalize('node', '{"scores":null,"trailing_rating":4}');
        self::assertNull($nullMulti['scores']);
        self::assertSame(4.0, $nullMulti['trailing_rating']);
    }

    public function testDecodeRejectsMalformedJsonAndNonObjectRoots(): void
    {
        $codec = new EntityFieldCodec(new InMemoryEntitySchemaRegistry(), FieldTypeRegistry::withBuiltInTypes());

        try {
            $codec->decodeAndDenormalize('node', '{not-json');
            self::fail('Expected EntityException for invalid JSON.');
        } catch (EntityException $e) {
            self::assertStringStartsWith('Failed to decode entity fields JSON:', $e->getMessage());
            $previous = $e->getPrevious();
            self::assertInstanceOf(JsonException::class, $previous);
            self::assertSame($previous->getCode(), $e->getCode());
        }

        foreach ([
            ['123', 'int'],
            ['"scalar"', 'string'],
            ['null', 'null'],
            ['true', 'bool'],
        ] as [$raw, $expectedType]) {
            try {
                $codec->decodeAndDenormalize('node', $raw);
                self::fail(sprintf('Expected EntityException for JSON root %s.', $raw));
            } catch (EntityException $e) {
                self::assertSame(
                    sprintf('Decoded entity fields JSON must be an object/array, got %s.', $expectedType),
                    $e->getMessage(),
                );
            }
        }
    }

    public function testRoundTripAndDenormalize(): void
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'rating', 'float'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'meta', 'json'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'published_at', 'datetime'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'scores', 'float', cardinality: -1));

        $codec = new EntityFieldCodec($registry, FieldTypeRegistry::withBuiltInTypes());

        self::assertSame([], $codec->roundTripAndDenormalize('node', []));

        $result = $codec->roundTripAndDenormalize('node', [
            'rating' => 5.0,
            'meta' => '{"k":"v","slash":"a/b","uni":"æøå"}',
            'published_at' => '2026-11-28T13:30:00Z',
            'scores' => [2.0, 4.5],
        ]);

        self::assertSame(5.0, $result['rating']);
        self::assertSame(['k' => 'v', 'slash' => 'a/b', 'uni' => 'æøå'], $result['meta']);
        self::assertSame('2026-11-28T13:30:00Z', $result['published_at']);
        self::assertSame([2.0, 4.5], $result['scores']);
    }
}
