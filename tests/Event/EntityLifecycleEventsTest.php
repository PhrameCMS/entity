<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Event;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Event\AlterEvent;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\TransactionException;
use PhrameCms\Entity\Event\EntityPostDeleteEvent;
use PhrameCms\Entity\Event\EntityPostSaveEvent;
use PhrameCms\Entity\Event\EntityPreDeleteEvent;
use PhrameCms\Entity\Event\EntityPreSaveEvent;
use PhrameCms\Entity\Event\EntityTransitionedEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Entity\Workflow\WorkflowState;
use RuntimeException;
use Throwable;

final class EntityLifecycleEventsTest extends TestCase
{
    public function testLifecycleEventDtosExposeExpectedPropertiesAndMutationHelpers(): void
    {
        $now = new DateTimeImmutable('2026-11-25T12:00:00Z', new DateTimeZone('UTC'));
        $record = new EntityRecord(
            id: 'ent_1',
            entityType: 'content',
            bundle: 'article',
            revisionId: 'rev_1',
            state: WorkflowState::Draft,
            fields: ['title' => 'Hello'],
            createdAt: $now,
            updatedAt: $now,
            createdBy: 'usr_1',
            updatedBy: 'usr_1',
        );

        $preSave = new EntityPreSaveEvent(
            fields: ['title' => 'Hello'],
            isNew: true,
            entityId: 'ent_1',
            entityType: 'content',
            bundle: 'article',
            state: WorkflowState::Draft,
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );

        self::assertInstanceOf(AlterEvent::class, $preSave);
        self::assertSame(['title' => 'Hello'], $preSave->fields());
        self::assertTrue($preSave->isNew);
        self::assertSame('ent_1', $preSave->entityId);
        self::assertSame('content', $preSave->entityType);
        self::assertSame('article', $preSave->bundle);
        self::assertSame(WorkflowState::Draft, $preSave->state);
        self::assertSame('usr_1', $preSave->actorId);
        self::assertSame(ActorType::Human, $preSave->actorType);
        self::assertNull($preSave->previousRecord);
        self::assertFalse($preSave->isPropagationStopped());

        $preSave->setField('slug', 'hello');
        self::assertSame(['title' => 'Hello', 'slug' => 'hello'], $preSave->fields());

        $preSave->removeField('slug');
        self::assertSame(['title' => 'Hello'], $preSave->fields());

        $preSave->setFields(['title' => 'Replaced', 'slug' => 'replaced']);
        self::assertSame(['title' => 'Replaced', 'slug' => 'replaced'], $preSave->fields);

        $preSave->stopPropagation();
        self::assertTrue($preSave->isPropagationStopped());

        $preSaveUpdate = new EntityPreSaveEvent(
            fields: ['title' => 'Updated'],
            isNew: false,
            entityId: 'ent_1',
            entityType: 'content',
            bundle: 'article',
            state: WorkflowState::Draft,
            actorId: 'agt_1',
            actorType: ActorType::Agent,
            previousRecord: $record,
        );
        self::assertFalse($preSaveUpdate->isNew);
        self::assertSame($record, $preSaveUpdate->previousRecord);

        $postSave = new EntityPostSaveEvent(
            record: $record,
            isNew: true,
            previousRecord: null,
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );
        self::assertSame($record, $postSave->record);
        self::assertTrue($postSave->isNew);
        self::assertNull($postSave->previousRecord);
        self::assertSame('usr_1', $postSave->actorId);
        self::assertSame(ActorType::Human, $postSave->actorType);

        $preDelete = new EntityPreDeleteEvent($record);
        self::assertSame($record, $preDelete->record);

        $postDelete = new EntityPostDeleteEvent($record);
        self::assertSame($record, $postDelete->record);

        $transitioned = new EntityTransitionedEvent(
            record: $record,
            fromState: WorkflowState::Draft,
            toState: WorkflowState::Published,
            actorId: 'usr_editor',
            actorType: ActorType::Human,
        );
        self::assertSame($record, $transitioned->record);
        self::assertSame(WorkflowState::Draft, $transitioned->fromState);
        self::assertSame(WorkflowState::Published, $transitioned->toState);
        self::assertSame('usr_editor', $transitioned->actorId);
        self::assertSame(ActorType::Human, $transitioned->actorType);
    }

    public function testCreateUpdateTransitionDeleteDispatchAllFiveEventsPostCommit(): void
    {
        $connection = new InMemoryConnection();
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $repository = $this->createArticleRepository($connection, $dispatcher);

        /** @var list<object> $dispatched */
        $dispatched = [];
        /** @var list<bool> $inTransactionOnPostEvents */
        $inTransactionOnPostEvents = [];
        /** @var list<bool> $existsDuringDeleteEvents */
        $existsDuringDeleteEvents = [];

        $provider->addListener(EntityPreSaveEvent::class, static function (EntityPreSaveEvent $event) use (&$dispatched): void {
            $dispatched[] = $event;

            if (!isset($event->fields['slug']) && is_string($event->fields['title'] ?? null)) {
                $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', trim($event->fields['title'])) ?? '');
                $event->setField('slug', trim($slug, '-'));
            }

            if (!$event->isNew && $event->previousRecord !== null && ($event->fields['title'] ?? null) !== ($event->previousRecord->fields['title'] ?? null)) {
                $event->setField('status_note', 'Title changed');
            }
        });

        $provider->addListener(EntityPostSaveEvent::class, static function (EntityPostSaveEvent $event) use (&$dispatched, &$inTransactionOnPostEvents, $connection, $repository): void {
            $dispatched[] = $event;
            $inTransactionOnPostEvents[] = $connection->inTransaction();
            self::assertNotNull($repository->findById($event->record->id));
        });

        $provider->addListener(EntityTransitionedEvent::class, static function (EntityTransitionedEvent $event) use (&$dispatched, &$inTransactionOnPostEvents, $connection, $repository): void {
            $dispatched[] = $event;
            $inTransactionOnPostEvents[] = $connection->inTransaction();
            self::assertSame($event->toState, $repository->findById($event->record->id)?->state);
        });

        $provider->addListener(EntityPreDeleteEvent::class, static function (EntityPreDeleteEvent $event) use (&$dispatched, &$existsDuringDeleteEvents, $repository): void {
            $dispatched[] = $event;
            $existsDuringDeleteEvents[] = $repository->findById($event->record->id) !== null;
        });

        $provider->addListener(EntityPostDeleteEvent::class, static function (EntityPostDeleteEvent $event) use (&$dispatched, &$inTransactionOnPostEvents, &$existsDuringDeleteEvents, $connection, $repository): void {
            $dispatched[] = $event;
            $inTransactionOnPostEvents[] = $connection->inTransaction();
            $existsDuringDeleteEvents[] = $repository->findById($event->record->id) !== null;
        });

        // 1. Create without explicit slug — EntityPreSaveEvent auto-generates required slug before schema validation
        $created = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: ['title' => 'Hello PhrameCMS'],
            actorId: 'usr_author',
            actorType: ActorType::Human,
            id: 'ent_evt_1',
        );

        self::assertSame('hello-phramecms', $created->fields['slug']);
        self::assertSame('Pending review', $created->fields['status_note']);

        // 2. Update title — EntityPreSaveEvent inspects previousRecord and enriches status_note
        $updated = $repository->update(
            entityId: 'ent_evt_1',
            fields: ['title' => 'Updated Heading'],
            actorId: 'agt_editor',
            actorType: ActorType::Agent,
        );

        self::assertSame('Title changed', $updated->fields['status_note']);

        // 3. Transition draft -> published
        $published = $repository->transition(
            entityId: 'ent_evt_1',
            target: WorkflowState::Published,
            actorId: 'usr_publisher',
            actorType: ActorType::Human,
        );

        // 4. Delete
        $repository->delete('ent_evt_1');

        // Verify exact sequence of all 7 dispatched events across the 5 lifecycle types
        self::assertCount(7, $dispatched);
        self::assertSame([false, false, false, false], $inTransactionOnPostEvents);
        self::assertSame([true, false], $existsDuringDeleteEvents);

        self::assertInstanceOf(EntityPreSaveEvent::class, $dispatched[0]);
        self::assertTrue($dispatched[0]->isNew);
        self::assertSame('ent_evt_1', $dispatched[0]->entityId);
        self::assertSame('content', $dispatched[0]->entityType);
        self::assertSame('article', $dispatched[0]->bundle);
        self::assertSame(WorkflowState::Draft, $dispatched[0]->state);
        self::assertSame('usr_author', $dispatched[0]->actorId);
        self::assertSame(ActorType::Human, $dispatched[0]->actorType);
        self::assertNull($dispatched[0]->previousRecord);

        self::assertInstanceOf(EntityPostSaveEvent::class, $dispatched[1]);
        self::assertSame($created->toArray(), $dispatched[1]->record->toArray());
        self::assertTrue($dispatched[1]->isNew);
        self::assertNull($dispatched[1]->previousRecord);
        self::assertSame('usr_author', $dispatched[1]->actorId);
        self::assertSame(ActorType::Human, $dispatched[1]->actorType);

        self::assertInstanceOf(EntityPreSaveEvent::class, $dispatched[2]);
        self::assertFalse($dispatched[2]->isNew);
        self::assertSame('ent_evt_1', $dispatched[2]->entityId);
        self::assertSame('content', $dispatched[2]->entityType);
        self::assertSame('article', $dispatched[2]->bundle);
        self::assertSame(WorkflowState::Draft, $dispatched[2]->state);
        self::assertSame('agt_editor', $dispatched[2]->actorId);
        self::assertSame(ActorType::Agent, $dispatched[2]->actorType);
        self::assertSame($created->toArray(), $dispatched[2]->previousRecord?->toArray());

        self::assertInstanceOf(EntityPostSaveEvent::class, $dispatched[3]);
        self::assertSame($updated->toArray(), $dispatched[3]->record->toArray());
        self::assertFalse($dispatched[3]->isNew);
        self::assertSame($created->toArray(), $dispatched[3]->previousRecord?->toArray());
        self::assertSame('agt_editor', $dispatched[3]->actorId);
        self::assertSame(ActorType::Agent, $dispatched[3]->actorType);

        self::assertInstanceOf(EntityTransitionedEvent::class, $dispatched[4]);
        self::assertSame($published->toArray(), $dispatched[4]->record->toArray());
        self::assertSame(WorkflowState::Draft, $dispatched[4]->fromState);
        self::assertSame(WorkflowState::Published, $dispatched[4]->toState);
        self::assertSame('usr_publisher', $dispatched[4]->actorId);
        self::assertSame(ActorType::Human, $dispatched[4]->actorType);

        self::assertInstanceOf(EntityPreDeleteEvent::class, $dispatched[5]);
        self::assertSame($published->toArray(), $dispatched[5]->record->toArray());

        self::assertInstanceOf(EntityPostDeleteEvent::class, $dispatched[6]);
        self::assertSame($published->toArray(), $dispatched[6]->record->toArray());
    }

    public function testPreSaveEnrichmentIsValidatedAgainstBundleJsonSchemaBeforePersisting(): void
    {
        $connection = new InMemoryConnection();
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $repository = $this->createArticleRepository($connection, $dispatcher);

        $postSaveCount = 0;
        $state = new class {
            public bool $injectBadSlug = true;
        };

        $provider->addListener(EntityPreSaveEvent::class, static function (EntityPreSaveEvent $event) use ($state): void {
            if ($state->injectBadSlug) {
                $event->setField('slug', 'INVALID SLUG WITH SPACES!');
            }
        });
        $provider->addListener(EntityPostSaveEvent::class, static function () use (&$postSaveCount): void {
            $postSaveCount++;
        });

        try {
            $repository->create('content', 'article', ['title' => 'Bad Enriched', 'slug' => 'valid-slug'], 'usr_1', ActorType::Human, id: 'ent_bad_create');
            self::fail('Expected EntityException when PreSave enrichment violates bundle JSON Schema.');
        } catch (EntityException $e) {
            self::assertStringContainsString('validation failed', $e->getMessage());
        }

        self::assertNull($repository->findById('ent_bad_create'));
        self::assertSame(0, $postSaveCount);

        // Now create a valid entity, then re-enable bad enrichment on update
        $state->injectBadSlug = false;
        $created = $repository->create('content', 'article', ['title' => 'Valid', 'slug' => 'valid-slug'], 'usr_1', ActorType::Human, id: 'ent_valid');
        self::assertSame(1, $postSaveCount);

        $state->injectBadSlug = true;
        try {
            $repository->update('ent_valid', ['title' => 'Attempted Update'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException when PreSave update enrichment violates bundle JSON Schema.');
        } catch (EntityException $e) {
            self::assertStringContainsString('validation failed', $e->getMessage());
        }

        self::assertSame(1, $postSaveCount);
        self::assertSame($created->toArray(), $repository->findById('ent_valid')?->toArray());
    }

    public function testPreSavePropagationStoppingHaltsLowerPriorityListeners(): void
    {
        $connection = new InMemoryConnection();
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $repository = $this->createArticleRepository($connection, $dispatcher);

        $lowPriorityCalled = false;

        $provider->addListener(EntityPreSaveEvent::class, static function (EntityPreSaveEvent $event): void {
            $event->setField('slug', 'from-high-priority');
            $event->stopPropagation();
        }, priority: 100);

        $provider->addListener(EntityPreSaveEvent::class, static function (EntityPreSaveEvent $event) use (&$lowPriorityCalled): void {
            $lowPriorityCalled = true;
            $event->setField('slug', 'from-low-priority');
        }, priority: 10);

        $created = $repository->create('content', 'article', ['title' => 'Priority Test'], 'usr_1', ActorType::Human);

        self::assertFalse($lowPriorityCalled);
        self::assertSame('from-high-priority', $created->fields['slug']);
    }

    public function testPreSaveAndPreDeleteVetoExceptionsAbortCleanlyWithZeroSideEffects(): void
    {
        $connection = new InMemoryConnection();
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $repository = $this->createArticleRepository($connection, $dispatcher);

        $veto = new class {
            public bool $create = true;

            public bool $update = false;

            public bool $delete = false;
        };
        $postSaveCount = 0;
        $postDeleteCount = 0;

        $provider->addListener(EntityPreSaveEvent::class, static function (EntityPreSaveEvent $event) use ($veto): void {
            if ($event->isNew && $veto->create) {
                throw ValidationException::fromResult(ValidationResult::invalid([
                    new ValidationError('/title', 'Title is forbidden by policy.'),
                ]));
            }

            if (!$event->isNew && $veto->update) {
                throw new EntityException('Updates are locked.');
            }
        });
        $provider->addListener(EntityPostSaveEvent::class, static function () use (&$postSaveCount): void {
            $postSaveCount++;
        });
        $provider->addListener(EntityPreDeleteEvent::class, static function () use ($veto): void {
            if ($veto->delete) {
                throw new EntityException('Entity deletion vetoed.');
            }
        });
        $provider->addListener(EntityPostDeleteEvent::class, static function () use (&$postDeleteCount): void {
            $postDeleteCount++;
        });

        // 1. Veto create via ValidationException (must propagate as ValidationException, not wrapped)
        $caughtValidation = null;
        try {
            $repository->create('content', 'article', ['title' => 'Blocked', 'slug' => 'blocked'], 'usr_1', ActorType::Human, id: 'ent_veto_create');
            self::fail('Expected ValidationException from PreSave veto.');
        } catch (Throwable $e) {
            $caughtValidation = $e;
        }
        self::assertInstanceOf(ValidationException::class, $caughtValidation);
        self::assertCount(1, $caughtValidation->errors());
        self::assertSame('Title is forbidden by policy.', $caughtValidation->errors()[0]->message);

        self::assertNull($repository->findById('ent_veto_create'));
        self::assertSame(0, $postSaveCount);

        // 2. Allow create, then veto update
        $veto->create = false;
        $created = $repository->create('content', 'article', ['title' => 'Allowed', 'slug' => 'allowed'], 'usr_1', ActorType::Human, id: 'ent_veto_1');
        self::assertSame(1, $postSaveCount);

        $veto->update = true;
        try {
            $repository->update('ent_veto_1', ['title' => 'Locked Change'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException from PreSave update veto.');
        } catch (EntityException $e) {
            self::assertSame('Updates are locked.', $e->getMessage());
        }

        self::assertSame(1, $postSaveCount);
        self::assertCount(1, $repository->revisions('ent_veto_1'));
        $reloadedAfterVetoUpdate = $repository->findById('ent_veto_1');
        self::assertNotNull($reloadedAfterVetoUpdate);
        self::assertSame($created->toArray(), $reloadedAfterVetoUpdate->toArray());

        // 3. Veto delete
        $veto->delete = true;
        try {
            $repository->delete('ent_veto_1');
            self::fail('Expected EntityException from PreDelete veto.');
        } catch (EntityException $e) {
            self::assertSame('Entity deletion vetoed.', $e->getMessage());
        }

        self::assertSame(0, $postDeleteCount);
        self::assertNotNull($repository->findById('ent_veto_1'));
        self::assertCount(1, $repository->revisions('ent_veto_1'));
    }

    public function testRolledBackTransactionsNeverEmitPostOrTransitionedEvents(): void
    {
        $inner = new InMemoryConnection();
        $connection = new class ($inner) implements ConnectionInterface {
            public bool $failNextCommit = false;

            public function __construct(private readonly InMemoryConnection $inner) {}

            public function driverName(): string
            {
                return $this->inner->driverName();
            }

            public function select(string $sql, array $params = []): array
            {
                return $this->inner->select($sql, $params);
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
                if ($this->failNextCommit) {
                    $this->failNextCommit = false;

                    throw new TransactionException('Simulated DB commit failure.');
                }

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
                $this->beginTransaction();

                try {
                    $result = $callback($this);
                    $this->commit();

                    return $result;
                } catch (Throwable $e) {
                    if ($this->inTransaction()) {
                        $this->rollback();
                    }

                    throw $e;
                }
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

        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $repository = $this->createArticleRepository($connection, $dispatcher);

        /** @var list<class-string> $postEvents */
        $postEvents = [];
        $provider->addListener(EntityPostSaveEvent::class, static function () use (&$postEvents): void {
            $postEvents[] = EntityPostSaveEvent::class;
        });
        $provider->addListener(EntityTransitionedEvent::class, static function () use (&$postEvents): void {
            $postEvents[] = EntityTransitionedEvent::class;
        });
        $provider->addListener(EntityPostDeleteEvent::class, static function () use (&$postEvents): void {
            $postEvents[] = EntityPostDeleteEvent::class;
        });

        // 1. Rollback on create
        $connection->failNextCommit = true;
        try {
            $repository->create('content', 'article', ['title' => 'Rolled Back', 'slug' => 'rolled-back'], 'usr_1', ActorType::Human, id: 'ent_rb_create');
            self::fail('Expected EntityException on commit failure during create.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Simulated DB commit failure', $e->getMessage());
        }
        self::assertNull($repository->findById('ent_rb_create'));
        self::assertSame([], $postEvents);

        // Create succeeds normally -> emits 1 EntityPostSaveEvent
        $created = $repository->create('content', 'article', ['title' => 'Committed', 'slug' => 'committed'], 'usr_1', ActorType::Human, id: 'ent_rb_1');
        self::assertSame([EntityPostSaveEvent::class], $postEvents);

        // 2. Rollback on update
        $connection->failNextCommit = true;
        try {
            $repository->update('ent_rb_1', ['title' => 'Should Roll Back'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException on commit failure during update.');
        } catch (EntityException) {
        }
        $afterUpdateRollback = $repository->findById('ent_rb_1');
        self::assertNotNull($afterUpdateRollback);
        self::assertSame($created->toArray(), $afterUpdateRollback->toArray());
        self::assertSame([EntityPostSaveEvent::class], $postEvents);

        // 3. Rollback on transition
        $connection->failNextCommit = true;
        try {
            $repository->transition('ent_rb_1', WorkflowState::Published, 'usr_1', ActorType::Human);
            self::fail('Expected EntityException on commit failure during transition.');
        } catch (EntityException) {
        }
        $afterTransitionRollback = $repository->findById('ent_rb_1');
        self::assertNotNull($afterTransitionRollback);
        self::assertSame(WorkflowState::Draft, $afterTransitionRollback->state);
        self::assertSame([EntityPostSaveEvent::class], $postEvents);

        // 4. Rollback on delete
        $connection->failNextCommit = true;
        try {
            $repository->delete('ent_rb_1');
            self::fail('Expected EntityException on commit failure during delete.');
        } catch (EntityException) {
        }
        self::assertNotNull($repository->findById('ent_rb_1'));
        self::assertSame([EntityPostSaveEvent::class], $postEvents);
    }

    public function testRepositoryRemainsBackwardCompatibleWhenEventDispatcherIsNull(): void
    {
        $connection = new InMemoryConnection();
        $repository = $this->createArticleRepository($connection, null);

        $created = $repository->create('content', 'article', ['title' => 'No Events', 'slug' => 'no-events'], 'usr_1', ActorType::Human, id: 'ent_null_1');
        $updated = $repository->update($created->id, ['title' => 'Still No Events'], 'usr_1', ActorType::Human);
        $published = $repository->transition($updated->id, WorkflowState::Published, 'usr_1', ActorType::Human);
        $repository->delete($published->id);

        self::assertNull($repository->findById('ent_null_1'));

        // Also ensure null dispatcher inside an outer transaction commits cleanly.
        $connection->transactional(static function () use ($repository): void {
            $nested = $repository->create('content', 'article', ['title' => 'Nested Null', 'slug' => 'nested-null'], 'usr_1', ActorType::Human, id: 'ent_null_2');
            $repository->update($nested->id, ['title' => 'Nested Null Updated'], 'usr_1', ActorType::Human);
            $repository->transition($nested->id, WorkflowState::Published, 'usr_1', ActorType::Human);
            $repository->delete($nested->id);
        });

        self::assertNull($repository->findById('ent_null_2'));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function connectionDriverProvider(): iterable
    {
        yield 'memory' => ['memory'];
        yield 'sqlite' => ['sqlite'];
    }

    #[DataProvider('connectionDriverProvider')]
    public function testOuterTransactionalDefersPostCommitEventsUntilCommitInOrder(string $driver): void
    {
        $connection = $this->createConnectionForDriver($driver);
        (new EntitySchemaInstaller($connection))->install();

        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $repository = $this->createArticleRepository($connection, $dispatcher);

        /** @var list<object> $allEvents */
        $allEvents = [];
        /** @var list<object> $preEvents */
        $preEvents = [];
        /** @var list<object> $postEvents */
        $postEvents = [];
        /** @var list<bool> $inTransactionOnPreEvents */
        $inTransactionOnPreEvents = [];
        /** @var list<bool> $inTransactionOnPostEvents */
        $inTransactionOnPostEvents = [];

        $provider->addListener(EntityPreSaveEvent::class, static function (EntityPreSaveEvent $event) use (&$allEvents, &$preEvents, &$inTransactionOnPreEvents, $connection): void {
            $allEvents[] = $event;
            $preEvents[] = $event;
            $inTransactionOnPreEvents[] = $connection->inTransaction();
        });
        $provider->addListener(EntityPreDeleteEvent::class, static function (EntityPreDeleteEvent $event) use (&$allEvents, &$preEvents, &$inTransactionOnPreEvents, $connection): void {
            $allEvents[] = $event;
            $preEvents[] = $event;
            $inTransactionOnPreEvents[] = $connection->inTransaction();
        });
        $provider->addListener(EntityPostSaveEvent::class, static function (EntityPostSaveEvent $event) use (&$allEvents, &$postEvents, &$inTransactionOnPostEvents, $connection): void {
            $allEvents[] = $event;
            $postEvents[] = $event;
            $inTransactionOnPostEvents[] = $connection->inTransaction();
        });
        $provider->addListener(EntityTransitionedEvent::class, static function (EntityTransitionedEvent $event) use (&$allEvents, &$postEvents, &$inTransactionOnPostEvents, $connection): void {
            $allEvents[] = $event;
            $postEvents[] = $event;
            $inTransactionOnPostEvents[] = $connection->inTransaction();
        });
        $provider->addListener(EntityPostDeleteEvent::class, static function (EntityPostDeleteEvent $event) use (&$allEvents, &$postEvents, &$inTransactionOnPostEvents, $connection): void {
            $allEvents[] = $event;
            $postEvents[] = $event;
            $inTransactionOnPostEvents[] = $connection->inTransaction();
        });

        $created = null;
        $updated = null;
        $published = null;

        $connection->transactional(static function () use (
            $repository,
            &$created,
            &$updated,
            &$published,
            &$preEvents,
            &$postEvents,
        ): void {
            $created = $repository->create(
                entityType: 'content',
                bundle: 'article',
                fields: ['title' => 'Deferred Create', 'slug' => 'deferred-create'],
                actorId: 'usr_author',
                actorType: ActorType::Human,
                id: 'ent_outer_1',
            );
            self::assertCount(1, $preEvents);
            self::assertSame([], $postEvents);

            $updated = $repository->update(
                entityId: 'ent_outer_1',
                fields: ['title' => 'Deferred Update'],
                actorId: 'agt_editor',
                actorType: ActorType::Agent,
            );
            self::assertCount(2, $preEvents);
            self::assertSame([], $postEvents);

            $published = $repository->transition(
                entityId: 'ent_outer_1',
                target: WorkflowState::Published,
                actorId: 'usr_publisher',
                actorType: ActorType::Human,
            );
            self::assertCount(2, $preEvents);
            self::assertSame([], $postEvents);

            $repository->delete('ent_outer_1');
            self::assertCount(3, $preEvents);
            self::assertSame([], $postEvents);
        });

        self::assertFalse($connection->inTransaction());
        self::assertNull($repository->findById('ent_outer_1'));
        self::assertNotNull($created);
        self::assertNotNull($updated);
        self::assertNotNull($published);

        // Pre-events ran synchronously inside the outer transaction; post-events ran strictly after commit.
        self::assertSame([true, true, true], $inTransactionOnPreEvents);
        self::assertSame([false, false, false, false], $inTransactionOnPostEvents);
        self::assertCount(4, $postEvents);
        self::assertCount(7, $allEvents);

        self::assertInstanceOf(EntityPreSaveEvent::class, $allEvents[0]);
        self::assertInstanceOf(EntityPreSaveEvent::class, $allEvents[1]);
        self::assertInstanceOf(EntityPreDeleteEvent::class, $allEvents[2]);

        self::assertInstanceOf(EntityPostSaveEvent::class, $postEvents[0]);
        self::assertTrue($postEvents[0]->isNew);
        self::assertNull($postEvents[0]->previousRecord);
        self::assertSame($created->toArray(), $postEvents[0]->record->toArray());
        self::assertSame('usr_author', $postEvents[0]->actorId);
        self::assertSame(ActorType::Human, $postEvents[0]->actorType);

        self::assertInstanceOf(EntityPostSaveEvent::class, $postEvents[1]);
        self::assertFalse($postEvents[1]->isNew);
        self::assertSame($created->toArray(), $postEvents[1]->previousRecord?->toArray());
        self::assertSame($updated->toArray(), $postEvents[1]->record->toArray());
        self::assertSame('agt_editor', $postEvents[1]->actorId);
        self::assertSame(ActorType::Agent, $postEvents[1]->actorType);

        self::assertInstanceOf(EntityTransitionedEvent::class, $postEvents[2]);
        self::assertSame(WorkflowState::Draft, $postEvents[2]->fromState);
        self::assertSame(WorkflowState::Published, $postEvents[2]->toState);
        self::assertSame($published->toArray(), $postEvents[2]->record->toArray());
        self::assertSame('usr_publisher', $postEvents[2]->actorId);
        self::assertSame(ActorType::Human, $postEvents[2]->actorType);

        self::assertInstanceOf(EntityPostDeleteEvent::class, $postEvents[3]);
        self::assertSame($published->toArray(), $postEvents[3]->record->toArray());
    }

    #[DataProvider('connectionDriverProvider')]
    public function testOuterTransactionRollbackDispatchesZeroPostCommitEventsForEachOperation(string $driver): void
    {
        $connection = $this->createConnectionForDriver($driver);
        (new EntitySchemaInstaller($connection))->install();

        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $repository = $this->createArticleRepository($connection, $dispatcher);

        $recorder = new class {
            /** @var list<object> */
            public array $preEvents = [];

            /** @var list<object> */
            public array $postEvents = [];

            public function reset(): void
            {
                $this->preEvents = [];
                $this->postEvents = [];
            }
        };

        $provider->addListener(EntityPreSaveEvent::class, static function (EntityPreSaveEvent $event) use ($recorder): void {
            $recorder->preEvents[] = $event;
        });
        $provider->addListener(EntityPreDeleteEvent::class, static function (EntityPreDeleteEvent $event) use ($recorder): void {
            $recorder->preEvents[] = $event;
        });
        $provider->addListener(EntityPostSaveEvent::class, static function (EntityPostSaveEvent $event) use ($recorder): void {
            $recorder->postEvents[] = $event;
        });
        $provider->addListener(EntityTransitionedEvent::class, static function (EntityTransitionedEvent $event) use ($recorder): void {
            $recorder->postEvents[] = $event;
        });
        $provider->addListener(EntityPostDeleteEvent::class, static function (EntityPostDeleteEvent $event) use ($recorder): void {
            $recorder->postEvents[] = $event;
        });

        // 1. Rollback after create()
        $caughtCreate = null;
        try {
            $connection->transactional(static function () use ($repository, $recorder): void {
                $repository->create('content', 'article', ['title' => 'Temp', 'slug' => 'temp'], 'usr_1', ActorType::Human, id: 'ent_outer_rb_create');
                self::assertNotNull($repository->findById('ent_outer_rb_create'));
                self::assertSame([], $recorder->postEvents);

                throw new RuntimeException('Abort outer create');
            });
        } catch (RuntimeException $e) {
            $caughtCreate = $e;
        }
        self::assertInstanceOf(RuntimeException::class, $caughtCreate);
        self::assertSame('Abort outer create', $caughtCreate->getMessage());

        self::assertFalse($connection->inTransaction());
        self::assertNull($repository->findById('ent_outer_rb_create'));
        self::assertCount(1, $recorder->preEvents);
        self::assertSame([], $recorder->postEvents);

        // Seed a committed entity for update/transition/delete rollback scenarios
        $seeded = $repository->create('content', 'article', ['title' => 'Seeded', 'slug' => 'seeded'], 'usr_1', ActorType::Human, id: 'ent_outer_rb_seed');
        self::assertCount(1, $recorder->postEvents);
        $recorder->reset();

        // 2. Rollback after update()
        $caughtUpdate = null;
        try {
            $connection->transactional(static function () use ($repository, $recorder): void {
                $repository->update('ent_outer_rb_seed', ['title' => 'Rolled Back Title'], 'usr_1', ActorType::Human);
                self::assertSame([], $recorder->postEvents);

                throw new RuntimeException('Abort outer update');
            });
        } catch (RuntimeException $e) {
            $caughtUpdate = $e;
        }
        self::assertInstanceOf(RuntimeException::class, $caughtUpdate);
        self::assertSame('Abort outer update', $caughtUpdate->getMessage());

        $afterUpdateRollback = $repository->findById('ent_outer_rb_seed');
        self::assertNotNull($afterUpdateRollback);
        self::assertSame($seeded->toArray(), $afterUpdateRollback->toArray());
        self::assertCount(1, $recorder->preEvents);
        self::assertSame([], $recorder->postEvents);

        // 3. Rollback after transition()
        $recorder->reset();
        $caughtTransition = null;
        try {
            $connection->transactional(static function () use ($repository, $recorder): void {
                $repository->transition('ent_outer_rb_seed', WorkflowState::Published, 'usr_1', ActorType::Human);
                self::assertSame([], $recorder->postEvents);

                throw new RuntimeException('Abort outer transition');
            });
        } catch (RuntimeException $e) {
            $caughtTransition = $e;
        }
        self::assertInstanceOf(RuntimeException::class, $caughtTransition);
        self::assertSame('Abort outer transition', $caughtTransition->getMessage());

        $afterTransitionRollback = $repository->findById('ent_outer_rb_seed');
        self::assertNotNull($afterTransitionRollback);
        self::assertSame(WorkflowState::Draft, $afterTransitionRollback->state);
        self::assertSame([], $recorder->postEvents);

        // 4. Rollback after delete()
        $recorder->reset();
        $caughtDelete = null;
        try {
            $connection->transactional(static function () use ($repository, $recorder): void {
                $repository->delete('ent_outer_rb_seed');
                self::assertNull($repository->findById('ent_outer_rb_seed'));
                self::assertSame([], $recorder->postEvents);

                throw new RuntimeException('Abort outer delete');
            });
        } catch (RuntimeException $e) {
            $caughtDelete = $e;
        }
        self::assertInstanceOf(RuntimeException::class, $caughtDelete);
        self::assertSame('Abort outer delete', $caughtDelete->getMessage());

        self::assertNotNull($repository->findById('ent_outer_rb_seed'));
        self::assertCount(1, $recorder->preEvents);
        self::assertSame([], $recorder->postEvents);

        // 5. Subsequent committed transaction fires only its own event (no stale queued callbacks leaked)
        $recorder->reset();
        $committedUpdate = $connection->transactional(static function () use ($repository): EntityRecord {
            return $repository->update('ent_outer_rb_seed', ['title' => 'Committed After Rollbacks'], 'usr_2', ActorType::Human);
        });

        self::assertCount(1, $recorder->postEvents);
        self::assertInstanceOf(EntityPostSaveEvent::class, $recorder->postEvents[0]);
        self::assertSame($committedUpdate->toArray(), $recorder->postEvents[0]->record->toArray());
        self::assertSame('Committed After Rollbacks', $repository->findById('ent_outer_rb_seed')->fields['title']);
    }

    #[DataProvider('connectionDriverProvider')]
    public function testManualBeginTransactionAndNestedTransactionsDeferAndDiscardPostCommitEvents(string $driver): void
    {
        $connection = $this->createConnectionForDriver($driver);
        (new EntitySchemaInstaller($connection))->install();

        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $repository = $this->createArticleRepository($connection, $dispatcher);

        $postEvents = self::newEventList();
        $inTransactionFlags = self::newBoolList();

        $provider->addListener(EntityPostSaveEvent::class, static function (EntityPostSaveEvent $event) use (&$postEvents, &$inTransactionFlags, $connection): void {
            $postEvents[] = $event;
            $inTransactionFlags[] = $connection->inTransaction();
        });

        // 1. Manual beginTransaction() + commit()
        $connection->beginTransaction();
        $created = $repository->create('content', 'article', ['title' => 'Manual Commit', 'slug' => 'manual-commit'], 'usr_1', ActorType::Human, id: 'ent_manual_1');
        self::assertEmptyEventList($postEvents);

        $connection->commit();
        self::assertCount(1, $postEvents);
        self::assertSame([false], $inTransactionFlags);
        self::assertInstanceOf(EntityPostSaveEvent::class, $postEvents[0]);
        self::assertSame($created->toArray(), $postEvents[0]->record->toArray());

        // 2. Manual beginTransaction() + rollback()
        $postEvents = self::newEventList();
        $inTransactionFlags = self::newBoolList();
        $connection->beginTransaction();
        $repository->update('ent_manual_1', ['title' => 'Manual Rollback'], 'usr_1', ActorType::Human);
        self::assertEmptyEventList($postEvents);
        $connection->rollback();
        self::assertEmptyEventList($postEvents);
        $afterManualRollback = $repository->findById('ent_manual_1');
        self::assertNotNull($afterManualRollback);
        self::assertSame('Manual Commit', $afterManualRollback->fields['title']);

        // 3. Nested transactional(): inner commits, outer commits -> fires only after outermost commit
        $postEvents = self::newEventList();
        $inTransactionFlags = self::newBoolList();
        $connection->transactional(static function () use ($connection, $repository, &$postEvents): void {
            $connection->transactional(static function () use ($repository): void {
                $repository->update('ent_manual_1', ['title' => 'Nested Committed'], 'usr_1', ActorType::Human);
            });
            // Inner transaction committed, but outer is still open -> must still be deferred!
            self::assertEmptyEventList($postEvents);
        });
        self::assertCount(1, $postEvents);
        self::assertSame([false], $inTransactionFlags);
        $afterNestedCommit = $repository->findById('ent_manual_1');
        self::assertNotNull($afterNestedCommit);
        self::assertSame('Nested Committed', $afterNestedCommit->fields['title']);

        // 4. Nested transactional(): inner commits, outer rolls back -> zero post-commit events
        $postEvents = self::newEventList();
        $caughtNested = null;
        try {
            $connection->transactional(static function () use ($connection, $repository, &$postEvents): void {
                $connection->transactional(static function () use ($repository): void {
                    $repository->update('ent_manual_1', ['title' => 'Nested Rolled Back'], 'usr_1', ActorType::Human);
                });
                self::assertEmptyEventList($postEvents);

                throw new RuntimeException('Outer rollback after inner commit');
            });
        } catch (RuntimeException $e) {
            $caughtNested = $e;
        }
        self::assertInstanceOf(RuntimeException::class, $caughtNested);
        self::assertSame('Outer rollback after inner commit', $caughtNested->getMessage());

        self::assertEmptyEventList($postEvents);
        $afterNestedRollback = $repository->findById('ent_manual_1');
        self::assertNotNull($afterNestedRollback);
        self::assertSame('Nested Committed', $afterNestedRollback->fields['title']);
    }

    public function testStandaloneCallsOnSqliteFirePreAndPostEventsIdentically(): void
    {
        $connection = $this->createConnectionForDriver('sqlite');
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $repository = $this->createArticleRepository($connection, $dispatcher);

        /** @var list<class-string> $sequence */
        $sequence = [];
        /** @var list<bool> $inTransactionOnPost */
        $inTransactionOnPost = [];

        $provider->addListener(EntityPreSaveEvent::class, static function (EntityPreSaveEvent $event) use (&$sequence): void {
            $sequence[] = $event::class;
        });
        $provider->addListener(EntityPostSaveEvent::class, static function (EntityPostSaveEvent $event) use (&$sequence, &$inTransactionOnPost, $connection, $repository): void {
            $sequence[] = $event::class;
            $inTransactionOnPost[] = $connection->inTransaction();
            self::assertNotNull($repository->findById($event->record->id));
        });
        $provider->addListener(EntityTransitionedEvent::class, static function (EntityTransitionedEvent $event) use (&$sequence, &$inTransactionOnPost, $connection, $repository): void {
            $sequence[] = $event::class;
            $inTransactionOnPost[] = $connection->inTransaction();
            self::assertSame($event->toState, $repository->findById($event->record->id)?->state);
        });
        $provider->addListener(EntityPreDeleteEvent::class, static function (EntityPreDeleteEvent $event) use (&$sequence): void {
            $sequence[] = $event::class;
        });
        $provider->addListener(EntityPostDeleteEvent::class, static function (EntityPostDeleteEvent $event) use (&$sequence, &$inTransactionOnPost, $connection, $repository): void {
            $sequence[] = $event::class;
            $inTransactionOnPost[] = $connection->inTransaction();
            self::assertNull($repository->findById($event->record->id));
        });

        $repository->create('content', 'article', ['title' => 'SQLite Standalone', 'slug' => 'sqlite-standalone'], 'usr_1', ActorType::Human, id: 'ent_sqlite_standalone');
        $repository->update('ent_sqlite_standalone', ['title' => 'SQLite Updated'], 'usr_1', ActorType::Human);
        $repository->transition('ent_sqlite_standalone', WorkflowState::Published, 'usr_1', ActorType::Human);
        $repository->delete('ent_sqlite_standalone');

        self::assertSame([
            EntityPreSaveEvent::class,
            EntityPostSaveEvent::class,
            EntityPreSaveEvent::class,
            EntityPostSaveEvent::class,
            EntityTransitionedEvent::class,
            EntityPreDeleteEvent::class,
            EntityPostDeleteEvent::class,
        ], $sequence);
        self::assertSame([false, false, false, false], $inTransactionOnPost);
    }

    /**
     * @return list<object>
     */
    private static function newEventList(): array
    {
        return [];
    }

    /**
     * @return list<bool>
     */
    private static function newBoolList(): array
    {
        return [];
    }

    /**
     * @param list<object> $events
     */
    private static function assertEmptyEventList(array $events): void
    {
        self::assertSame([], $events);
    }

    private function createConnectionForDriver(string $driver): ConnectionInterface
    {
        if ($driver === 'sqlite') {
            if (!extension_loaded('pdo_sqlite')) {
                self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
            }

            return DbalConnection::fromDsn('sqlite::memory:');
        }

        return new InMemoryConnection();
    }

    private function createArticleRepository(
        ConnectionInterface $connection,
        ?EventDispatcher $eventDispatcher,
    ): DatabaseEntityRepository {
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article', defaultState: WorkflowState::Draft));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'status_note', 'string'));

        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'slug', 'Slug', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'status_note', 'Status Note', defaultValue: 'Pending review'));

        return new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            eventDispatcher: $eventDispatcher,
        );
    }
}
