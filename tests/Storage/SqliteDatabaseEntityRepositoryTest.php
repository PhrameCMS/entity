<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Storage;

use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Workflow\WorkflowState;

final class SqliteDatabaseEntityRepositoryTest extends DatabaseEntityRepositoryTestCase
{
    protected function createConnection(): ConnectionInterface
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        return DbalConnection::fromDsn('sqlite::memory:');
    }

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

        // 1. Indexed filter + indexed sort + LIMIT/OFFSET fetches ONLY 4 rows from SQLite (not all 25!)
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
}
