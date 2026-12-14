<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Operation;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Event\EventSubscription;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Event\EntityPostSaveEvent;
use PhrameCms\Entity\Event\EntityPreSaveEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Operation\EntityBatchCreateOperation;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final class EntityBatchCreateOperationTest extends TestCase
{
    public function testBatchCreatePersistsAtomicallyDefersPostSaveEventsAndEmitsSingleAuditRecord(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $subscriber = new class implements EventSubscriberInterface {
            /** @var list<string> */
            public array $eventLog = [];

            /** @var list<int> */
            public array $postSaveCountDuringPreSave = [];

            private int $postSaveCounter = 0;

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(EntityPreSaveEvent::class, 'onPreSave'),
                    new EventSubscription(EntityPostSaveEvent::class, 'onPostSave'),
                ];
            }

            public function onPreSave(EntityPreSaveEvent $event): void
            {
                $this->postSaveCountDuringPreSave[] = $this->postSaveCounter;
                $this->eventLog[] = 'pre:' . $event->entityId;
            }

            public function onPostSave(EntityPostSaveEvent $event): void
            {
                ++$this->postSaveCounter;
                $this->eventLog[] = 'post:' . $event->record->id;
            }
        };

        $kernel = $this->bootKernel(auditLogger: $auditLogger, subscriber: $subscriber);
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);
        $actor = $this->fullActor('batch_creator');

        $result = $bus->execute(new OperationRequest(
            operation: 'entity.batch_create',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'items' => [
                    [
                        'id' => 'batch_1',
                        'fields' => ['title' => 'One', 'slug' => 'one'],
                        'log_message' => 'Seed #1',
                    ],
                    [
                        'id' => 'batch_2',
                        'fields' => ['title' => 'Two', 'slug' => 'two'],
                        'state' => 'in_review',
                        'log_message' => 'Seed #2',
                    ],
                    [
                        'fields' => ['title' => 'Three', 'slug' => 'three'],
                        'state' => 'published',
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'bc-1'),
        ));

        self::assertFalse($result->dryRun);
        self::assertSame(3, $result->data['count']);
        self::assertSame('node.article', $result->target);
        self::assertNull($result->beforeHash);
        self::assertNotNull($result->afterHash);

        $ids = self::requireMap($result->data['ids']);
        self::assertCount(3, $ids);
        self::assertSame('batch_1', $ids[0]);
        self::assertSame('batch_2', $ids[1]);
        self::assertIsString($ids[2]);

        $items = self::requireMap($result->data['items']);
        self::assertCount(3, $items);
        self::assertSame('draft', self::requireMap($items[0])['state']);
        self::assertSame('in_review', self::requireMap($items[1])['state']);
        self::assertSame('published', self::requireMap($items[2])['state']);
        self::assertSame('One [draft]', self::requireMap($items[0])['display_label']);
        self::assertSame(['news'], self::requireMap(self::requireMap($items[0])['fields'])['tags']);

        $diff = self::requireMap($result->data['diff']);
        self::assertNull($diff['before']);
        self::assertSame(3, self::requireMap($diff['after'])['count']);

        // Verify all 3 entities exist in DB and revision log messages are preserved
        self::assertSame(3, $repo->list(new EntityQuery('node', 'article'))->total);
        self::assertSame('Seed #1', $repo->revisions('batch_1')[0]->logMessage);
        self::assertSame('Seed #2', $repo->revisions('batch_2')[0]->logMessage);

        // Post-save events MUST have been deferred until outer transaction commit!
        self::assertSame([0, 0, 0], $subscriber->postSaveCountDuringPreSave);
        self::assertSame(
            [
                'pre:batch_1',
                'pre:batch_2',
                'pre:' . $ids[2],
                'post:batch_1',
                'post:batch_2',
                'post:' . $ids[2],
            ],
            $subscriber->eventLog,
        );

        // Single OperationBus audit record emitted for the whole batch
        self::assertCount(1, $auditLogger->all());
        self::assertSame('entity.batch_create', $auditLogger->all()[0]->operation);
    }

    public function testItemThreeFailuresRollBackEntireBatchAndFireZeroPostSaveEvents(): void
    {
        $subscriber = new class implements EventSubscriberInterface {
            /** @var list<EntityPostSaveEvent> */
            public array $postSaveEvents = [];

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(EntityPostSaveEvent::class, 'onPostSave'),
                ];
            }

            public function onPostSave(EntityPostSaveEvent $event): void
            {
                $this->postSaveEvents[] = $event;
            }
        };

        $kernel = $this->bootKernel(subscriber: $subscriber);
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);
        $actor = $this->fullActor('batch_rollback');

        // Case A: Item #3 missing required 'title' field -> rolls back items #0, #1, #2
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'items' => [
                        ['fields' => ['title' => 'Zero', 'slug' => 'zero']],
                        ['fields' => ['title' => 'One', 'slug' => 'one']],
                        ['fields' => ['title' => 'Two', 'slug' => 'two']],
                        ['fields' => ['slug' => 'three-missing-title']],
                    ],
                ],
                new ExecutionContext($actor, 'rb-1'),
            ));
            self::fail('Expected ValidationException for missing required title on item #3.');
        } catch (ValidationException $e) {
            self::assertSame('/items/3/title', $e->errors()[0]->path);
        }
        self::assertSame(0, $repo->list(new EntityQuery('node', 'article'))->total);
        self::assertSame([], $subscriber->postSaveEvents);

        // Case B: Item #3 intra-batch duplicate slug (collides with item #0) -> rolls back all
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'items' => [
                        ['fields' => ['title' => 'Zero', 'slug' => 'dup-slug']],
                        ['fields' => ['title' => 'One', 'slug' => 'slug-1']],
                        ['fields' => ['title' => 'Two', 'slug' => 'slug-2']],
                        ['fields' => ['title' => 'Three', 'slug' => 'dup-slug']],
                    ],
                ],
                new ExecutionContext($actor, 'rb-2'),
            ));
            self::fail('Expected ValidationException for intra-batch duplicate slug on item #3.');
        } catch (ValidationException $e) {
            self::assertSame('/items/3/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        self::assertSame(0, $repo->list(new EntityQuery('node', 'article'))->total);
        self::assertSame([], $subscriber->postSaveEvents);

        // Case C: Item #3 intra-batch duplicate explicit id (collides with item #0) -> rolls back all
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'items' => [
                        ['id' => 'same_id', 'fields' => ['title' => 'Zero', 'slug' => 's-0']],
                        ['id' => 'id_1', 'fields' => ['title' => 'One', 'slug' => 's-1']],
                        ['id' => 'id_2', 'fields' => ['title' => 'Two', 'slug' => 's-2']],
                        ['id' => 'same_id', 'fields' => ['title' => 'Three', 'slug' => 's-3']],
                    ],
                ],
                new ExecutionContext($actor, 'rb-3'),
            ));
            self::fail('Expected ValidationException for intra-batch duplicate id on item #3.');
        } catch (ValidationException $e) {
            self::assertSame('/items/3/id', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        self::assertSame(0, $repo->list(new EntityQuery('node', 'article'))->total);
        self::assertSame([], $subscriber->postSaveEvents);

        // Case D: Item #3 missing entity_reference target -> rolls back all
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'items' => [
                        ['fields' => ['title' => 'Zero', 'slug' => 'r-0']],
                        ['fields' => ['title' => 'One', 'slug' => 'r-1']],
                        ['fields' => ['title' => 'Two', 'slug' => 'r-2']],
                        ['fields' => ['title' => 'Three', 'slug' => 'r-3', 'category' => 'missing_term']],
                    ],
                ],
                new ExecutionContext($actor, 'rb-4'),
            ));
            self::fail('Expected ValidationException for missing reference target on item #3.');
        } catch (ValidationException $e) {
            self::assertSame('/items/3/category', $e->errors()[0]->path);
        }
        self::assertSame(0, $repo->list(new EntityQuery('node', 'article'))->total);
        self::assertSame([], $subscriber->postSaveEvents);

        // Case E: Item #3 conflicts with pre-existing DB entity unique slug -> rolls back items #0, #1, #2
        $bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'preexisting_art',
                'fields' => ['title' => 'Existing', 'slug' => 'existing-slug'],
            ],
            new ExecutionContext($actor, 'rb-5a'),
        ));
        $subscriber->postSaveEvents = [];

        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'items' => [
                        ['fields' => ['title' => 'Zero', 'slug' => 'db-0']],
                        ['fields' => ['title' => 'One', 'slug' => 'db-1']],
                        ['fields' => ['title' => 'Two', 'slug' => 'db-2']],
                        ['fields' => ['title' => 'Three', 'slug' => 'existing-slug']],
                    ],
                ],
                new ExecutionContext($actor, 'rb-5b'),
            ));
            self::fail('Expected ValidationException for DB unique slug conflict on item #3.');
        } catch (ValidationException $e) {
            self::assertSame('/items/3/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        // Only the pre-existing entity remains
        self::assertSame(1, $repo->list(new EntityQuery('node', 'article'))->total);
        self::assertNull($repo->findEntityIdByUniqueValue('node', 'article', 'slug', 'db-0'));
        self::assertSame([], $subscriber->postSaveEvents);
    }

    public function testBatchSizeBoundariesZeroOneHundredAndOneHundredOne(): void
    {
        $kernel = $this->bootKernel();
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);
        $actor = $this->fullActor('bounds_actor');

        // 0 items rejected by input validation
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                ['entity_type' => 'node', 'bundle' => 'article', 'items' => []],
                new ExecutionContext($actor, 'sz-0'),
            ));
            self::fail('Expected ValidationException for empty items array.');
        } catch (ValidationException $e) {
            self::assertSame('/items', $e->errors()[0]->path);
            self::assertSame('minItems', $e->errors()[0]->keyword);
        }

        // 101 items rejected by input validation
        $items101 = [];
        for ($i = 0; $i < 101; ++$i) {
            $items101[] = ['fields' => ['title' => 'Item ' . $i, 'slug' => 'item-' . $i]];
        }
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                ['entity_type' => 'node', 'bundle' => 'article', 'items' => $items101],
                new ExecutionContext($actor, 'sz-101'),
            ));
            self::fail('Expected ValidationException for 101 items.');
        } catch (ValidationException $e) {
            self::assertSame('/items', $e->errors()[0]->path);
            self::assertSame('maxItems', $e->errors()[0]->keyword);
        }

        // Exactly 1 item succeeds!
        $res1 = $bus->execute(new OperationRequest(
            'entity.batch_create',
            ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => ['title' => 'Single', 'slug' => 'single-item']]]],
            new ExecutionContext($actor, 'sz-1'),
        ));
        self::assertSame(1, $res1->data['count']);

        // Exactly 100 items succeeds!
        $items100 = array_slice($items101, 0, 100);
        $res100 = $bus->execute(new OperationRequest(
            'entity.batch_create',
            ['entity_type' => 'node', 'bundle' => 'article', 'items' => $items100],
            new ExecutionContext($actor, 'sz-100'),
        ));
        self::assertSame(100, $res100->data['count']);
        self::assertCount(100, self::requireMap($res100->data['ids']));
        self::assertCount(100, self::requireMap($res100->data['items']));
        self::assertSame(101, $repo->list(new EntityQuery('node', 'article'))->total);
    }

    public function testDryRunValidatesPerItemSchemaDbUniquenessAndIntraBatchDuplicatesWithoutPersisting(): void
    {
        $subscriber = new class implements EventSubscriberInterface {
            /** @var list<EntityPostSaveEvent> */
            public array $postSaveEvents = [];

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(EntityPostSaveEvent::class, 'onPostSave'),
                ];
            }

            public function onPostSave(EntityPostSaveEvent $event): void
            {
                $this->postSaveEvents[] = $event;
            }
        };

        $clock = $this->fixedClock('2026-12-03T12:30:00.000000Z');
        $kernel = $this->bootKernel(subscriber: $subscriber, clock: $clock);
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);
        $actor = $this->fullActor('dry_actor');

        // 1. Valid dry-run returns preview records without writing anything (including multiple null optional unique fields and 64-char id)
        $id64 = str_repeat('b', 64);
        $dryOk = $bus->execute(new OperationRequest(
            'entity.batch_create',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'items' => [
                    ['id' => $id64, 'fields' => ['title' => 'First', 'slug' => 'first']],
                    ['fields' => ['title' => 'Second', 'slug' => 'second'], 'state' => 'in_review'],
                ],
            ],
            new ExecutionContext($actor, 'dr-ok', dryRun: true),
        ));

        self::assertTrue($dryOk->dryRun);
        self::assertSame(2, $dryOk->data['count']);
        self::assertSame('node.article', $dryOk->target);
        self::assertNull($dryOk->beforeHash);
        self::assertNotNull($dryOk->afterHash);
        self::assertSame([$id64, 'ent_dry_run_preview_1'], $dryOk->data['ids']);
        $previewItems = self::requireMap($dryOk->data['items']);
        self::assertSame('First [draft]', self::requireMap($previewItems[0])['display_label']);
        self::assertSame('Second [in_review]', self::requireMap($previewItems[1])['display_label']);
        self::assertSame('rev_dry_run_preview_0', self::requireMap($previewItems[0])['revision_id']);
        self::assertSame('2026-12-03T12:30:00+00:00', self::requireMap($previewItems[0])['created_at']);
        self::assertSame('2026-12-03T12:30:00+00:00', self::requireMap($previewItems[0])['updated_at']);
        self::assertSame('dry_actor', self::requireMap($previewItems[0])['created_by']);
        self::assertSame('dry_actor', self::requireMap($previewItems[0])['updated_by']);
        $dryDiff = self::requireMap($dryOk->data['diff']);
        self::assertNull($dryDiff['before']);
        self::assertSame(2, self::requireMap($dryDiff['after'])['count']);
        self::assertSame(0, $repo->list(new EntityQuery('node', 'article'))->total);
        self::assertSame([], $subscriber->postSaveEvents);

        // Seed one real entity for DB collision checks
        $bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'existing_1',
                'fields' => ['title' => 'Existing', 'slug' => 'taken-slug'],
            ],
            new ExecutionContext($actor, 'dr-seed'),
        ));
        $subscriber->postSaveEvents = [];

        // 2. Dry-run catches per-item schema errors, existing DB id/unique conflicts, AND intra-batch duplicates
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'items' => [
                        ['id' => 'batch_dup_id', 'fields' => ['title' => 'OK', 'slug' => 'ok-slug']],
                        ['id' => 'existing_1', 'fields' => ['title' => 'DB Dup', 'slug' => 'taken-slug']],
                        ['fields' => ['slug' => 'no-title']],
                        ['id' => 'batch_dup_id', 'fields' => ['title' => 'Intra Dup', 'slug' => 'ok-slug']],
                    ],
                ],
                new ExecutionContext($actor, 'dr-err', dryRun: true),
            ));
            self::fail('Expected ValidationException in dry-run for multi-item errors.');
        } catch (ValidationException $e) {
            $paths = array_map(static fn($err): string => $err->path, $e->errors());
            self::assertContains('/items/1/id', $paths);
            self::assertContains('/items/1/slug', $paths);
            self::assertContains('/items/2/title', $paths);
            self::assertContains('/items/3/id', $paths);
            self::assertContains('/items/3/slug', $paths);
        }

        // Still only the 1 seeded entity in DB
        self::assertSame(1, $repo->list(new EntityQuery('node', 'article'))->total);
        self::assertSame([], $subscriber->postSaveEvents);
    }

    public function testRbacRejectsUnauthorizedActorBeforeAnyDbWorkAndEnforcesPublishPermission(): void
    {
        $kernel = $this->bootKernel();
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);

        $noCreate = $this->actor('reader_only', ['entity.node.article.read', 'entity.node.article.update']);
        $createOnly = $this->actor('create_only', ['entity.node.article.create', 'entity.node.auto_pub.create']);

        // 1. Actor without .create is rejected upfront before any DB work (even with invalid items)
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'items' => [
                        ['fields' => ['slug' => 'missing-title']],
                    ],
                ],
                new ExecutionContext($noCreate, 'rbac-1'),
            ));
            self::fail('Expected AuthorizationException when actor lacks .create.');
        } catch (AuthorizationException $e) {
            self::assertSame(['entity.node.article.create'], $e->requiredPermissions());
        }

        // 2. Actor with only .create can batch-create drafts
        $ok = $bus->execute(new OperationRequest(
            'entity.batch_create',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'items' => [
                    ['fields' => ['title' => 'Draft 1', 'slug' => 'draft-1']],
                    ['fields' => ['title' => 'Draft 2', 'slug' => 'draft-2']],
                ],
            ],
            new ExecutionContext($createOnly, 'rbac-2'),
        ));
        self::assertSame(2, $ok->data['count']);

        // 3. Actor with only .create is rejected if ANY item specifies state: 'published'
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'items' => [
                        ['fields' => ['title' => 'Draft 3', 'slug' => 'draft-3']],
                        ['fields' => ['title' => 'Sneak Pub', 'slug' => 'sneak-pub'], 'state' => 'published'],
                    ],
                ],
                new ExecutionContext($createOnly, 'rbac-3'),
            ));
            self::fail('Expected AuthorizationException when batch contains a published item without .publish.');
        } catch (AuthorizationException $e) {
            self::assertSame(['entity.node.article.create', 'entity.node.article.publish'], $e->requiredPermissions());
        }
        self::assertSame(2, $repo->list(new EntityQuery('node', 'article'))->total);

        // 4. Actor with only .create is rejected on bundle with default_state: 'published' when state is omitted
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'auto_pub',
                    'items' => [
                        ['fields' => ['title' => 'Auto Pub Item']],
                    ],
                ],
                new ExecutionContext($createOnly, 'rbac-4'),
            ));
            self::fail('Expected AuthorizationException when bundle default_state is published without .publish.');
        } catch (AuthorizationException $e) {
            self::assertSame(['entity.node.auto_pub.create', 'entity.node.auto_pub.publish'], $e->requiredPermissions());
        }
        self::assertSame(0, $repo->list(new EntityQuery('node', 'auto_pub'))->total);
    }

    public function testDirectExecuteEdgeCasesAndValidationPaths(): void
    {
        $kernel = $this->bootKernel();
        $op = $kernel->container()->get(EntityBatchCreateOperation::class);
        self::assertInstanceOf(EntityBatchCreateOperation::class, $op);

        $actor = $this->fullActor('direct_tester');

        $invalidInputs = [
            'non_list_items' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => ['a' => 1]], '/items'],
            'empty_items' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => []], '/items'],
            'too_many_items' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => array_fill(0, 101, ['fields' => []])], '/items'],
            'non_object_item' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => ['not_obj']], '/items/0'],
            'non_object_fields' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => 'bad']]], '/items/0/fields'],
            'blank_id' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => [['id' => '   ', 'fields' => []]]], '/items/0/id'],
            'overlong_id' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => [['id' => str_repeat('a', 65), 'fields' => []]]], '/items/0/id'],
            'non_string_state' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => [['state' => 123, 'fields' => []]]], '/items/0/state'],
            'invalid_state' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => [['state' => 'bogus', 'fields' => []]]], '/items/0/state'],
            'non_string_log' => [['entity_type' => 'node', 'bundle' => 'article', 'items' => [['log_message' => 42, 'fields' => []]]], '/items/0/log_message'],
        ];

        foreach ($invalidInputs as $name => [$input, $expectedPath]) {
            try {
                $op->execute($input, new ExecutionContext($actor, 'dir-' . $name));
                self::fail(sprintf('Expected ValidationException for direct execute case "%s".', $name));
            } catch (ValidationException $e) {
                self::assertSame($expectedPath, $e->errors()[0]->path, $name);
            }
        }

        // Blank actor ID rejected
        $blankActor = $this->actor('   ', ['entity.node.article.create']);
        try {
            $op->execute(
                ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => ['title' => 'A', 'slug' => 'a']]]],
                new ExecutionContext($blankActor, 'dir-blank-actor'),
            );
            self::fail('Expected EntityException for blank actor ID.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Actor ID', $e->getMessage());
        }

        // Missing entity type / missing bundle
        $ghostActor = $this->actor('ghost_creator', ['entity.ghost.item.create', 'entity.node.ghost.create']);
        try {
            $op->execute(
                ['entity_type' => 'ghost', 'bundle' => 'item', 'items' => [['fields' => []]]],
                new ExecutionContext($ghostActor, 'dir-ghost-type'),
            );
            self::fail('Expected EntityNotFoundException for missing entity type.');
        } catch (EntityNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $op->execute(
                ['entity_type' => 'node', 'bundle' => 'ghost', 'items' => [['fields' => []]]],
                new ExecutionContext($ghostActor, 'dir-ghost-bundle'),
            );
            self::fail('Expected EntityNotFoundException for missing bundle.');
        } catch (EntityNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    public function testSqliteAtomicCommitAndRollbackWithDeferredPostSaveEvents(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite extension is not installed.');
        }

        $subscriber = new class implements EventSubscriberInterface {
            /** @var list<string> */
            public array $postSaveIds = [];

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(EntityPostSaveEvent::class, 'onPostSave'),
                ];
            }

            public function onPostSave(EntityPostSaveEvent $event): void
            {
                $this->postSaveIds[] = $event->record->id;
            }
        };

        $kernel = $this->bootKernel(dsn: 'sqlite::memory:', subscriber: $subscriber);
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);
        $actor = $this->fullActor('sqlite_batch');

        // 1. Failing batch rolls back completely on SQLite and fires 0 post-save events
        try {
            $bus->execute(new OperationRequest(
                'entity.batch_create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'items' => [
                        ['id' => 'sq_0', 'fields' => ['title' => 'Zero', 'slug' => 'sq-0']],
                        ['id' => 'sq_1', 'fields' => ['title' => 'One', 'slug' => 'sq-1']],
                        ['id' => 'sq_2', 'fields' => ['title' => 'Two', 'slug' => 'sq-2']],
                        ['id' => 'sq_3', 'fields' => ['title' => 'Dup', 'slug' => 'sq-0']],
                    ],
                ],
                new ExecutionContext($actor, 'sq-fail'),
            ));
            self::fail('Expected ValidationException on SQLite batch rollback.');
        } catch (ValidationException $e) {
            self::assertSame('/items/3/slug', $e->errors()[0]->path);
        }

        self::assertSame(0, $repo->list(new EntityQuery('node', 'article'))->total);
        self::assertSame([], $subscriber->postSaveIds);

        // 2. Valid batch commits all items atomically and fires post-save events in order
        $res = $bus->execute(new OperationRequest(
            'entity.batch_create',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'items' => [
                    ['id' => 'sq_a', 'fields' => ['title' => 'A', 'slug' => 'sq-a']],
                    ['id' => 'sq_b', 'fields' => ['title' => 'B', 'slug' => 'sq-b']],
                ],
            ],
            new ExecutionContext($actor, 'sq-ok'),
        ));

        self::assertSame(2, $res->data['count']);
        self::assertSame(['sq_a', 'sq_b'], $res->data['ids']);
        self::assertSame(['sq_a', 'sq_b'], $subscriber->postSaveIds);
        self::assertSame(2, $repo->list(new EntityQuery('node', 'article'))->total);
    }

    private function bootKernel(
        string $dsn = 'memory',
        ?InMemoryAuditLogger $auditLogger = null,
        ?EventSubscriberInterface $subscriber = null,
        ?ClockInterface $clock = null,
    ): Kernel {
        $enforcer = new class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                $scopes = $actor->scopes();
                foreach ($requiredPermissions as $permission) {
                    if (!in_array($permission, $scopes, true)) {
                        throw AuthorizationException::denied(
                            actorId: $actor->id(),
                            operation: $operation,
                            requiredPermissions: $requiredPermissions,
                        );
                    }
                }
            }
        };

        $kernel = new Kernel([
            new DatabaseModule($dsn),
            new ConfigModule(),
            new EntityModule(),
            new class ($enforcer, $auditLogger, $subscriber, $clock) implements ModuleInterface {
                public function __construct(
                    private PolicyEnforcerInterface $enforcer,
                    private ?InMemoryAuditLogger $auditLogger,
                    private ?EventSubscriberInterface $subscriber,
                    private ?ClockInterface $clock,
                ) {}

                public function name(): string
                {
                    return 'test.batch_support';
                }

                public function dependencies(): array
                {
                    return [];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(PolicyEnforcerInterface::class, fn(): PolicyEnforcerInterface => $this->enforcer);

                    $auditLogger = $this->auditLogger;
                    if ($auditLogger !== null) {
                        $builder->singleton(AuditLoggerInterface::class, static fn(): AuditLoggerInterface => $auditLogger);
                    }

                    $subscriber = $this->subscriber;
                    if ($subscriber !== null) {
                        $builder->singleton(
                            'test.batch.subscriber',
                            static fn(): EventSubscriberInterface => $subscriber,
                            [EventSubscriberInterface::SERVICE_TAG],
                        );
                    }

                    $clock = $this->clock;
                    if ($clock !== null) {
                        $builder->singleton(ClockInterface::class, static fn(): ClockInterface => $clock);
                    }
                }

                public function boot(ContainerInterface $container): void {}
            },
        ]);
        $kernel->boot();

        $bus = $this->bus($kernel);
        $schemaAdmin = $this->actor('schema_admin', ['schema.modify', 'schema.read']);

        $bus->execute(new OperationRequest(
            'schema.apply',
            [
                'entity_types' => [
                    ['id' => 'node', 'label' => 'Node'],
                    ['id' => 'taxonomy', 'label' => 'Taxonomy'],
                ],
                'bundles' => [
                    ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article', 'default_state' => 'draft', 'label_template' => '{title} [{state}]'],
                    ['entity_type' => 'node', 'id' => 'auto_pub', 'label' => 'Auto Pub', 'default_state' => 'published'],
                    ['entity_type' => 'taxonomy', 'id' => 'category', 'label' => 'Category'],
                ],
                'fields' => [
                    [
                        'entity_type' => 'node',
                        'name' => 'title',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Title', 'required' => true],
                            ['bundle' => 'auto_pub', 'label' => 'Title', 'required' => true],
                        ],
                    ],
                    [
                        'entity_type' => 'node',
                        'name' => 'slug',
                        'type' => 'slug',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Slug', 'required' => true, 'constraints' => ['unique' => true]],
                        ],
                    ],
                    [
                        'entity_type' => 'node',
                        'name' => 'tags',
                        'type' => 'string',
                        'cardinality' => -1,
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Tags', 'default_value' => ['news']],
                        ],
                    ],
                    [
                        'entity_type' => 'node',
                        'name' => 'category',
                        'type' => 'entity_reference',
                        'settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['category']],
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Category', 'required' => false],
                        ],
                    ],
                    [
                        'entity_type' => 'taxonomy',
                        'name' => 'name',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'category', 'label' => 'Name', 'required' => true],
                        ],
                    ],
                ],
            ],
            new ExecutionContext($schemaAdmin, 'setup-schema'),
        ));

        if ($auditLogger !== null) {
            $auditLogger->clear();
        }

        return $kernel;
    }

    private function fixedClock(string $utcTimestamp): ClockInterface
    {
        $instant = new DateTimeImmutable($utcTimestamp, new DateTimeZone('UTC'));

        return new class ($instant) implements ClockInterface {
            public function __construct(private DateTimeImmutable $instant) {}

            public function now(): DateTimeImmutable
            {
                return $this->instant;
            }
        };
    }

    private function bus(Kernel $kernel): OperationBus
    {
        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        return $bus;
    }

    private function repository(Kernel $kernel): EntityRepositoryInterface
    {
        $repo = $kernel->container()->get(EntityRepositoryInterface::class);
        self::assertInstanceOf(EntityRepositoryInterface::class, $repo);

        return $repo;
    }

    private function fullActor(string $id): ActorInterface
    {
        return $this->actor($id, [
            'entity.node.article.create',
            'entity.node.article.read',
            'entity.node.article.publish',
            'entity.node.auto_pub.create',
            'entity.node.auto_pub.publish',
            'entity.taxonomy.category.create',
        ]);
    }

    /**
     * @param list<string> $scopes
     */
    private function actor(string $id, array $scopes): ActorInterface
    {
        return new class ($id, $scopes) implements ActorInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(
                private string $id,
                private array $scopes,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return ActorType::Agent;
            }

            public function scopes(): array
            {
                return $this->scopes;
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
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function requireMap(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
