<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Schema;

use PhrameCms\Entity\Schema\EntityLabelResolver;
use PHPUnit\Framework\TestCase;
use stdClass;

final class EntityLabelResolverTest extends TestCase
{
    public function testResolvesSingleAndCompositePlaceholders(): void
    {
        self::assertSame(
            'Breaking News',
            EntityLabelResolver::resolve('{title}', ['title' => 'Breaking News'], 'ent_1'),
        );

        self::assertSame(
            'Ada Lovelace',
            EntityLabelResolver::resolve(
                '{first_name} {last_name}',
                ['first_name' => 'Ada', 'last_name' => 'Lovelace'],
                'ent_2',
            ),
        );

        self::assertSame(
            'SKU-42 — Mechanical Keyboard',
            EntityLabelResolver::resolve(
                '{sku} — {title}',
                ['sku' => 'SKU-42', 'title' => 'Mechanical Keyboard'],
                'ent_3',
            ),
        );

        self::assertSame(
            'Order #1042',
            EntityLabelResolver::resolve('Order #{order_number}', ['order_number' => 1042], 'ent_4'),
        );
    }

    public function testPartialMissingFieldsCollapseSpacesAndTrimOuterWhitespace(): void
    {
        self::assertSame(
            'Ada',
            EntityLabelResolver::resolve('{first_name} {last_name}', ['first_name' => 'Ada'], 'ent_1'),
        );

        self::assertSame(
            'Lovelace',
            EntityLabelResolver::resolve('{first_name} {last_name}', ['last_name' => 'Lovelace'], 'ent_2'),
        );

        self::assertSame(
            'Ada Lovelace',
            EntityLabelResolver::resolve(
                '   {first_name}   {middle_name}   {last_name}   ',
                ['first_name' => '  Ada ', 'last_name' => '  Lovelace  '],
                'ent_3',
            ),
        );
    }

    public function testAllPlaceholdersMissingOrPunctuationOnlyFallsBackToHeuristicThenId(): void
    {
        // Template renders empty string -> heuristic title -> name -> label -> slug -> id
        self::assertSame(
            'Fallback Title',
            EntityLabelResolver::resolve(
                '{first_name} {last_name}',
                ['title' => 'Fallback Title', 'name' => 'Fallback Name'],
                'ent_1',
            ),
        );

        // Template renders punctuation-only ("—") when all placeholders are empty -> heuristic fallback
        self::assertSame(
            'Widget Name',
            EntityLabelResolver::resolve(
                '{sku} — {code}',
                ['title' => '   ', 'name' => 'Widget Name', 'label' => 'Widget Label'],
                'ent_2',
            ),
        );

        self::assertSame(
            'My Label',
            EntityLabelResolver::resolve(
                '({code}) - {missing}',
                ['name' => '', 'label' => 'My Label', 'slug' => 'my-slug'],
                'ent_3',
            ),
        );

        self::assertSame(
            'my-slug',
            EntityLabelResolver::resolve(
                '{first_name}, {last_name}',
                ['first_name' => '  ', 'last_name' => null, 'slug' => 'my-slug'],
                'ent_4',
            ),
        );

        // All placeholders and fallback fields absent -> id
        self::assertSame(
            'ent_99',
            EntityLabelResolver::resolve('{sku} — {title}', [], 'ent_99'),
        );

        // Null or whitespace-only template -> heuristic then id
        self::assertSame('ent_100', EntityLabelResolver::resolve(null, [], 'ent_100'));
        self::assertSame('ent_101', EntityLabelResolver::resolve('   ', [], 'ent_101'));
        self::assertSame('Fallback Slug', EntityLabelResolver::resolve(null, ['slug' => 'Fallback Slug'], 'ent_102'));
    }

    public function testNonEmptyPlaceholderValueAndStaticTemplatesDoNotSpuriouslyFallBack(): void
    {
        // A placeholder that actually resolves to punctuation is non-empty and must be preserved
        self::assertSame(
            '---',
            EntityLabelResolver::resolve('{divider}', ['divider' => '---', 'title' => 'Other'], 'ent_1'),
        );

        // Static text with zero placeholders
        self::assertSame(
            'Static Label',
            EntityLabelResolver::resolve('Static Label', ['title' => 'Other'], 'ent_2'),
        );

        // Template with alphanumeric literal text and missing placeholder keeps literal text
        self::assertSame(
            'Order #',
            EntityLabelResolver::resolve('Order #{order_number}', ['title' => 'Other'], 'ent_3'),
        );

        // Zero string/int value is non-empty (must not be treated as empty)
        self::assertSame(
            '0',
            EntityLabelResolver::resolve('{count}', ['count' => 0, 'title' => 'Other'], 'ent_4'),
        );
        self::assertSame(
            '0',
            EntityLabelResolver::resolve(null, ['title' => '0'], 'ent_5'),
        );
    }

    public function testMetadataPlaceholdersAndFieldPrecedence(): void
    {
        self::assertSame(
            'Item #ent_42 (content/article — published)',
            EntityLabelResolver::resolve(
                'Item #{id} ({entity_type}/{bundle} — {state})',
                [],
                id: 'ent_42',
                entityType: 'content',
                bundle: 'article',
                state: 'published',
            ),
        );

        // Field value takes precedence over built-in metadata key of the same name
        self::assertSame(
            'CA / custom-bundle / ent_42',
            EntityLabelResolver::resolve(
                '{state} / {bundle} / {id}',
                ['state' => 'CA', 'bundle' => 'custom-bundle'],
                id: 'ent_42',
                entityType: 'location',
                bundle: 'address',
                state: 'draft',
            ),
        );

        // Missing optional metadata resolves cleanly to empty string
        self::assertSame(
            'ent_42',
            EntityLabelResolver::resolve('{entity_type} {bundle} {state} {id}', [], id: 'ent_42'),
        );
    }

    public function testScalarArrayAndNonScalarFormatting(): void
    {
        $fields = [
            'str' => 'Hello',
            'int_val' => 42,
            'float_val' => 3.5,
            'bool_true' => true,
            'bool_false' => false,
            'tags' => ['php', '  cms  ', '', 8, 9.5, true, false, null, ['nested']],
            'assoc' => ['key' => 'value'],
            'empty_list' => [],
            'obj' => new stdClass(),
            'nullable' => null,
        ];

        self::assertSame(
            'Hello | 42 | 3.5 | true | false | php, cms, 8, 9.5, true, false',
            EntityLabelResolver::resolve(
                '{str} | {int_val} | {float_val} | {bool_true} | {bool_false} | {tags} {assoc} {empty_list} {obj} {nullable}',
                $fields,
                'ent_1',
            ),
        );

        // Non-scalar heuristic field is skipped in favor of next valid fallback
        self::assertSame(
            'ent_2',
            EntityLabelResolver::resolve(
                null,
                ['title' => ['nested' => 'x'], 'name' => new stdClass(), 'label' => [], 'slug' => null],
                'ent_2',
            ),
        );
    }

    public function testUnknownAndMalformedBracesAreHandledSafelyWithoutErrors(): void
    {
        self::assertSame(
            'Hello {Bad} {123} {} {unclosed unopened} {a-b} {a.b}',
            EntityLabelResolver::resolve(
                '{title} {unknown_field} {Bad} {123} {} {unclosed unopened} {a-b} {a.b}',
                ['title' => 'Hello'],
                'ent_1',
            ),
        );

        // Double braces: inner valid placeholder resolves, outer braces stay literal
        self::assertSame(
            '{Hello}',
            EntityLabelResolver::resolve('{{title}}', ['title' => 'Hello'], 'ent_2'),
        );
    }
}
