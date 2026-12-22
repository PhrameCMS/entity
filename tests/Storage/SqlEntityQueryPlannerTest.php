<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Storage;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Storage\DatabaseEntityFieldIndex;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Entity\Storage\SqlEntityQueryPlanner;
use PhrameCms\Entity\Workflow\WorkflowState;

final class SqlEntityQueryPlannerTest extends TestCase
{
    public function testValueColumnForTypeMapsAllSupportedTypesAndRejectsUnsupported(): void
    {
        self::assertSame('value_string', DatabaseEntityFieldIndex::valueColumnForType('string'));
        self::assertSame('value_string', DatabaseEntityFieldIndex::valueColumnForType('slug'));
        self::assertSame('value_string', DatabaseEntityFieldIndex::valueColumnForType('url'));
        self::assertSame('value_string', DatabaseEntityFieldIndex::valueColumnForType('email'));
        self::assertSame('value_string', DatabaseEntityFieldIndex::valueColumnForType('color'));
        self::assertSame('value_string', DatabaseEntityFieldIndex::valueColumnForType('datetime'));
        self::assertSame('value_string', DatabaseEntityFieldIndex::valueColumnForType('entity_reference'));
        self::assertSame('value_int', DatabaseEntityFieldIndex::valueColumnForType('integer'));
        self::assertSame('value_float', DatabaseEntityFieldIndex::valueColumnForType('float'));
        self::assertSame('value_bool', DatabaseEntityFieldIndex::valueColumnForType('boolean'));
        self::assertNull(DatabaseEntityFieldIndex::valueColumnForType('text'));
        self::assertNull(DatabaseEntityFieldIndex::valueColumnForType('json'));
        self::assertNull(DatabaseEntityFieldIndex::valueColumnForType('custom'));
    }

    public function testPlansIndexedQueriesOnUrlEmailAndColorFields(): void
    {
        $storages = [
            'website' => new FieldStorageDefinition('content', 'website', 'url', settings: ['indexed' => true, 'maxLength' => 255]),
            'contact_email' => new FieldStorageDefinition('content', 'contact_email', 'email', settings: ['indexed' => true, 'maxLength' => 255]),
            'accent_color' => new FieldStorageDefinition('content', 'accent_color', 'color', settings: ['indexed' => true]),
        ];

        $query = new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: [
                'website' => ['contains' => 'phramecms.dev'],
                'contact_email' => 'team@phramecms.dev',
                'accent_color' => ['in' => ['#00ff88', '#aabbcc']],
            ],
            sort: [
                ['field' => 'accent_color', 'direction' => 'asc'],
            ],
        );

        $plan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'sqlite', $storages);
        self::assertNotNull($plan);
        self::assertStringContainsString('LOWER(f0."value_string") LIKE ? ESCAPE \'!\'', $plan->countSql);
        self::assertStringContainsString('f1."value_string" = ?', $plan->countSql);
        self::assertStringContainsString('f2."value_string" IN (?, ?)', $plan->countSql);
        self::assertStringContainsString('s0."value_string" ASC', $plan->selectSql);
        self::assertSame(
            [
                'content', 'article',
                'content', 'article', 'website', '%phramecms.dev%',
                'content', 'article', 'contact_email', 'team@phramecms.dev',
                'content', 'article', 'accent_color', '#00ff88', '#aabbcc',
            ],
            $plan->countParams,
        );
    }

    public function testNormalizesDatetimeFilterOperandsToFixedWidthUtcMicroseconds(): void
    {
        $storages = [
            'published_at' => new FieldStorageDefinition('content', 'published_at', 'datetime', settings: ['indexed' => true]),
        ];

        $query = new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: [
                'published_at' => [
                    'eq' => '2026-01-01T14:00:00+02:00',
                    'neq' => '2026-01-01t12:00:00.5z',
                    'lt' => '2026-01-01T12:00:00.12Z',
                    'lte' => '2026-01-01T12:00:00.500Z',
                    'gt' => '2026-01-01T12:00:00Z',
                    'gte' => '2026-01-01T12:00:00.1Z',
                    'in' => ['2026-01-01T14:00:00+02:00', '2026-01-01t12:00:00.120z'],
                ],
            ],
            sort: [['field' => 'published_at', 'direction' => 'asc']],
        );

        $plan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'sqlite', $storages);
        self::assertNotNull($plan);
        self::assertSame(
            [
                'content', 'article',
                'content', 'article', 'published_at', '2026-01-01T12:00:00.000000Z',
                'content', 'article', 'published_at', '2026-01-01T12:00:00.500000Z',
                'content', 'article', 'published_at', '2026-01-01T12:00:00.120000Z',
                'content', 'article', 'published_at', '2026-01-01T12:00:00.500000Z',
                'content', 'article', 'published_at', '2026-01-01T12:00:00.000000Z',
                'content', 'article', 'published_at', '2026-01-01T12:00:00.100000Z',
                'content', 'article', 'published_at', '2026-01-01T12:00:00.000000Z', '2026-01-01T12:00:00.120000Z',
            ],
            $plan->countParams,
        );

        // Non-datetime string on eq/neq yields constant false/true predicates.
        $invalidEqPlan = SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['published_at' => ['eq' => 'not-a-date']]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        );
        self::assertNotNull($invalidEqPlan);
        self::assertStringContainsString('1 = 0', $invalidEqPlan->countSql);

        $invalidNeqPlan = SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['published_at' => ['neq' => 'not-a-date']]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        );
        self::assertNotNull($invalidNeqPlan);
        self::assertStringContainsString('1 = 1', $invalidNeqPlan->countSql);

        // contains on datetime falls back to PHP to evaluate against the public RFC 3339 representation.
        $containsPlan = SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['published_at' => ['contains' => '2026-01-01']]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        );
        self::assertNull($containsPlan);
    }

    public function testPlansPortableSqlAcrossSqlitePgsqlAndMysqlDrivers(): void
    {
        $storages = [
            'title' => new FieldStorageDefinition('content', 'title', 'string', settings: ['indexed' => true]),
            'views' => new FieldStorageDefinition('content', 'views', 'integer', settings: ['indexed' => true]),
            'rating' => new FieldStorageDefinition('content', 'rating', 'float', settings: ['indexed' => true]),
            'featured' => new FieldStorageDefinition('content', 'featured', 'boolean', settings: ['indexed' => true]),
            'tags' => new FieldStorageDefinition('content', 'tags', 'string', cardinality: -1, settings: ['indexed' => true]),
        ];

        $query = new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: [
                'featured' => true,
                'views' => ['>=' => 10, '<' => 100],
                'tags' => ['in' => ['php', 'cms']],
                'createdBy' => ['!=' => 'bot'],
            ],
            sort: [
                ['field' => 'views', 'direction' => 'desc'],
                ['field' => 'views', 'direction' => 'asc'], // duplicate join reuse
                ['field' => 'rating', 'direction' => 'asc'],
                ['field' => 'createdAt', 'direction' => 'desc'],
            ],
            limit: 15,
            offset: 30,
            state: WorkflowState::Published,
        );

        $pgPlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'pgsql', $storages);
        self::assertNotNull($pgPlan);
        self::assertStringContainsString('FROM "phrame_entities" AS e', $pgPlan->countSql);
        self::assertStringContainsString('EXISTS (SELECT 1 FROM "phrame_entity_field_index" AS f0', $pgPlan->countSql);
        self::assertStringContainsString('LEFT JOIN "phrame_entity_field_index" AS s0', $pgPlan->selectSql);
        self::assertStringContainsString('LEFT JOIN "phrame_entity_field_index" AS s1', $pgPlan->selectSql);
        self::assertStringNotContainsString('AS s2', $pgPlan->selectSql);
        self::assertStringContainsString('CASE WHEN s0."value_int" IS NULL THEN 1 ELSE 0 END ASC, s0."value_int" DESC', $pgPlan->selectSql);
        self::assertStringContainsString('CASE WHEN s1."value_float" IS NULL THEN 0 ELSE 1 END ASC, s1."value_float" ASC', $pgPlan->selectSql);
        self::assertStringContainsString('e."created_at" COLLATE "C" DESC, e."id" COLLATE "C" ASC LIMIT ? OFFSET ?', $pgPlan->selectSql);
        self::assertStringContainsString('f3."value_string" COLLATE "C" IN (?, ?)', $pgPlan->countSql);
        self::assertStringContainsString('e."created_by" COLLATE "C" != ?', $pgPlan->countSql);
        self::assertSame(
            [
                'content', 'article', 'published',
                'content', 'article', 'featured', true,
                'content', 'article', 'views', 10,
                'content', 'article', 'views', 100,
                'content', 'article', 'tags', 'php', 'cms',
                'bot',
            ],
            $pgPlan->countParams,
        );
        self::assertSame(
            [
                'content', 'article', 'views',
                'content', 'article', 'rating',
                ...$pgPlan->countParams,
                15,
                30,
            ],
            $pgPlan->selectParams,
        );

        // MySQL/MariaDB uses backtick identifier quoting and CAST(... AS BINARY) for case-sensitive string parity
        $mysqlPlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'mysql', $storages);
        self::assertNotNull($mysqlPlan);
        self::assertStringContainsString('FROM `phrame_entities` AS e', $mysqlPlan->countSql);
        self::assertStringContainsString('FROM `phrame_entity_field_index` AS f0', $mysqlPlan->countSql);
        self::assertStringContainsString('CAST(f3.`value_string` AS BINARY) IN (CAST(? AS BINARY), CAST(? AS BINARY))', $mysqlPlan->countSql);
        self::assertStringContainsString('CAST(e.`created_by` AS BINARY) != CAST(? AS BINARY)', $mysqlPlan->countSql);
        self::assertStringContainsString('s0.`value_int` DESC', $mysqlPlan->selectSql);
        self::assertStringContainsString('CAST(e.`created_at` AS BINARY) DESC, CAST(e.`id` AS BINARY) ASC LIMIT ? OFFSET ?', $mysqlPlan->selectSql);
    }

    public function testPlansBaseAndIndexedStringPredicatesAcrossSqlitePgsqlAndMysql(): void
    {
        $storages = [
            'title' => new FieldStorageDefinition('content', 'title', 'string', settings: ['indexed' => true]),
        ];

        $query = new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: [
                'id' => 'ent_1',
                'createdBy' => ['in' => ['usr_1', 'usr_2']],
                'createdAt' => ['>=' => '2026-01-01T00:00:00Z', '<' => '2026-12-31T00:00:00Z'],
                'title' => ['=' => 'Alpha', '<' => 'Zeta'],
            ],
            sort: [['field' => 'title', 'direction' => 'asc']],
            limit: 10,
            offset: 0,
        );

        $sqlitePlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'sqlite', $storages);
        self::assertNotNull($sqlitePlan);
        self::assertStringContainsString('e."id" = ?', $sqlitePlan->countSql);
        self::assertStringContainsString('e."created_by" IN (?, ?)', $sqlitePlan->countSql);
        self::assertStringContainsString('e."created_at" >= ?', $sqlitePlan->countSql);
        self::assertStringContainsString('e."created_at" < ?', $sqlitePlan->countSql);
        self::assertStringContainsString('s0."value_string" ASC, e."id" ASC', $sqlitePlan->selectSql);
        self::assertSame(
            [
                'content', 'article',
                'ent_1',
                'usr_1', 'usr_2',
                '2026-01-01T00:00:00.000000Z', '2026-12-31T00:00:00.000000Z',
                'content', 'article', 'title', 'Alpha',
                'content', 'article', 'title', 'Zeta',
            ],
            $sqlitePlan->countParams,
        );

        $pgPlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'pgsql', $storages);
        self::assertNotNull($pgPlan);
        self::assertStringContainsString('e."id" COLLATE "C" = ?', $pgPlan->countSql);
        self::assertStringContainsString('e."created_by" COLLATE "C" IN (?, ?)', $pgPlan->countSql);
        self::assertStringContainsString('e."created_at" COLLATE "C" >= ?', $pgPlan->countSql);
        self::assertStringContainsString('f0."value_string" COLLATE "C" = ?', $pgPlan->countSql);
        self::assertStringContainsString('f1."value_string" COLLATE "C" < ?', $pgPlan->countSql);
        self::assertStringContainsString('s0."value_string" COLLATE "C" ASC, e."id" COLLATE "C" ASC', $pgPlan->selectSql);

        $mysqlPlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'mysql', $storages);
        self::assertNotNull($mysqlPlan);
        self::assertStringContainsString('CAST(e.`id` AS BINARY) = CAST(? AS BINARY)', $mysqlPlan->countSql);
        self::assertStringContainsString('CAST(e.`created_by` AS BINARY) IN (CAST(? AS BINARY), CAST(? AS BINARY))', $mysqlPlan->countSql);
        self::assertStringContainsString('CAST(e.`created_at` AS BINARY) >= CAST(? AS BINARY)', $mysqlPlan->countSql);
        self::assertStringContainsString('CAST(f0.`value_string` AS BINARY) = CAST(? AS BINARY)', $mysqlPlan->countSql);
        self::assertStringContainsString('CAST(f1.`value_string` AS BINARY) < CAST(? AS BINARY)', $mysqlPlan->countSql);
        self::assertStringContainsString('CAST(s0.`value_string` AS BINARY) ASC, CAST(e.`id` AS BINARY) ASC', $mysqlPlan->selectSql);

        // Non-string base column range operand compiles to always-false predicate
        $badRangePlan = SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['createdAt' => ['<' => 123]]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        );
        self::assertNotNull($badRangePlan);
        self::assertStringContainsString('AND 1 = 0', $badRangePlan->countSql);
    }

    public function testPlansContainsPredicatesAcrossSqlitePgsqlAndMysql(): void
    {
        $storages = [
            'title' => new FieldStorageDefinition('content', 'title', 'string', settings: ['indexed' => true]),
        ];

        $query = new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: [
                'createdBy' => ['contains' => 'Cafe_1!%'],
                'title' => ['contains' => 'CAFE'],
            ],
        );

        $expectedParams = [
            'content', 'article',
            '%cafe!_1!!!%%',
            'content', 'article', 'title', '%cafe%',
        ];

        $sqlitePlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'sqlite', $storages);
        self::assertNotNull($sqlitePlan);
        self::assertStringContainsString("LOWER(e.\"created_by\") LIKE ? ESCAPE '!'", $sqlitePlan->countSql);
        self::assertStringContainsString("LOWER(f0.\"value_string\") LIKE ? ESCAPE '!'", $sqlitePlan->countSql);
        self::assertStringNotContainsString('AS BINARY', $sqlitePlan->countSql);
        self::assertSame($expectedParams, $sqlitePlan->countParams);

        $pgPlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'pgsql', $storages);
        self::assertNotNull($pgPlan);
        self::assertStringContainsString("LOWER(e.\"created_by\") LIKE ? ESCAPE '!'", $pgPlan->countSql);
        self::assertStringContainsString("LOWER(f0.\"value_string\") LIKE ? ESCAPE '!'", $pgPlan->countSql);
        self::assertStringNotContainsString('AS BINARY', $pgPlan->countSql);
        self::assertSame($expectedParams, $pgPlan->countParams);

        // MySQL/MariaDB wraps LOWER(...) and parameter in CAST(... AS BINARY) to preserve diacritic sensitivity
        $mysqlPlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'mysql', $storages);
        self::assertNotNull($mysqlPlan);
        self::assertStringContainsString("CAST(LOWER(e.`created_by`) AS BINARY) LIKE CAST(? AS BINARY) ESCAPE '!'", $mysqlPlan->countSql);
        self::assertStringContainsString("CAST(LOWER(f0.`value_string`) AS BINARY) LIKE CAST(? AS BINARY) ESCAPE '!'", $mysqlPlan->countSql);
        self::assertSame($expectedParams, $mysqlPlan->countParams);
    }

    public function testReturnsNullForNonIndexedMixedMultiValueSortOrNonAsciiContains(): void
    {
        $storages = [
            'title' => new FieldStorageDefinition('content', 'title', 'string', settings: ['indexed' => true]),
            'summary' => new FieldStorageDefinition('content', 'summary', 'string'),
            'body' => new FieldStorageDefinition('content', 'body', 'text', settings: ['indexed' => true]),
            'tags' => new FieldStorageDefinition('content', 'tags', 'string', cardinality: -1, settings: ['indexed' => true]),
        ];

        // Non-indexed filter
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['title' => 'A', 'summary' => 'B']),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));

        // Non-indexable type filter (text even when indexed: true)
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['body' => 'hello']),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));

        // Unknown filter field
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['unknown_field' => 'x']),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));

        // Non-indexed sort
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', sort: [['field' => 'summary', 'direction' => 'asc']]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));

        // Unknown sort field
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', sort: [['field' => 'missing', 'direction' => 'asc']]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));

        // Multi-value sort falls back to preserve PHP JSON array sort parity
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', sort: [['field' => 'tags', 'direction' => 'asc']]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));

        // Multi-value null equality / inequality / IN-with-null / array equality fall back
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['tags' => null]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['tags' => ['!=' => null]]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['tags' => ['in' => ['a', null]]]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['tags' => ['=' => ['a', 'b']]]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['tags' => ['!=' => ['a', 'b']]]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));

        // Non-ASCII contains falls back for UTF-8 case-folding parity
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['title' => ['contains' => 'café']]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));
        self::assertNull(SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: ['created_by' => ['contains' => 'ø']]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        ));
    }

    public function testPlansEdgeCasePredicatesAndTypeCoercions(): void
    {
        $storages = [
            'title' => new FieldStorageDefinition('content', 'title', 'string', settings: ['indexed' => true]),
            'views' => new FieldStorageDefinition('content', 'views', 'integer', settings: ['indexed' => true]),
            'rating' => new FieldStorageDefinition('content', 'rating', 'float', settings: ['indexed' => true]),
            'featured' => new FieldStorageDefinition('content', 'featured', 'boolean', settings: ['indexed' => true]),
            'tags' => new FieldStorageDefinition('content', 'tags', 'string', cardinality: -1, settings: ['indexed' => true]),
        ];

        // Type mismatches & special edge cases produce exact predicates
        $plan1 = SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: [
                'id' => 123, // non-string on base column => 1 = 0
                'state' => ['!=' => 123, 'contains' => ''], // 1 = 1
                'created_by' => ['<' => 10, 'in' => [1, 2]], // 1 = 0
                'updated_by' => ['contains' => 'A!%_b'], // escaped LIKE
            ]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        );
        self::assertNotNull($plan1);
        self::assertStringContainsString('1 = 0', $plan1->countSql);
        self::assertStringContainsString('1 = 1', $plan1->countSql);
        self::assertStringContainsString("LOWER(e.\"updated_by\") LIKE ? ESCAPE '!'", $plan1->countSql);
        self::assertContains('%a!!!%!_b%', $plan1->countParams);

        // Integer/float/bool/null edge cases
        $plan2 = SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: [
                'views' => ['=' => 10.0, '!=' => 'ten', '<' => 20.5, '>' => 5.2, 'contains' => '1'],
                'rating' => ['=' => 4, '<=' => 4.5, 'in' => [null]],
                'featured' => ['<' => true, '!=' => 'not-bool'],
                'title' => ['=' => null, '!=' => null, 'in' => ['a', null], 'contains' => ''],
                'tags' => ['>' => 'a'], // comparison on multi-value => 1 = 0
            ]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        );
        self::assertNotNull($plan2);
        self::assertContains(10, $plan2->countParams);
        self::assertContains(20, $plan2->countParams);
        self::assertContains(6, $plan2->countParams);
        self::assertContains(4.0, $plan2->countParams);
        self::assertContains(4.5, $plan2->countParams);
        self::assertStringContainsString('OR NOT EXISTS', $plan2->countSql);

        // Out-of-int-range float comparison (including exact (float) PHP_INT_MAX = 2^63) on integer field
        $plan3 = SqlEntityQueryPlanner::plan(
            new EntityQuery('content', 'article', filters: [
                'views' => ['>' => -1e30, '<' => 1e30, '=' => (float) PHP_INT_MAX, '<=' => (float) PHP_INT_MAX, '>=' => (float) PHP_INT_MAX],
            ]),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        );
        self::assertNotNull($plan3);
        self::assertStringContainsString('EXISTS (SELECT 1 FROM "phrame_entity_field_index"', $plan3->countSql);
        self::assertStringContainsString('1 = 0', $plan3->countSql);

        // Invalid table identifiers rejected directly by planner
        try {
            SqlEntityQueryPlanner::plan(
                new EntityQuery('content', 'article'),
                'bad-table',
                'phrame_entity_field_index',
                'sqlite',
                $storages,
            );
            self::fail('Expected EntityException for invalid entities table name.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        try {
            SqlEntityQueryPlanner::plan(
                new EntityQuery('content', 'article'),
                'phrame_entities',
                'bad-index',
                'sqlite',
                $storages,
            );
            self::fail('Expected EntityException for invalid field index table name.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        // Invalid filter operators/operands throw EntityException even when combined with an unindexed field
        foreach ([
            ['title' => ['regex' => '.*']],
            ['title' => ['contains' => 123]],
            ['title' => ['in' => 'not-an-array']],
            ['body' => 'unindexed', 'title' => ['regex' => '.*']],
            ['body' => 'unindexed', 'title' => ['in' => 'not-an-array']],
            ['body' => 'unindexed', 'title' => ['contains' => 42]],
        ] as $badFilter) {
            try {
                SqlEntityQueryPlanner::plan(
                    new EntityQuery('content', 'article', filters: $badFilter),
                    'phrame_entities',
                    'phrame_entity_field_index',
                    'sqlite',
                    $storages,
                );
                self::fail('Expected EntityException for invalid filter.');
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        // Base-column filters and sorts always target the base entity table columns.
        $baseColumnPlan = SqlEntityQueryPlanner::plan(
            new EntityQuery(
                entityType: 'content',
                bundle: 'article',
                filters: ['state' => 'published', 'created_by' => ['in' => ['usr_1', 'usr_2']]],
                sort: [['field' => 'state', 'direction' => 'asc']],
            ),
            'phrame_entities',
            'phrame_entity_field_index',
            'sqlite',
            $storages,
        );
        self::assertNotNull($baseColumnPlan);
        self::assertStringContainsString('e."state" = ?', $baseColumnPlan->countSql);
        self::assertStringContainsString('e."created_by" IN (?, ?)', $baseColumnPlan->countSql);
        self::assertStringContainsString('ORDER BY e."state" ASC', $baseColumnPlan->selectSql);
    }

    public function testRepositoryExecutesSqlPushdownPathAndShortCircuitsOnSqlDriver(): void
    {
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);
        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'views', 'integer', settings: ['indexed' => true]));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'views', 'Views'));

        $memory = new InMemoryConnection();
        $installer = new EntitySchemaInstaller($memory);
        $installer->install();

        $fakeSqlConnection = new class ($memory) implements ConnectionInterface {
            /** @var list<array{sql: string, params: array<int|string, mixed>}> */
            public array $calls = [];

            /** @var list<list<array<string, mixed>>> */
            public array $responses = [];

            public ?QueryException $throwOnSelect = null;

            public function __construct(private readonly InMemoryConnection $memory) {}

            public function driverName(): string
            {
                return 'sqlite';
            }

            public function select(string $sql, array $params = []): array
            {
                $this->calls[] = ['sql' => $sql, 'params' => $params];

                if ($this->throwOnSelect !== null) {
                    throw $this->throwOnSelect;
                }

                return array_shift($this->responses) ?? [];
            }

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function lastInsertId(?string $name = null): string
            {
                return '0';
            }

            public function beginTransaction(): void
            {
                $this->memory->beginTransaction();
            }

            public function commit(): void
            {
                $this->memory->commit();
            }

            public function rollback(): void
            {
                $this->memory->rollback();
            }

            public function inTransaction(): bool
            {
                return $this->memory->inTransaction();
            }

            public function transactional(callable $callback): mixed
            {
                return $this->memory->transactional($callback);
            }

            public function afterCommit(callable $callback): void
            {
                $this->memory->afterCommit($callback);
            }

            public function query(): QueryBuilderInterface
            {
                return $this->memory->query();
            }

            public function schema(): SchemaBuilderInterface
            {
                return $this->memory->schema();
            }
        };

        $repository = new DatabaseEntityRepository(
            connection: $fakeSqlConnection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            schemaInstaller: $installer,
        );

        // 1. SQL pushdown executes COUNT(*) then paginated SELECT and hydrates only returned page
        $fakeSqlConnection->responses = [
            [['aggregate_count' => 10]],
            [[
                'id' => 'ent_7',
                'entity_type' => 'content',
                'bundle' => 'article',
                'revision_id' => 'rev_7',
                'state' => 'published',
                'fields' => '{"views":70}',
                'created_at' => '2026-11-23T10:00:00.000000Z',
                'updated_at' => '2026-11-23T10:00:00.000000Z',
                'created_by' => 'usr_1',
                'updated_by' => 'usr_1',
            ]],
        ];

        $page = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['views' => ['>=' => 50]],
            sort: [['field' => 'views', 'direction' => 'desc']],
            limit: 1,
            offset: 2,
        ));

        self::assertSame(10, $page->total);
        self::assertCount(1, $page->items);
        self::assertSame('ent_7', $page->items[0]->id);
        self::assertSame(70, $page->items[0]->fields['views']);
        self::assertCount(2, $fakeSqlConnection->calls);
        self::assertStringContainsString('COUNT(*)', $fakeSqlConnection->calls[0]['sql']);
        self::assertStringContainsString('LIMIT ? OFFSET ?', $fakeSqlConnection->calls[1]['sql']);

        // 2. Short-circuit when total === 0 (only COUNT(*) runs)
        $fakeSqlConnection->calls = [];
        $fakeSqlConnection->responses = [[['aggregate_count' => 0]]];
        $empty = $repository->list(new EntityQuery('content', 'article', filters: ['views' => 999]));
        self::assertSame(0, $empty->total);
        self::assertSame([], $empty->items);
        self::assertCount(1, $fakeSqlConnection->calls);

        // 3. Short-circuit when offset >= total (only COUNT(*) runs)
        $fakeSqlConnection->calls = [];
        $fakeSqlConnection->responses = [[['aggregate_count' => 3]]];
        $beyond = $repository->list(new EntityQuery('content', 'article', limit: 5, offset: 3));
        self::assertSame(3, $beyond->total);
        self::assertSame([], $beyond->items);
        self::assertCount(1, $fakeSqlConnection->calls);

        // 4. Invalid COUNT(*) payload throws EntityException
        $fakeSqlConnection->responses = [[['aggregate_count' => 'not-numeric']]];
        try {
            $repository->list(new EntityQuery('content', 'article'));
            self::fail('Expected EntityException for non-numeric COUNT(*).');
        } catch (EntityException $e) {
            self::assertStringContainsString('Unexpected COUNT(*)', $e->getMessage());
        }

        // 5. DatabaseException from select() is wrapped into EntityException
        $fakeSqlConnection->throwOnSelect = new QueryException('SQL failed');
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('SQL failed');
        $repository->list(new EntityQuery('content', 'article'));
    }

    public function testPlansAnyOfOrFilterGroupsAcrossSqlitePgsqlAndMysqlAndFallsBackWhenUnindexed(): void
    {
        $storages = [
            'common_name' => new FieldStorageDefinition('species', 'common_name', 'string', settings: ['indexed' => true]),
            'scientific_name' => new FieldStorageDefinition('species', 'scientific_name', 'string', settings: ['indexed' => true]),
            'conservation_status' => new FieldStorageDefinition('species', 'conservation_status', 'string', settings: ['indexed' => true]),
            'max_height_m' => new FieldStorageDefinition('species', 'max_height_m', 'integer', settings: ['indexed' => true]),
            'notes' => new FieldStorageDefinition('species', 'notes', 'text'),
            'summary' => new FieldStorageDefinition('species', 'summary', 'string'),
        ];

        $query = new EntityQuery(
            entityType: 'species',
            bundle: 'tree',
            filters: ['conservation_status' => ['!=' => 'EX']],
            sort: [['field' => 'max_height_m', 'direction' => 'desc']],
            limit: 10,
            offset: 5,
            state: WorkflowState::Published,
            anyOf: [
                [
                    'common_name' => ['contains' => 'oak'],
                    'max_height_m' => ['gte' => 20],
                ],
                [
                    'scientific_name' => ['contains' => 'quercus'],
                ],
                [
                    'created_by' => 'botanist',
                ],
            ],
        );

        $sqlitePlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'sqlite', $storages);
        self::assertNotNull($sqlitePlan);
        self::assertStringContainsString(
            'AND ((EXISTS (SELECT 1 FROM "phrame_entity_field_index" AS f1 WHERE f1."entity_id" = e."id" AND f1."entity_type" = ? AND f1."bundle" = ? AND f1."field_name" = ? AND LOWER(f1."value_string") LIKE ? ESCAPE \'!\') AND EXISTS (SELECT 1 FROM "phrame_entity_field_index" AS f2 WHERE f2."entity_id" = e."id" AND f2."entity_type" = ? AND f2."bundle" = ? AND f2."field_name" = ? AND f2."value_int" >= ?)) OR (EXISTS (SELECT 1 FROM "phrame_entity_field_index" AS f3 WHERE f3."entity_id" = e."id" AND f3."entity_type" = ? AND f3."bundle" = ? AND f3."field_name" = ? AND LOWER(f3."value_string") LIKE ? ESCAPE \'!\')) OR (e."created_by" = ?))',
            $sqlitePlan->countSql,
        );
        self::assertSame(
            [
                'species', 'tree', 'published',
                'species', 'tree', 'conservation_status', 'EX',
                'species', 'tree', 'common_name', '%oak%',
                'species', 'tree', 'max_height_m', 20,
                'species', 'tree', 'scientific_name', '%quercus%',
                'botanist',
            ],
            $sqlitePlan->countParams,
        );
        self::assertSame(
            [
                'species', 'tree', 'max_height_m',
                ...$sqlitePlan->countParams,
                10,
                5,
            ],
            $sqlitePlan->selectParams,
        );

        $pgPlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'pgsql', $storages);
        self::assertNotNull($pgPlan);
        self::assertStringContainsString('OR (e."created_by" COLLATE "C" = ?))', $pgPlan->countSql);

        $mysqlPlan = SqlEntityQueryPlanner::plan($query, 'phrame_entities', 'phrame_entity_field_index', 'mysql', $storages);
        self::assertNotNull($mysqlPlan);
        self::assertStringContainsString('OR (CAST(e.`created_by` AS BINARY) = CAST(? AS BINARY)))', $mysqlPlan->countSql);

        // Any branch targeting an unindexed field, text field, unknown field, or non-ASCII contains falls back to PHP.
        foreach ([
            'unindexed_string' => [['common_name' => 'Oak'], ['summary' => 'tall']],
            'text_field' => [['common_name' => 'Oak'], ['notes' => ['contains' => 'coastal']]],
            'unknown_field' => [['common_name' => 'Oak'], ['nonexistent' => 'x']],
            'non_ascii_contains' => [['common_name' => ['contains' => 'oak']], ['scientific_name' => ['contains' => 'chêne']]],
        ] as $case => $anyOf) {
            self::assertNull(
                SqlEntityQueryPlanner::plan(
                    new EntityQuery('species', 'tree', anyOf: $anyOf),
                    'phrame_entities',
                    'phrame_entity_field_index',
                    'sqlite',
                    $storages,
                ),
                sprintf('Expected PHP fallback (null plan) for anyOf case "%s".', $case),
            );
        }

        // Invalid filter operators inside anyOf throw EntityException even when paired with an unindexed branch.
        try {
            SqlEntityQueryPlanner::plan(
                new EntityQuery('species', 'tree', anyOf: [
                    ['notes' => ['contains' => 'coastal']],
                    ['common_name' => ['regex' => '.*']],
                ]),
                'phrame_entities',
                'phrame_entity_field_index',
                'sqlite',
                $storages,
            );
            self::fail('Expected EntityException for unsupported operator inside anyOf branch.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Unsupported filter operator', $e->getMessage());
        }
    }

    public function testRepositoryExecutesSqlPushdownForPureAnyOfQueryWithoutTopLevelFiltersOrSort(): void
    {
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);
        $registry->saveEntityType(new EntityTypeDefinition('species', 'Species'));
        $registry->saveBundle(new BundleDefinition('species', 'tree', 'Tree'));
        $registry->saveFieldStorage(new FieldStorageDefinition('species', 'common_name', 'string', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('species', 'scientific_name', 'string', settings: ['indexed' => true]));
        $registry->saveFieldInstance(new FieldInstanceDefinition('species', 'tree', 'common_name', 'Common Name'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('species', 'tree', 'scientific_name', 'Scientific Name'));

        $memory = new InMemoryConnection();
        $installer = new EntitySchemaInstaller($memory);
        $installer->install();

        $fakeSqlConnection = new class ($memory) implements ConnectionInterface {
            /** @var list<array{sql: string, params: array<int|string, mixed>}> */
            public array $calls = [];

            /** @var list<list<array<string, mixed>>> */
            public array $responses = [];

            public function __construct(private readonly InMemoryConnection $memory) {}

            public function driverName(): string
            {
                return 'sqlite';
            }

            public function select(string $sql, array $params = []): array
            {
                $this->calls[] = ['sql' => $sql, 'params' => $params];

                return array_shift($this->responses) ?? [];
            }

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function lastInsertId(?string $name = null): string
            {
                return '0';
            }

            public function beginTransaction(): void
            {
                $this->memory->beginTransaction();
            }

            public function commit(): void
            {
                $this->memory->commit();
            }

            public function rollback(): void
            {
                $this->memory->rollback();
            }

            public function inTransaction(): bool
            {
                return $this->memory->inTransaction();
            }

            public function transactional(callable $callback): mixed
            {
                return $this->memory->transactional($callback);
            }

            public function afterCommit(callable $callback): void
            {
                $this->memory->afterCommit($callback);
            }

            public function query(): QueryBuilderInterface
            {
                return $this->memory->query();
            }

            public function schema(): SchemaBuilderInterface
            {
                return $this->memory->schema();
            }
        };

        $repository = new DatabaseEntityRepository(
            connection: $fakeSqlConnection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            schemaInstaller: $installer,
        );

        $fakeSqlConnection->responses = [
            [['aggregate_count' => 1]],
            [[
                'id' => 'tree_1',
                'entity_type' => 'species',
                'bundle' => 'tree',
                'revision_id' => 'rev_1',
                'state' => 'published',
                'fields' => '{"common_name":"White Oak","scientific_name":"Quercus alba"}',
                'created_at' => '2026-11-23T10:00:00.000000Z',
                'updated_at' => '2026-11-23T10:00:00.000000Z',
                'created_by' => 'usr_1',
                'updated_by' => 'usr_1',
            ]],
        ];

        $page = $repository->list(new EntityQuery(
            entityType: 'species',
            bundle: 'tree',
            anyOf: [
                ['common_name' => ['contains' => 'oak']],
                ['scientific_name' => ['contains' => 'oak']],
            ],
        ));

        self::assertSame(1, $page->total);
        self::assertCount(1, $page->items);
        self::assertSame('tree_1', $page->items[0]->id);
        self::assertCount(2, $fakeSqlConnection->calls);
        self::assertStringContainsString(' OR ', $fakeSqlConnection->calls[0]['sql']);
        self::assertStringContainsString(' OR ', $fakeSqlConnection->calls[1]['sql']);
    }
}
