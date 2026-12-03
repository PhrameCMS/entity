<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Internal;

use JsonException;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Internal\UniqueValueHasher;
use PHPUnit\Framework\TestCase;

final class UniqueValueHasherTest extends TestCase
{
    public function testHashProducesDeterministicSha256DigestsForScalarsAndArrays(): void
    {
        $cases = [
            ['my-slug', hash('sha256', '"my-slug"')],
            ['', hash('sha256', '""')],
            ['https://example.com/æøå', hash('sha256', json_encode('https://example.com/æøå', JSON_THROW_ON_ERROR))],
            [0, hash('sha256', '0')],
            [1, hash('sha256', '1')],
            [-42, hash('sha256', '-42')],
            [1.5, hash('sha256', '1.5')],
            [true, hash('sha256', 'true')],
            [false, hash('sha256', 'false')],
            [null, hash('sha256', 'null')],
            [[], hash('sha256', '[]')],
            [['tag' => 'news', 'rank' => 1], hash('sha256', '{"tag":"news","rank":1}')],
        ];

        foreach ($cases as [$value, $expected]) {
            $first = UniqueValueHasher::hash($value);
            $second = UniqueValueHasher::hash($value);

            self::assertSame($expected, $first);
            self::assertSame($first, $second);
            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $first);
        }
    }

    public function testHashDistinguishesScalarAndCompositeTypes(): void
    {
        $values = [
            'int_one' => 1,
            'string_one' => '1',
            'bool_true' => true,
            'string_true' => 'true',
            'int_zero' => 0,
            'string_zero' => '0',
            'bool_false' => false,
            'string_false' => 'false',
            'empty_string' => '',
            'null_value' => null,
            'float_one_half' => 1.5,
            'string_one_half' => '1.5',
            'empty_array' => [],
            'array_int' => ['a' => 1],
            'array_string' => ['a' => '1'],
        ];

        $hashes = [];
        foreach ($values as $label => $value) {
            $hashes[$label] = UniqueValueHasher::hash($value);
        }

        self::assertCount(
            count($values),
            array_unique($hashes),
            'Distinct scalar and composite types must never collide.',
        );
    }

    public function testHashWrapsJsonExceptionAsEntityException(): void
    {
        $unencodableCases = [
            ['nan', NAN, JSON_ERROR_INF_OR_NAN],
            ['inf', INF, JSON_ERROR_INF_OR_NAN],
            ['neg_inf', -INF, JSON_ERROR_INF_OR_NAN],
            ['invalid_utf8', "\xB1\x31", JSON_ERROR_UTF8],
        ];

        foreach ($unencodableCases as [$label, $value, $expectedCode]) {
            try {
                UniqueValueHasher::hash($value);
                self::fail(sprintf('Expected EntityException for unencodable value "%s".', $label));
            } catch (EntityException $e) {
                $previous = $e->getPrevious();
                self::assertInstanceOf(JsonException::class, $previous);
                self::assertSame(
                    sprintf('Failed to encode unique field value: %s', $previous->getMessage()),
                    $e->getMessage(),
                );
                self::assertSame($expectedCode, $e->getCode());
                self::assertSame($previous->getCode(), $e->getCode());
            }
        }
    }
}
