<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Storage;

use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityReferencedException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Tests\Support\AllowAllPolicyTestModule;
use PhrameCms\Entity\Workflow\WorkflowState;

abstract class DbalDatabaseEntityRepositoryTestCase extends DatabaseEntityRepositoryTestCase
{
    public function testIndexedListPushesFilterSortAndPaginationToSqlWithoutFullTableHydration(): void
    {
        $inner = $this->createConnection();
        $spy = new class ($inner) implements ConnectionInterface {
            /** @var list<array{sql: string, params: array<int|string, mixed>, rowCount: int}> */
            private array $selectLog = [];

            public function __construct(private readonly ConnectionInterface $inner) {}

            public function resetSelectLog(): void
            {
                $this->selectLog = [];
            }

            /**
             * @return list<array{sql: string, params: array<int|string, mixed>, rowCount: int}>
             */
            public function selectLog(): array
            {
                return $this->selectLog;
            }

            public function driverName(): string
            {
                return $this->inner->driverName();
            }

            public function select(string $sql, array $params = []): array
            {
                $rows = $this->inner->select($sql, $params);
                $this->selectLog[] = [
                    'sql' => $sql,
                    'params' => $params,
                    'rowCount' => count($rows),
                ];

                return $rows;
            }

            public function execute(string $sql, array $params = []): int
            {
                return $this->inner->execute($sql, $params);
            }

            public function lastInsertId(?string $name = null): string
            {
                return $this->inner->lastInsertId($name);
            }

            public function beginTransaction(): void
            {
                $this->inner->beginTransaction();
            }

            public function commit(): void
            {
                $this->inner->commit();
            }

            public function rollback(): void
            {
                $this->inner->rollback();
            }

            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }

            public function transactional(callable $callback): mixed
            {
                return $this->inner->transactional($callback);
            }

            public function afterCommit(callable $callback): void
            {
                $this->inner->afterCommit($callback);
            }

            public function query(): QueryBuilderInterface
            {
                return $this->inner->query();
            }

            public function schema(): SchemaBuilderInterface
            {
                return $this->inner->schema();
            }
        };

        [$repository, $registry] = $this->createIndexedShowcaseRepository(indexed: true, connection: $spy);

        for ($i = 1; $i <= 25; $i++) {
            $repository->create(
                entityType: 'content',
                bundle: 'article',
                fields: [
                    'title' => sprintf('Article %02d', $i),
                    'slug' => sprintf('article-%02d', $i),
                    'views' => $i * 10,
                    'featured' => ($i % 2) === 0,
                    'summary' => sprintf('Summary %02d', $i),
                ],
                actorId: 'usr_1',
                actorType: ActorType::Human,
                state: WorkflowState::Published,
                id: sprintf('art_%02d', $i),
            );
        }

        // 1. Indexed filter + indexed sort + LIMIT/OFFSET fetches ONLY 4 rows from SQL (not all 25!)
        $spy->resetSelectLog();
        $page = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['featured' => true, 'views' => ['>=' => 60]],
            sort: [['field' => 'views', 'direction' => 'desc']],
            limit: 4,
            offset: 2,
            state: WorkflowState::Published,
        ));

        // Even numbers >= 6 in 1..25: 6,8,10,12,14,16,18,20,22,24 => 10 matching entities
        // Sorted DESC: 24,22,20,18,16,14,12,10,8,6 -> offset 2, limit 4 => 20,18,16,14
        $log = $spy->selectLog();
        self::assertSame(10, $page->total);
        self::assertSame(['art_20', 'art_18', 'art_16', 'art_14'], array_map(static fn($r): string => $r->id, $page->items));
        self::assertCount(2, $log);
        self::assertStringContainsString('COUNT(*)', $log[0]['sql']);
        self::assertStringContainsString('phrame_entity_field_index', $log[0]['sql']);
        self::assertSame(1, $log[0]['rowCount']);
        self::assertStringContainsString('LIMIT ? OFFSET ?', $log[1]['sql']);
        self::assertStringContainsString('LEFT JOIN', $log[1]['sql']);
        self::assertSame(4, $log[1]['rowCount']);

        // 2. Offset >= total short-circuits after COUNT(*) (1 SQL query total, 0 entity rows hydrated)
        $spy->resetSelectLog();
        $emptyPage = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['featured' => true],
            limit: 5,
            offset: 100,
        ));
        $offsetLog = $spy->selectLog();
        self::assertSame(12, $emptyPage->total);
        self::assertSame([], $emptyPage->items);
        self::assertCount(1, $offsetLog);
        self::assertStringContainsString('COUNT(*)', $offsetLog[0]['sql']);

        // 3. Flipping summary to indexed: true without rebuild returns 0 via index, then full matches after rebuild()
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'summary', 'string', settings: ['indexed' => true]));
        $beforeRebuild = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['summary' => 'Summary 10'],
        ));
        self::assertSame(0, $beforeRebuild->total);

        $rebuilt = $repository->rebuildFieldIndex(entityType: 'content', fieldName: 'summary');
        self::assertSame(25, $rebuilt);

        $afterRebuild = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['summary' => 'Summary 10'],
        ));
        self::assertSame(1, $afterRebuild->total);
        self::assertSame('art_10', $afterRebuild->items[0]->id);
    }

    public function testBatchCreateAndUpsertWorkTransactionallyOnFreshDatabase(): void
    {
        $connection = $this->createConnection();

        $kernel = new Kernel([
            new DatabaseModule($connection),
            new ConfigModule(
                storage: new InMemoryConfigStorage(),
                snapshotStore: new InMemorySnapshotStore(),
            ),
            new EntityModule(),
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        $registry = $kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);
        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'note', 'Note'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug', settings: ['indexed' => true, 'maxLength' => 255]));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'note', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'slug', 'Slug', required: true, constraints: ['unique' => true]));

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $repository = $kernel->container()->get(EntityRepositoryInterface::class);
        self::assertInstanceOf(EntityRepositoryInterface::class, $repository);

        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'usr_1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return [
                    'entity.content.note.create',
                    'entity.content.note.read',
                    'entity.content.article.create',
                    'entity.content.article.update',
                    'entity.content.article.read',
                    'entity.content.article.publish',
                ];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };

        // 1. Mid-batch failure INSIDE transactional() on a completely fresh database with NO unique fields
        //    (no pre-transaction DB query!) must still roll back item #1 atomically (critical for MariaDB/MySQL
        //    where CREATE TABLE inside an open transaction causes an implicit commit).
        try {
            $bus->execute(new OperationRequest(
                operation: 'entity.batch_create',
                input: [
                    'entity_type' => 'content',
                    'bundle' => 'note',
                    'items' => [
                        ['id' => 'batch_dup_1', 'fields' => ['title' => 'First Note']],
                        ['id' => 'batch_dup_1', 'fields' => ['title' => 'Duplicate ID Fails Inside Tx']],
                    ],
                ],
                context: new ExecutionContext($actor, 'corr-batch-fresh-rollback'),
            ));
            self::fail('Expected ValidationException on duplicate explicit ID within fresh-DB batch.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        self::assertFalse($connection->inTransaction());
        self::assertNull($repository->findById('batch_dup_1'));

        // 2. Duplicate unique slug within batch also fails cleanly without partial persistence
        try {
            $bus->execute(new OperationRequest(
                operation: 'entity.batch_create',
                input: [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'items' => [
                        ['id' => 'batch_1', 'fields' => ['title' => 'First', 'slug' => 'shared-slug']],
                        ['id' => 'batch_2', 'fields' => ['title' => 'Second', 'slug' => 'shared-slug']],
                    ],
                ],
                context: new ExecutionContext($actor, 'corr-batch-fail'),
            ));
            self::fail('Expected ValidationException on duplicate unique slug within batch.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        self::assertFalse($connection->inTransaction());
        self::assertNull($repository->findById('batch_1'));
        self::assertNull($repository->findById('batch_2'));

        // 3. Valid batch create commits cleanly inside a transaction
        $batchResult = $bus->execute(new OperationRequest(
            operation: 'entity.batch_create',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'items' => [
                    ['id' => 'batch_ok_1', 'fields' => ['title' => 'First OK', 'slug' => 'first-ok']],
                    ['id' => 'batch_ok_2', 'fields' => ['title' => 'Second OK', 'slug' => 'second-ok']],
                ],
            ],
            context: new ExecutionContext($actor, 'corr-batch-ok'),
        ));

        self::assertFalse($connection->inTransaction());
        self::assertSame(2, $batchResult->data['count']);
        self::assertNotNull($repository->findById('batch_ok_1'));
        self::assertNotNull($repository->findById('batch_ok_2'));

        // 4. EntityUpsertOperation updates fields + transitions state atomically inside transactional()
        $upsertResult = $bus->execute(new OperationRequest(
            operation: 'entity.upsert',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'id' => 'batch_ok_1',
                'fields' => ['title' => 'First Updated', 'slug' => 'first-ok'],
                'state' => WorkflowState::Published->value,
            ],
            context: new ExecutionContext($actor, 'corr-upsert-update'),
        ));

        self::assertFalse($connection->inTransaction());
        self::assertSame('update', $upsertResult->data['action']);
        $updated = $repository->findById('batch_ok_1');
        self::assertSame('First Updated', $updated->fields['title']);
        self::assertSame(WorkflowState::Published, $updated->state);
    }

    public function testIndexedStringFilteringAndSortingMaintainCaseSensitiveByteOrderParity(): void
    {
        [$indexedRepo] = $this->createIndexedShowcaseRepository(indexed: true);
        [$plainRepo] = $this->createIndexedShowcaseRepository(indexed: false, tablePrefix: 'plain_');

        $fixtures = [
            ['id' => 'ent_upper_b', 'title' => 'Beta Guide', 'slug' => 'beta-upper'],
            ['id' => 'ent_lower_a', 'title' => 'alpha guide', 'slug' => 'alpha-lower'],
            ['id' => 'ent_upper_a', 'title' => 'Alpha Guide', 'slug' => 'alpha-upper'],
            ['id' => 'ent_lower_b', 'title' => 'beta guide', 'slug' => 'beta-lower'],
        ];

        foreach ([$indexedRepo, $plainRepo] as $repo) {
            foreach ($fixtures as $fixture) {
                $repo->create(
                    entityType: 'content',
                    bundle: 'article',
                    fields: ['title' => $fixture['title'], 'slug' => $fixture['slug']],
                    actorId: 'usr_1',
                    actorType: ActorType::Human,
                    state: WorkflowState::Published,
                    id: $fixture['id'],
                );
            }
        }

        $queries = [
            // Exact equality must be case-sensitive even on MariaDB/MySQL utf8mb4_*_ci collations
            new EntityQuery('content', 'article', filters: ['title' => 'Alpha Guide']),
            new EntityQuery('content', 'article', filters: ['title' => 'ALPHA GUIDE']),
            new EntityQuery('content', 'article', filters: ['title' => ['!=' => 'Alpha Guide']]),
            new EntityQuery('content', 'article', filters: ['title' => ['in' => ['Alpha Guide', 'beta guide']]]),
            // Range comparisons and ORDER BY must match PHP strcmp ASCII byte order ('A' < 'B' < 'a' < 'b')
            new EntityQuery('content', 'article', filters: ['title' => ['<' => 'a']]),
            new EntityQuery('content', 'article', sort: [['field' => 'title', 'direction' => 'asc']]),
            new EntityQuery('content', 'article', sort: [['field' => 'title', 'direction' => 'desc']]),
            // Contains remains case-insensitive
            new EntityQuery('content', 'article', filters: ['title' => ['contains' => 'ALPHA']]),
        ];

        foreach ($queries as $index => $query) {
            $indexedPage = $indexedRepo->list($query);
            $plainPage = $plainRepo->list($query);

            self::assertSame(
                $plainPage->total,
                $indexedPage->total,
                sprintf('Total mismatch for case-parity query #%d', $index),
            );
            self::assertSame(
                array_map(static fn($r): string => $r->id, $plainPage->items),
                array_map(static fn($r): string => $r->id, $indexedPage->items),
                sprintf('Ordered IDs mismatch for case-parity query #%d', $index),
            );
        }

        // Verify explicit byte-order expectation: 'Alpha Guide', 'Beta Guide', 'alpha guide', 'beta guide'
        $ascIds = array_map(
            static fn($r): string => $r->id,
            $indexedRepo->list(new EntityQuery('content', 'article', sort: [['field' => 'title', 'direction' => 'asc']]))->items,
        );
        self::assertSame(['ent_upper_a', 'ent_upper_b', 'ent_lower_a', 'ent_lower_b'], $ascIds);
    }

    public function testContainsFilteringMaintainsDiacriticAndWildcardParity(): void
    {
        [$indexedRepo] = $this->createIndexedShowcaseRepository(indexed: true);
        [$plainRepo] = $this->createIndexedShowcaseRepository(indexed: false, tablePrefix: 'plain_');

        $fixtures = [
            ['id' => 'ent_cafe_ascii_lower', 'title' => 'Cafe Menu', 'slug' => 'cafe-lower', 'actor' => 'usr_cafe_team'],
            ['id' => 'ent_cafe_ascii_upper', 'title' => 'CAFE SPECIALS', 'slug' => 'cafe-upper', 'actor' => 'usr_CAFE_admin'],
            ['id' => 'ent_cafe_diacritic_lower', 'title' => 'Café Menu', 'slug' => 'cafe-diacritic-lower', 'actor' => 'usr_café_owner'],
            ['id' => 'ent_cafe_diacritic_upper', 'title' => 'CAFÉ SPECIALS', 'slug' => 'cafe-diacritic-upper', 'actor' => 'usr_CAFÉ_owner'],
            ['id' => 'ent_wildcard_literal', 'title' => '100%_safe!a', 'slug' => 'wildcard-literal', 'actor' => 'usr_100%_a!b'],
            ['id' => 'ent_wildcard_noise', 'title' => '100X_safe!a', 'slug' => 'wildcard-noise', 'actor' => 'usr_100X_a!b'],
        ];

        foreach ([$indexedRepo, $plainRepo] as $repo) {
            foreach ($fixtures as $fixture) {
                $repo->create(
                    entityType: 'content',
                    bundle: 'article',
                    fields: [
                        'title' => $fixture['title'],
                        'slug' => $fixture['slug'],
                        'summary' => 'shared',
                    ],
                    actorId: $fixture['actor'],
                    actorType: ActorType::Human,
                    state: WorkflowState::Published,
                    id: $fixture['id'],
                );
            }
        }

        $cases = [
            // Indexed field: ASCII contains must be case-insensitive without matching accented characters ('Café'/'CAFÉ')
            [
                'label' => 'indexed title contains lowercase cafe',
                'indexedQuery' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => 'cafe']]),
                'fallbackQuery' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => 'cafe']]),
                'expectedIds' => ['ent_cafe_ascii_lower', 'ent_cafe_ascii_upper'],
            ],
            [
                'label' => 'indexed title contains uppercase CAFE',
                'indexedQuery' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => 'CAFE']]),
                'fallbackQuery' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => 'CAFE']]),
                'expectedIds' => ['ent_cafe_ascii_lower', 'ent_cafe_ascii_upper'],
            ],
            // Base column: ASCII contains must also exclude diacritic rows on MariaDB/MySQL collations
            // (fallbackQuery adds non-indexed summary filter to force PHP mb_stripos() path for parity)
            [
                'label' => 'base createdBy contains lowercase cafe',
                'indexedQuery' => new EntityQuery('content', 'article', filters: ['createdBy' => ['contains' => 'cafe']]),
                'fallbackQuery' => new EntityQuery('content', 'article', filters: ['createdBy' => ['contains' => 'cafe'], 'summary' => 'shared']),
                'expectedIds' => ['ent_cafe_ascii_lower', 'ent_cafe_ascii_upper'],
            ],
            [
                'label' => 'base createdBy contains uppercase CAFE',
                'indexedQuery' => new EntityQuery('content', 'article', filters: ['createdBy' => ['contains' => 'CAFE']]),
                'fallbackQuery' => new EntityQuery('content', 'article', filters: ['createdBy' => ['contains' => 'CAFE'], 'summary' => 'shared']),
                'expectedIds' => ['ent_cafe_ascii_lower', 'ent_cafe_ascii_upper'],
            ],
            // Escaped LIKE wildcards (%, _, !) remain literal under binary LIKE on MariaDB/MySQL
            [
                'label' => 'indexed title contains escaped wildcards',
                'indexedQuery' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => '100%_SAFE!A']]),
                'fallbackQuery' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => '100%_SAFE!A']]),
                'expectedIds' => ['ent_wildcard_literal'],
            ],
            [
                'label' => 'base createdBy contains escaped wildcards',
                'indexedQuery' => new EntityQuery('content', 'article', filters: ['createdBy' => ['contains' => '100%_A!B']]),
                'fallbackQuery' => new EntityQuery('content', 'article', filters: ['createdBy' => ['contains' => '100%_A!B'], 'summary' => 'shared']),
                'expectedIds' => ['ent_wildcard_literal'],
            ],
            // Non-ASCII contains falls back to PHP mb_stripos() and matches both 'Café' and 'CAFÉ'
            [
                'label' => 'indexed title contains non-ASCII café',
                'indexedQuery' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => 'café']]),
                'fallbackQuery' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => 'café']]),
                'expectedIds' => ['ent_cafe_diacritic_lower', 'ent_cafe_diacritic_upper'],
            ],
        ];

        foreach ($cases as $case) {
            $indexedPage = $indexedRepo->list($case['indexedQuery']);
            $fallbackPage = $plainRepo->list($case['fallbackQuery']);
            $indexedIds = array_map(static fn($r): string => $r->id, $indexedPage->items);
            $fallbackIds = array_map(static fn($r): string => $r->id, $fallbackPage->items);

            self::assertSame(
                count($case['expectedIds']),
                $indexedPage->total,
                sprintf('Unexpected indexed total for "%s"', $case['label']),
            );
            self::assertSame(
                $case['expectedIds'],
                $indexedIds,
                sprintf('Unexpected indexed IDs for "%s"', $case['label']),
            );
            self::assertSame(
                $fallbackPage->total,
                $indexedPage->total,
                sprintf('Indexed vs PHP fallback total mismatch for "%s"', $case['label']),
            );
            self::assertSame(
                $fallbackIds,
                $indexedIds,
                sprintf('Indexed vs PHP fallback IDs mismatch for "%s"', $case['label']),
            );
        }
    }

    public function testSecondaryIndexSynchronizerWorksAcrossDbalDrivers(): void
    {
        $connection = $this->createConnection();
        $kernel = new Kernel([
            new DatabaseModule(connection: $connection),
            new ConfigModule(),
            new EntityModule(),
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'usr_1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return [];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };

        $bus->execute(new OperationRequest('schema.apply', [
            'entity_types' => [
                ['id' => 'taxonomy', 'label' => 'Taxonomy'],
                ['id' => 'content', 'label' => 'Content'],
            ],
            'bundles' => [
                ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'],
                ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
            ],
            'fields' => [
                [
                    'entity_type' => 'taxonomy',
                    'name' => 'name',
                    'type' => 'string',
                    'instances' => [['bundle' => 'tag', 'label' => 'Name', 'required' => true]],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'code',
                    'type' => 'string',
                    'settings' => ['indexed' => true],
                    'instances' => [['bundle' => 'article', 'label' => 'Code']],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'tag_ref',
                    'type' => 'entity_reference',
                    'settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['tag'], 'indexed' => true],
                    'instances' => [['bundle' => 'article', 'label' => 'Tag']],
                ],
            ],
        ], new ExecutionContext($actor, 'dbal-sync-1')));

        $bus->execute(new OperationRequest('entity.create', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'id' => 't1', 'fields' => ['name' => 'News']], new ExecutionContext($actor, 'dbal-sync-2')));
        $bus->execute(new OperationRequest('entity.create', ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'a1', 'fields' => ['code' => 'C-1', 'tag_ref' => 't1']], new ExecutionContext($actor, 'dbal-sync-3')));
        $bus->execute(new OperationRequest('entity.create', ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'a2', 'fields' => ['code' => 'C-1']], new ExecutionContext($actor, 'dbal-sync-4')));

        // Duplicate prevents enabling unique: true.
        $rejected = false;
        try {
            $bus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'code',
                'label' => 'Code',
                'constraints' => ['unique' => true],
            ], new ExecutionContext($actor, 'dbal-sync-5')));
        } catch (SchemaConflictException) {
            $rejected = true;
        }
        self::assertTrue($rejected);

        // Fix duplicate, enable unique, verify upsert matches pre-existing row.
        $bus->execute(new OperationRequest('entity.update', ['id' => 'a2', 'fields' => ['code' => 'C-2']], new ExecutionContext($actor, 'dbal-sync-6')));
        $bus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'code',
            'label' => 'Code',
            'constraints' => ['unique' => true],
        ], new ExecutionContext($actor, 'dbal-sync-7')));

        $upserted = $bus->execute(new OperationRequest('entity.upsert', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'match_by' => 'code',
            'fields' => ['code' => 'C-1'],
        ], new ExecutionContext($actor, 'dbal-sync-8')));
        self::assertSame('a1', $upserted->target);

        // Detach tag_ref -> unblocks deleting t1 immediately!
        $blocked = false;
        try {
            $bus->execute(new OperationRequest('entity.delete', ['id' => 't1'], new ExecutionContext($actor, 'dbal-sync-9')));
        } catch (EntityReferencedException) {
            $blocked = true;
        }
        self::assertTrue($blocked);

        $bus->execute(new OperationRequest('field_instance.detach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'tag_ref',
        ], new ExecutionContext($actor, 'dbal-sync-10')));

        $deleted = $bus->execute(new OperationRequest('entity.delete', ['id' => 't1'], new ExecutionContext($actor, 'dbal-sync-11')));
        self::assertTrue($deleted->data['deleted']);
    }
}
