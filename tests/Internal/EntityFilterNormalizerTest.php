<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Internal;

use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Internal\EntityFilterNormalizer;
use PHPUnit\Framework\TestCase;

final class EntityFilterNormalizerTest extends TestCase
{
    public function testNormalizeSupportsScalarsListsAndOperatorAliases(): void
    {
        self::assertSame([['=', 'published']], EntityFilterNormalizer::normalize('published', 'state'));
        self::assertSame([['=', null]], EntityFilterNormalizer::normalize(null, 'title'));
        self::assertSame([['=', 42]], EntityFilterNormalizer::normalize(42, 'views'));
        self::assertSame([['in', ['a', 'b']]], EntityFilterNormalizer::normalize(['a', 'b'], 'slug'));
        self::assertSame([['in', []]], EntityFilterNormalizer::normalize([], 'slug'));

        $normalized = EntityFilterNormalizer::normalize([
            ' = ' => 'a',
            ' EQ ' => 'b',
            '!=' => 'c',
            ' NeQ ' => 'd',
            '<' => 1,
            ' LT ' => 2,
            '<=' => 3,
            ' lte ' => 4,
            '>' => 5,
            ' GT ' => 6,
            '>=' => 7,
            ' GtE ' => 8,
            ' IN ' => ['x', 'y'],
            ' Contains ' => 'needle',
        ], 'title');

        self::assertSame([
            ['=', 'a'],
            ['=', 'b'],
            ['!=', 'c'],
            ['!=', 'd'],
            ['<', 1],
            ['<', 2],
            ['<=', 3],
            ['<=', 4],
            ['>', 5],
            ['>', 6],
            ['>=', 7],
            ['>=', 8],
            ['in', ['x', 'y']],
            ['contains', 'needle'],
        ], $normalized);
    }

    public function testNormalizeAllValidatesEveryFilterEntry(): void
    {
        $all = EntityFilterNormalizer::normalizeAll([
            'state' => 'published',
            'views' => ['gte' => 10, 'lt' => 100],
            'tags' => ['news', 'php'],
        ]);

        self::assertSame([
            'state' => [['=', 'published']],
            'views' => [['>=', 10], ['<', 100]],
            'tags' => [['in', ['news', 'php']]],
        ], $all);

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Unsupported filter operator "regex" on field "title".');

        EntityFilterNormalizer::normalizeAll([
            'state' => 'published',
            'title' => ['regex' => '^hello'],
        ]);
    }

    public function testNormalizeRejectsNonArrayInOperand(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Filter operator "in" on field "state" requires an array.');

        EntityFilterNormalizer::normalize(['in' => 'published'], 'state');
    }

    public function testNormalizeRejectsNonStringContainsOperand(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Filter operator "contains" on field "title" requires a string operand, got int.');

        EntityFilterNormalizer::normalize(['contains' => 123], 'title');
    }

    public function testNormalizeRejectsUnsupportedOperator(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Unsupported filter operator "like" on field "title".');

        EntityFilterNormalizer::normalize(['like' => '%foo%'], 'title');
    }
}
