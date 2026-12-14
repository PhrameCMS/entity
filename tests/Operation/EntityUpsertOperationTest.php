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
use PhrameCms\Entity\Event\EntityTransitionedEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Operation\EntityUpsertOperation;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final class EntityUpsertOperationTest extends TestCase
{
    public function testCreateNoopAndIdempotentUpdateByIdAndRejectCrossBundleCollision(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $kernel = $this->bootKernel(auditLogger: $auditLogger);
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);
        $editor = $this->fullActor('editor');

        // 1. Create via entity.upsert by explicit id
        $created = $bus->execute(new OperationRequest(
            operation: 'entity.upsert',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_upsert_1',
                'fields' => ['title' => 'First Title', 'slug' => 'first-title'],
                'log_message' => 'Initial upsert create',
            ],
            context: new ExecutionContext($editor, 'u-1'),
        ));

        self::assertFalse($created->dryRun);
        self::assertSame('create', $created->data['action']);
        self::assertTrue($created->data['created']);
        self::assertSame('art_upsert_1', $created->target);
        self::assertNull($created->beforeHash);
        self::assertNotNull($created->afterHash);
        $createdEntity = self::requireMap($created->data['entity']);
        self::assertSame('art_upsert_1', $createdEntity['id']);
        self::assertSame('draft', $createdEntity['state']);
        self::assertSame('First Title [draft]', $createdEntity['display_label']);
        $createdDiff = self::requireMap($created->data['diff']);
        self::assertNull($createdDiff['before']);
        self::assertSame($createdEntity, $createdDiff['after']);
        self::assertCount(1, $repo->revisions('art_upsert_1'));
        self::assertCount(1, $auditLogger->all());
        self::assertSame('entity.upsert', $auditLogger->all()[0]->operation);

        // 2. Idempotent repeat with identical fields returns action: 'noop' without creating a new revision
        $noop = $bus->execute(new OperationRequest(
            operation: 'entity.upsert',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_upsert_1',
                'fields' => ['title' => 'First Title', 'slug' => 'first-title'],
            ],
            context: new ExecutionContext($editor, 'u-2'),
        ));

        self::assertFalse($noop->dryRun);
        self::assertSame('noop', $noop->data['action']);
        self::assertFalse($noop->data['created']);
        self::assertSame('art_upsert_1', $noop->target);
        self::assertSame($noop->beforeHash, $noop->afterHash);
        $noopDiff = self::requireMap($noop->data['diff']);
        self::assertSame($noopDiff['before'], $noopDiff['after']);
        self::assertCount(1, $repo->revisions('art_upsert_1'));

        // 3. Updating fields returns action: 'update' and appends one revision
        $updated = $bus->execute(new OperationRequest(
            operation: 'entity.upsert',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_upsert_1',
                'fields' => ['title' => 'Updated Title'],
                'log_message' => 'Title changed',
            ],
            context: new ExecutionContext($editor, 'u-3'),
        ));

        self::assertSame('update', $updated->data['action']);
        self::assertFalse($updated->data['created']);
        self::assertSame('art_upsert_1', $updated->target);
        self::assertNotSame($updated->beforeHash, $updated->afterHash);
        $updatedEntity = self::requireMap($updated->data['entity']);
        self::assertSame('Updated Title', self::requireMap($updatedEntity['fields'])['title']);
        self::assertSame('first-title', self::requireMap($updatedEntity['fields'])['slug']);
        self::assertCount(2, $repo->revisions('art_upsert_1'));
        self::assertSame('Title changed', $repo->revisions('art_upsert_1')[0]->logMessage);

        // 4. Cross-bundle id collision (same entity_type, different bundle) is rejected with SchemaConflictException without leaking foreign bundle
        foreach ([false, true] as $dryRun) {
            try {
                $bus->execute(new OperationRequest(
                    operation: 'entity.upsert',
                    input: [
                        'entity_type' => 'node',
                        'bundle' => 'page',
                        'id' => 'art_upsert_1',
                        'fields' => ['title' => 'Hijack Page', 'slug' => 'hijack-page'],
                    ],
                    context: new ExecutionContext($editor, 'u-4-' . (int) $dryRun, dryRun: $dryRun),
                ));
                self::fail('Expected SchemaConflictException for cross-bundle ID collision.');
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString('art_upsert_1', $e->getMessage());
                self::assertStringContainsString('node.page', $e->getMessage());
                self::assertStringNotContainsString('article', $e->getMessage());
            }
        }

        // 5. Cross-entity-type id collision is also rejected with SchemaConflictException without leaking foreign entityType or bundle
        try {
            $bus->execute(new OperationRequest(
                operation: 'entity.upsert',
                input: [
                    'entity_type' => 'taxonomy',
                    'bundle' => 'tag',
                    'id' => 'art_upsert_1',
                    'fields' => ['name' => 'Hijack Tag'],
                ],
                context: new ExecutionContext($editor, 'u-5'),
            ));
            self::fail('Expected SchemaConflictException for cross-entity-type ID collision.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('art_upsert_1', $e->getMessage());
            self::assertStringContainsString('taxonomy.tag', $e->getMessage());
            self::assertStringNotContainsString('node', $e->getMessage());
            self::assertStringNotContainsString('article', $e->getMessage());
        }

        // Original entity remains untouched
        $stillArticle = $repo->findById('art_upsert_1');
        self::assertNotNull($stillArticle);
        self::assertSame('node', $stillArticle->entityType);
        self::assertSame('article', $stillArticle->bundle);
        self::assertSame('Updated Title', $stillArticle->fields['title']);
    }

    public function testCreateAndUpdateByMatchByUniqueFieldAcrossAllStatesAndNormalization(): void
    {
        $kernel = $this->bootKernel();
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);
        $editor = $this->fullActor('editor');

        // 1. Create via match_by: 'slug'
        $created = $bus->execute(new OperationRequest(
            operation: 'entity.upsert',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'slug',
                'fields' => [
                    'title' => 'Slugged Article',
                    'slug' => 'slugged-article',
                    'accent_color' => '#AABBCC',
                ],
            ],
            context: new ExecutionContext($editor, 'm-1'),
        ));

        self::assertSame('create', $created->data['action']);
        self::assertTrue($created->data['created']);
        $articleId = (string) $created->target;
        self::assertNotSame('', $articleId);

        // 2. Match by unique slug in same bundle updates the existing entity
        $updated = $bus->execute(new OperationRequest(
            operation: 'entity.upsert',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'slug',
                'fields' => [
                    'title' => 'Slugged Article v2',
                    'slug' => 'slugged-article',
                ],
            ],
            context: new ExecutionContext($editor, 'm-2'),
        ));

        self::assertSame('update', $updated->data['action']);
        self::assertFalse($updated->data['created']);
        self::assertSame($articleId, $updated->target);
        self::assertSame('Slugged Article v2', self::requireMap(self::requireMap($updated->data['entity'])['fields'])['title']);

        // 3. Match by normalized unique field value (color '#AABBCC' normalizes to '#aabbcc')
        $colorNoop = $bus->execute(new OperationRequest(
            operation: 'entity.upsert',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'accent_color',
                'fields' => [
                    'accent_color' => '#AABBCC',
                ],
            ],
            context: new ExecutionContext($editor, 'm-2b'),
        ));

        self::assertSame('noop', $colorNoop->data['action']);
        self::assertFalse($colorNoop->data['created']);
        self::assertSame($articleId, $colorNoop->target);

        // 4. Same slug in DIFFERENT bundle (node.page) creates a separate page entity without touching node.article
        $pageCreated = $bus->execute(new OperationRequest(
            operation: 'entity.upsert',
            input: [
                'entity_type' => 'node',
                'bundle' => 'page',
                'match_by' => 'slug',
                'fields' => [
                    'title' => 'Page With Same Slug',
                    'slug' => 'slugged-article',
                ],
            ],
            context: new ExecutionContext($editor, 'm-3'),
        ));

        self::assertSame('create', $pageCreated->data['action']);
        self::assertTrue($pageCreated->data['created']);
        self::assertNotSame($articleId, $pageCreated->target);

        // 5. Matching works across ALL workflow states (in_review, published, archived)
        foreach (['in_review', 'published', 'archived'] as $idx => $state) {
            $bus->execute(new OperationRequest(
                operation: 'entity.transition',
                input: ['id' => $articleId, 'state' => $state],
                context: new ExecutionContext($editor, 'm-tr-' . $idx),
            ));

            $res = $bus->execute(new OperationRequest(
                operation: 'entity.upsert',
                input: [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'slug',
                    'fields' => [
                        'title' => 'Updated in ' . $state,
                        'slug' => 'slugged-article',
                    ],
                ],
                context: new ExecutionContext($editor, 'm-st-' . $idx),
            ));

            self::assertSame('update', $res->data['action']);
            self::assertFalse($res->data['created']);
            self::assertSame($articleId, $res->target);
            self::assertSame($state, self::requireMap($res->data['entity'])['state']);
            $persisted = $repo->findById($articleId);
            self::assertNotNull($persisted);
            self::assertSame('Updated in ' . $state, $persisted->fields['title']);
        }
    }

    public function testMatchKeyValidationRejectsInvalidNonUniqueMissingNullAmbiguousAndNeither(): void
    {
        $kernel = $this->bootKernel();
        $bus = $this->bus($kernel);
        $editor = $this->fullActor('editor');

        // 1. Neither id nor match_by
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'A', 'slug' => 'a']],
                new ExecutionContext($editor, 'v-1'),
            ));
            self::fail('Expected ValidationException when neither id nor match_by is provided.');
        } catch (ValidationException $e) {
            self::assertSame('', $e->errors()[0]->path);
            self::assertSame('required', $e->errors()[0]->keyword);
        }

        // 2. Both id and match_by
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => 'art_both',
                    'match_by' => 'slug',
                    'fields' => ['title' => 'A', 'slug' => 'a'],
                ],
                new ExecutionContext($editor, 'v-2'),
            ));
            self::fail('Expected ValidationException when both id and match_by are provided.');
        } catch (ValidationException $e) {
            self::assertSame('/match_by', $e->errors()[0]->path);
            self::assertSame('oneOf', $e->errors()[0]->keyword);
        }

        // 3. Non-unique match_by field ('title')
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'title',
                    'fields' => ['title' => 'A', 'slug' => 'a'],
                ],
                new ExecutionContext($editor, 'v-3'),
            ));
            self::fail('Expected ValidationException for non-unique match_by field.');
        } catch (ValidationException $e) {
            self::assertSame('/match_by', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }

        // 4. Unknown/unattached match_by field
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'nonexistent_field',
                    'fields' => ['title' => 'A', 'slug' => 'a'],
                ],
                new ExecutionContext($editor, 'v-4'),
            ));
            self::fail('Expected ValidationException for unknown match_by field.');
        } catch (ValidationException $e) {
            self::assertSame('/match_by', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }

        // 5. Missing match_by value in fields
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'slug',
                    'fields' => ['title' => 'Missing Slug'],
                ],
                new ExecutionContext($editor, 'v-5'),
            ));
            self::fail('Expected ValidationException when match_by field is missing.');
        } catch (ValidationException $e) {
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('required', $e->errors()[0]->keyword);
        }

        // 6. Null match_by value in fields
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'slug',
                    'fields' => ['title' => 'Null Slug', 'slug' => null],
                ],
                new ExecutionContext($editor, 'v-6'),
            ));
            self::fail('Expected ValidationException when match_by field is null.');
        } catch (ValidationException $e) {
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('required', $e->errors()[0]->keyword);
        }

        // 7. Invalid value format for match_by field
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'slug',
                    'fields' => ['title' => 'Bad Slug', 'slug' => 'INVALID SLUG!'],
                ],
                new ExecutionContext($editor, 'v-7'),
            ));
            self::fail('Expected ValidationException for invalid match_by field value.');
        } catch (ValidationException $e) {
            self::assertSame('/slug', $e->errors()[0]->path);
        }

        // 8. Whitespace-only id rejected with ValidationException on /id
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => '   ',
                    'fields' => ['title' => 'Blank ID', 'slug' => 'blank-id'],
                ],
                new ExecutionContext($editor, 'v-8'),
            ));
            self::fail('Expected ValidationException for whitespace-only id.');
        } catch (ValidationException $e) {
            self::assertSame('/id', $e->errors()[0]->path);
        }
    }

    public function testWorkflowStatePreservationTransitionsPermissionsAndAtomicity(): void
    {
        $subscriber = new class implements EventSubscriberInterface {
            /** @var list<string> */
            public array $eventLog = [];

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(EntityPreSaveEvent::class, 'onPreSave'),
                    new EventSubscription(EntityPostSaveEvent::class, 'onPostSave'),
                    new EventSubscription(EntityTransitionedEvent::class, 'onTransitioned'),
                ];
            }

            public function onPreSave(EntityPreSaveEvent $event): void
            {
                $this->eventLog[] = 'pre_save:' . $event->entityId;
            }

            public function onPostSave(EntityPostSaveEvent $event): void
            {
                $this->eventLog[] = 'post_save:' . $event->record->id;
            }

            public function onTransitioned(EntityTransitionedEvent $event): void
            {
                $this->eventLog[] = 'transitioned:' . $event->record->id . ':' . $event->toState->value;
            }
        };

        $enforcer = $this->createPolicyEnforcer();
        $kernel = $this->bootKernel(enforcer: $enforcer, subscriber: $subscriber);
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);

        $upsertOp = $kernel->container()->get(EntityUpsertOperation::class);
        self::assertInstanceOf(EntityUpsertOperation::class, $upsertOp);
        $upsertMeta = $upsertOp->metadata();
        self::assertSame(['entity.*.*.create', 'entity.*.*.update'], $upsertMeta->discoveryPermissionPatterns);
        $stateProps = self::requireMap(self::requireMap($upsertMeta->inputSchema['properties'])['state']);
        self::assertIsString($stateProps['description'] ?? null);
        self::assertStringContainsString('publish permission', $stateProps['description']);
        self::assertStringNotContainsString('transition permission', $stateProps['description']);

        $creatorPublisher = $this->actor('creator_pub', [
            'entity.node.article.create',
            'entity.node.article.publish',
        ]);
        $updateOnly = $this->actor('update_only', [
            'entity.node.article.update',
        ]);
        $updateAndTransition = $this->actor('updater_trans', [
            'entity.node.article.update',
            'entity.node.article.transition',
        ]);
        $updateAndPublish = $this->actor('updater_pub', [
            'entity.node.article.update',
            'entity.node.article.publish',
        ]);

        // 1. Seed a draft entity and a published entity
        $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_draft',
                'fields' => ['title' => 'Draft Post', 'slug' => 'draft-post'],
                'state' => 'draft',
            ],
            new ExecutionContext($creatorPublisher, 'wf-0'),
        ));

        $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_pub',
                'fields' => ['title' => 'Published Post', 'slug' => 'published-post'],
                'state' => 'published',
            ],
            new ExecutionContext($creatorPublisher, 'wf-1'),
        ));
        $seeded = $repo->findById('art_pub');
        self::assertNotNull($seeded);
        self::assertSame('published', $seeded->state->value);

        // 2. Update omitting state preserves 'published' even with only .update permission
        $preserved = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_pub',
                'fields' => ['title' => 'Published Post v2'],
            ],
            new ExecutionContext($updateOnly, 'wf-2'),
        ));
        self::assertSame('update', $preserved->data['action']);
        self::assertSame('published', self::requireMap($preserved->data['entity'])['state']);
        $afterPreserve = $repo->findById('art_pub');
        self::assertNotNull($afterPreserve);
        self::assertSame('published', $afterPreserve->state->value);

        // 3. Passing the SAME state ('published') does NOT require .publish permission
        $sameState = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_pub',
                'fields' => ['title' => 'Published Post v2'],
                'state' => 'published',
            ],
            new ExecutionContext($updateOnly, 'wf-3'),
        ));
        self::assertSame('noop', $sameState->data['action']);
        self::assertSame('published', self::requireMap($sameState->data['entity'])['state']);

        // 4. Actor with .update transitions draft -> in_review cleanly without .publish or .transition
        $inReview = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_draft',
                'fields' => ['title' => 'Draft Post Ready'],
                'state' => 'in_review',
            ],
            new ExecutionContext($updateOnly, 'wf-4a'),
        ));
        self::assertSame('update', $inReview->data['action']);
        self::assertSame('in_review', self::requireMap($inReview->data['entity'])['state']);

        // 5. Actor with .update + .transition (WITHOUT .publish) is DENIED publishing an existing entity (live + dry-run)
        foreach ([false, true] as $dryRun) {
            try {
                $bus->execute(new OperationRequest(
                    'entity.upsert',
                    [
                        'entity_type' => 'node',
                        'bundle' => 'article',
                        'id' => 'art_draft',
                        'fields' => ['title' => 'Should Not Publish'],
                        'state' => 'published',
                    ],
                    new ExecutionContext($updateAndTransition, 'wf-4b-' . (int) $dryRun, dryRun: $dryRun),
                ));
                self::fail('Expected AuthorizationException when missing .publish permission.');
            } catch (AuthorizationException $e) {
                self::assertSame(['entity.node.article.publish'], $e->requiredPermissions());
            }
        }
        $afterDeniedPublish = $repo->findById('art_draft');
        self::assertNotNull($afterDeniedPublish);
        self::assertSame('Draft Post Ready', $afterDeniedPublish->fields['title']);
        self::assertSame('in_review', $afterDeniedPublish->state->value);

        // 6. Actor with .update + .publish succeeds publishing an existing entity atomically
        $checkOffset = count($enforcer->checks);
        $subscriber->eventLog = [];
        $nowPublished = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_draft',
                'fields' => ['title' => 'Published From Review'],
                'state' => 'published',
            ],
            new ExecutionContext($updateAndPublish, 'wf-4c'),
        ));
        self::assertSame('update', $nowPublished->data['action']);
        self::assertSame('published', self::requireMap($nowPublished->data['entity'])['state']);
        self::assertSame(
            ['pre_save:art_draft', 'post_save:art_draft', 'transitioned:art_draft:published'],
            $subscriber->eventLog,
        );
        $publishChecks = array_values(array_filter(
            array_slice($enforcer->checks, $checkOffset),
            static fn(array $check): bool => $check['permissions'] === ['entity.node.article.publish'],
        ));
        self::assertCount(1, $publishChecks);
        self::assertSame('published', $publishChecks[0]['context']['target_state'] ?? null);
        self::assertSame('node', $publishChecks[0]['context']['entity_type'] ?? null);
        self::assertSame('article', $publishChecks[0]['context']['bundle'] ?? null);

        // 7. Disallowed transition (published -> in_review) fails with InvalidWorkflowTransitionException
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => 'art_pub',
                    'fields' => ['title' => 'Disallowed Transition'],
                    'state' => 'in_review',
                ],
                new ExecutionContext($updateOnly, 'wf-5'),
            ));
            self::fail('Expected InvalidWorkflowTransitionException for published -> in_review.');
        } catch (InvalidWorkflowTransitionException $e) {
            self::assertStringContainsString('published', $e->getMessage());
            self::assertStringContainsString('in_review', $e->getMessage());
        }
        $afterDisallowed = $repo->findById('art_pub');
        self::assertNotNull($afterDisallowed);
        self::assertSame('Published Post v2', $afterDisallowed->fields['title']);

        // 8. Valid field update + non-published state transition with .update succeeds atomically
        $subscriber->eventLog = [];
        $archived = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_pub',
                'fields' => ['title' => 'Archived Post'],
                'state' => 'archived',
                'log_message' => 'Retiring post',
            ],
            new ExecutionContext($updateOnly, 'wf-6'),
        ));
        self::assertSame('update', $archived->data['action']);
        self::assertFalse($archived->data['created']);
        $archivedEntity = self::requireMap($archived->data['entity']);
        self::assertSame('archived', $archivedEntity['state']);
        self::assertSame('Archived Post', self::requireMap($archivedEntity['fields'])['title']);
        self::assertSame('Archived Post [archived]', $archivedEntity['display_label']);
        self::assertSame(
            ['pre_save:art_pub', 'post_save:art_pub', 'transitioned:art_pub:archived'],
            $subscriber->eventLog,
        );

        // 9. State-only change (no field change) transitions cleanly without appending a redundant field-only revision
        $revCountBefore = count($repo->revisions('art_pub'));
        $subscriber->eventLog = [];
        $backToDraft = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_pub',
                'fields' => ['title' => 'Archived Post'],
                'state' => 'draft',
            ],
            new ExecutionContext($updateOnly, 'wf-7'),
        ));
        self::assertSame('update', $backToDraft->data['action']);
        self::assertSame('draft', self::requireMap($backToDraft->data['entity'])['state']);
        self::assertCount($revCountBefore + 1, $repo->revisions('art_pub'));
        self::assertSame(['transitioned:art_pub:draft'], $subscriber->eventLog);

        // 10. Disallowed transition from archived -> published fails with InvalidWorkflowTransitionException for .update + .publish actor
        $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_pub',
                'fields' => [],
                'state' => 'archived',
            ],
            new ExecutionContext($updateOnly, 'wf-8a'),
        ));
        $this->expectException(InvalidWorkflowTransitionException::class);
        $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_pub',
                'fields' => ['title' => 'Skip Draft'],
                'state' => 'published',
            ],
            new ExecutionContext($updateAndPublish, 'wf-8b'),
        ));
    }

    public function testRbacStrictSeparationBetweenCreateOnlyUpdateOnlyAndUnauthorizedActors(): void
    {
        $enforcer = $this->createPolicyEnforcer();
        $kernel = $this->bootKernel(enforcer: $enforcer);
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);

        $createOnly = $this->actor('creator_only', ['entity.node.article.create', 'entity.node.auto_pub.create']);
        $updateOnly = $this->actor('updater_only', ['entity.node.article.update']);
        $nobody = $this->actor('nobody', []);

        // 1. Actor with only .create can create new draft entity
        $created = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'slug',
                'fields' => ['title' => 'Created By Creator', 'slug' => 'creator-post'],
            ],
            new ExecutionContext($createOnly, 'rbac-1'),
        ));
        self::assertSame('create', $created->data['action']);
        self::assertTrue($created->data['created']);

        // 2. Actor with only .create FAILS on update of that existing entity
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'slug',
                    'fields' => ['title' => 'Attempt Update', 'slug' => 'creator-post'],
                ],
                new ExecutionContext($createOnly, 'rbac-2'),
            ));
            self::fail('Expected AuthorizationException for create-only actor updating existing entity.');
        } catch (AuthorizationException $e) {
            self::assertSame(['entity.node.article.update'], $e->requiredPermissions());
        }

        // 3. Actor with only .update SUCCEEDS on update of existing entity
        $updated = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'slug',
                'fields' => ['title' => 'Updated By Updater', 'slug' => 'creator-post'],
            ],
            new ExecutionContext($updateOnly, 'rbac-3'),
        ));
        self::assertSame('update', $updated->data['action']);
        self::assertFalse($updated->data['created']);

        // 4. Actor with only .update FAILS on create of non-existing entity
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'slug',
                    'fields' => ['title' => 'Attempt Create', 'slug' => 'brand-new-slug'],
                ],
                new ExecutionContext($updateOnly, 'rbac-4'),
            ));
            self::fail('Expected AuthorizationException for update-only actor creating new entity.');
        } catch (AuthorizationException $e) {
            self::assertSame(['entity.node.article.create'], $e->requiredPermissions());
        }

        // 5. Actor with neither .create nor .update is rejected upfront before schema/DB lookup
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'title', // non-unique, must still fail RBAC first
                    'fields' => ['title' => 'Probe'],
                ],
                new ExecutionContext($nobody, 'rbac-5'),
            ));
            self::fail('Expected AuthorizationException for unauthorized actor.');
        } catch (AuthorizationException $e) {
            self::assertSame(['entity.node.article.create'], $e->requiredPermissions());
        }

        // 6. Actor with only .create cannot create published entity (explicit or via bundle default_state)
        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => 'art_no_pub',
                    'fields' => ['title' => 'Direct Publish', 'slug' => 'direct-pub'],
                    'state' => 'published',
                ],
                new ExecutionContext($createOnly, 'rbac-6'),
            ));
            self::fail('Expected AuthorizationException when creating published entity without .publish.');
        } catch (AuthorizationException $e) {
            self::assertSame(['entity.node.article.create', 'entity.node.article.publish'], $e->requiredPermissions());
        }

        try {
            $bus->execute(new OperationRequest(
                'entity.upsert',
                [
                    'entity_type' => 'node',
                    'bundle' => 'auto_pub',
                    'id' => 'auto_pub_1',
                    'fields' => ['title' => 'Auto Pub'],
                ],
                new ExecutionContext($createOnly, 'rbac-7'),
            ));
            self::fail('Expected AuthorizationException when bundle default_state is published without .publish.');
        } catch (AuthorizationException $e) {
            self::assertSame(['entity.node.auto_pub.create', 'entity.node.auto_pub.publish'], $e->requiredPermissions());
        }

        self::assertNull($repo->findById('art_no_pub'));
        self::assertNull($repo->findById('auto_pub_1'));
        $lastIdx = array_key_last($enforcer->checks);
        self::assertNotNull($lastIdx);
        $lastCheck = $enforcer->checks[$lastIdx];
        self::assertSame('node', $lastCheck['context']['entity_type'] ?? null);
        self::assertSame('auto_pub', $lastCheck['context']['bundle'] ?? null);
    }

    public function testDryRunCreateUpdateAndNoopMutateNothing(): void
    {
        $subscriber = new class implements EventSubscriberInterface {
            /** @var list<object> */
            public array $events = [];

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(EntityPostSaveEvent::class, 'onPostSave'),
                    new EventSubscription(EntityTransitionedEvent::class, 'onTransitioned'),
                ];
            }

            public function onPostSave(EntityPostSaveEvent $event): void
            {
                $this->events[] = $event;
            }

            public function onTransitioned(EntityTransitionedEvent $event): void
            {
                $this->events[] = $event;
            }
        };

        $clock = $this->fixedClock('2026-12-03T12:00:00.000000Z');
        $kernel = $this->bootKernel(subscriber: $subscriber, clock: $clock);
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);
        $editor = $this->fullActor('editor');

        // 1. Dry-run create via match_by
        $dryCreate = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'slug',
                'fields' => ['title' => 'Preview Create', 'slug' => 'preview-create'],
            ],
            new ExecutionContext($editor, 'dr-1', dryRun: true),
        ));

        self::assertTrue($dryCreate->dryRun);
        self::assertSame('create', $dryCreate->data['action']);
        self::assertTrue($dryCreate->data['created']);
        self::assertNull($dryCreate->target);
        self::assertNull($dryCreate->beforeHash);
        self::assertNotNull($dryCreate->afterHash);
        $dryCreateEntity = self::requireMap($dryCreate->data['entity']);
        self::assertSame('ent_dry_run_preview', $dryCreateEntity['id']);
        self::assertSame('rev_dry_run_preview', $dryCreateEntity['revision_id']);
        self::assertSame('Preview Create [draft]', $dryCreateEntity['display_label']);
        self::assertSame('2026-12-03T12:00:00+00:00', $dryCreateEntity['created_at']);
        self::assertSame('2026-12-03T12:00:00+00:00', $dryCreateEntity['updated_at']);
        self::assertSame('editor', $dryCreateEntity['created_by']);
        self::assertSame('editor', $dryCreateEntity['updated_by']);
        $dryCreateDiff = self::requireMap($dryCreate->data['diff']);
        self::assertNull($dryCreateDiff['before']);
        self::assertSame($dryCreateEntity, $dryCreateDiff['after']);
        self::assertNull($repo->findEntityIdByUniqueValue('node', 'article', 'slug', 'preview-create'));
        self::assertSame([], $subscriber->events);

        // 1b. Dry-run create via explicit 64-char id preserves id and target
        $id64 = str_repeat('z', 64);
        $dryCreateById = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => $id64,
                'fields' => ['title' => 'Explicit 64', 'slug' => 'explicit-64'],
            ],
            new ExecutionContext($editor, 'dr-1b', dryRun: true),
        ));
        self::assertTrue($dryCreateById->dryRun);
        self::assertSame($id64, $dryCreateById->target);
        self::assertSame($id64, self::requireMap($dryCreateById->data['entity'])['id']);
        self::assertNull($repo->findById($id64));

        // Seed real entity
        $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_live',
                'fields' => ['title' => 'Live Title', 'slug' => 'live-slug'],
            ],
            new ExecutionContext($editor, 'dr-2'),
        ));
        $subscriber->events = [];

        // 2. Dry-run update with field + state change
        $dryUpdate = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'slug',
                'fields' => ['title' => 'Dry Updated', 'slug' => 'live-slug'],
                'state' => 'in_review',
            ],
            new ExecutionContext($editor, 'dr-3', dryRun: true),
        ));

        self::assertTrue($dryUpdate->dryRun);
        self::assertSame('update', $dryUpdate->data['action']);
        self::assertFalse($dryUpdate->data['created']);
        self::assertSame('art_live', $dryUpdate->target);
        self::assertNotNull($dryUpdate->beforeHash);
        self::assertNotNull($dryUpdate->afterHash);
        self::assertNotSame($dryUpdate->beforeHash, $dryUpdate->afterHash);
        $dryUpdateEntity = self::requireMap($dryUpdate->data['entity']);
        self::assertSame('rev_dry_run_preview', $dryUpdateEntity['revision_id']);
        self::assertSame('in_review', $dryUpdateEntity['state']);
        self::assertSame('Dry Updated [in_review]', $dryUpdateEntity['display_label']);
        self::assertSame('Dry Updated', self::requireMap($dryUpdateEntity['fields'])['title']);
        self::assertSame('editor', $dryUpdateEntity['updated_by']);
        self::assertSame('2026-12-03T12:00:00+00:00', $dryUpdateEntity['updated_at']);
        $dryUpdateDiff = self::requireMap($dryUpdate->data['diff']);
        self::assertSame('draft', self::requireMap($dryUpdateDiff['before'])['state']);
        self::assertSame('in_review', self::requireMap($dryUpdateDiff['after'])['state']);

        // 3. Dry-run noop
        $dryNoop = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_live',
                'fields' => ['title' => 'Live Title'],
            ],
            new ExecutionContext($editor, 'dr-4', dryRun: true),
        ));
        self::assertTrue($dryNoop->dryRun);
        self::assertSame('noop', $dryNoop->data['action']);
        self::assertFalse($dryNoop->data['created']);
        self::assertSame($dryNoop->beforeHash, $dryNoop->afterHash);

        // Live record completely untouched after all dry-runs
        $stillLive = $repo->findById('art_live');
        self::assertNotNull($stillLive);
        self::assertSame('Live Title', $stillLive->fields['title']);
        self::assertSame('draft', $stillLive->state->value);
        self::assertCount(1, $repo->revisions('art_live'));
        self::assertSame([], $subscriber->events);
    }

    public function testDirectExecuteEdgeCasesForActorStateAndMissingSchema(): void
    {
        $kernel = $this->bootKernel();
        $op = $kernel->container()->get(EntityUpsertOperation::class);
        self::assertInstanceOf(EntityUpsertOperation::class, $op);

        $editor = $this->fullActor('editor');
        $blankActor = $this->actor('   ', [
            'entity.node.article.create',
            'entity.node.article.update',
        ]);

        // Invalid state on direct execute
        try {
            $op->execute(
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => 'x',
                    'fields' => ['title' => 'T', 'slug' => 't'],
                    'state' => 'bogus',
                ],
                new ExecutionContext($editor, 'edge-1'),
            );
            self::fail('Expected EntityException for invalid state.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Invalid state', $e->getMessage());
        }

        // Invalid match_by pattern on direct execute
        try {
            $op->execute(
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'match_by' => 'BadField',
                    'fields' => ['title' => 'T'],
                ],
                new ExecutionContext($editor, 'edge-2'),
            );
            self::fail('Expected ValidationException for invalid match_by pattern.');
        } catch (ValidationException $e) {
            self::assertSame('/match_by', $e->errors()[0]->path);
            self::assertSame('pattern', $e->errors()[0]->keyword);
        }

        // Overlong id (> 64 chars) on direct execute
        try {
            $op->execute(
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => str_repeat('a', 65),
                    'fields' => ['title' => 'T'],
                ],
                new ExecutionContext($editor, 'edge-3'),
            );
            self::fail('Expected ValidationException for >64 char id.');
        } catch (ValidationException $e) {
            self::assertSame('/id', $e->errors()[0]->path);
        }

        // Blank actor ID on create
        try {
            $op->execute(
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => 'blank_actor_ent',
                    'fields' => ['title' => 'T', 'slug' => 't'],
                ],
                new ExecutionContext($blankActor, 'edge-4'),
            );
            self::fail('Expected EntityException for blank actor ID on create.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Actor ID', $e->getMessage());
        }

        // Blank actor ID on update
        $op->execute(
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'existing_for_blank',
                'fields' => ['title' => 'T', 'slug' => 'existing-for-blank'],
            ],
            new ExecutionContext($editor, 'edge-5a'),
        );
        try {
            $op->execute(
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => 'existing_for_blank',
                    'fields' => ['title' => 'T2'],
                ],
                new ExecutionContext($blankActor, 'edge-5b'),
            );
            self::fail('Expected EntityException for blank actor ID on update.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Actor ID', $e->getMessage());
        }

        // Missing entity type / missing bundle
        $ghostActor = $this->actor('ghost_admin', ['entity.ghost.item.create', 'entity.node.ghost.create']);
        try {
            $op->execute(
                [
                    'entity_type' => 'ghost',
                    'bundle' => 'item',
                    'id' => 'g1',
                    'fields' => [],
                ],
                new ExecutionContext($ghostActor, 'edge-6'),
            );
            self::fail('Expected EntityNotFoundException for missing entity type.');
        } catch (EntityNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $op->execute(
                [
                    'entity_type' => 'node',
                    'bundle' => 'ghost',
                    'id' => 'g2',
                    'fields' => [],
                ],
                new ExecutionContext($ghostActor, 'edge-7'),
            );
            self::fail('Expected EntityNotFoundException for missing bundle.');
        } catch (EntityNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    public function testSqliteUpsertCreateMatchByUpdateAndAtomicTransition(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite extension is not installed.');
        }

        $kernel = $this->bootKernel(dsn: 'sqlite::memory:');
        $bus = $this->bus($kernel);
        $repo = $this->repository($kernel);
        $editor = $this->fullActor('sqlite_editor');

        $created = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'slug',
                'fields' => ['title' => 'SQLite First', 'slug' => 'sqlite-first'],
            ],
            new ExecutionContext($editor, 'sq-1'),
        ));
        self::assertSame('create', $created->data['action']);
        $id = (string) $created->target;

        $updated = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'slug',
                'fields' => ['title' => 'SQLite Published', 'slug' => 'sqlite-first'],
                'state' => 'published',
            ],
            new ExecutionContext($editor, 'sq-2'),
        ));
        self::assertSame('update', $updated->data['action']);
        self::assertSame($id, $updated->target);
        $record = $repo->findById($id);
        self::assertNotNull($record);
        self::assertSame('SQLite Published', $record->fields['title']);
        self::assertSame('published', $record->state->value);
    }

    public function testAtomicRollbackWhenTransitionFailsAfterFieldUpdateInUpsert(): void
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
        $innerRepo = $this->repository($kernel);
        $editor = $this->fullActor('atomic_editor');

        $innerRepo->create(
            entityType: 'node',
            bundle: 'article',
            fields: ['title' => 'Before Atomic', 'slug' => 'before-atomic'],
            actorId: 'atomic_editor',
            actorType: ActorType::Agent,
            id: 'art_atomic',
        );
        $subscriber->postSaveEvents = [];

        $failingTransitionRepo = new class ($innerRepo) implements EntityRepositoryInterface {
            public function __construct(private EntityRepositoryInterface $inner) {}

            public function findById(string $id): ?\PhrameCms\Entity\Model\EntityRecord
            {
                return $this->inner->findById($id);
            }

            public function list(\PhrameCms\Entity\Model\EntityQuery $query): \PhrameCms\Entity\Model\EntityPage
            {
                return $this->inner->list($query);
            }

            public function revisions(string $entityId): array
            {
                return $this->inner->revisions($entityId);
            }

            public function create(
                string $entityType,
                string $bundle,
                array $fields,
                string $actorId,
                ActorType $actorType,
                ?\PhrameCms\Entity\Workflow\WorkflowState $state = null,
                string $logMessage = '',
                ?string $id = null,
            ): \PhrameCms\Entity\Model\EntityRecord {
                return $this->inner->create($entityType, $bundle, $fields, $actorId, $actorType, $state, $logMessage, $id);
            }

            public function update(
                string $entityId,
                array $fields,
                string $actorId,
                ActorType $actorType,
                string $logMessage = '',
            ): \PhrameCms\Entity\Model\EntityRecord {
                return $this->inner->update($entityId, $fields, $actorId, $actorType, $logMessage);
            }

            public function transition(
                string $entityId,
                \PhrameCms\Entity\Workflow\WorkflowState $target,
                string $actorId,
                ActorType $actorType,
                string $logMessage = '',
            ): \PhrameCms\Entity\Model\EntityRecord {
                throw new EntityException('Simulated transition failure inside transaction.');
            }

            public function delete(string $entityId): void
            {
                $this->inner->delete($entityId);
            }

            public function findEntityIdByUniqueValue(string $entityType, string $bundle, string $fieldName, mixed $normalizedValue): ?string
            {
                return $this->inner->findEntityIdByUniqueValue($entityType, $bundle, $fieldName, $normalizedValue);
            }

            public function assertUniqueConstraints(string $entityType, string $bundle, array $normalizedFields, ?string $excludeEntityId = null): void
            {
                $this->inner->assertUniqueConstraints($entityType, $bundle, $normalizedFields, $excludeEntityId);
            }
        };

        $container = $kernel->container();
        $schemaRegistry = $container->get(\PhrameCms\Entity\Contract\EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(\PhrameCms\Entity\Contract\EntitySchemaRegistryInterface::class, $schemaRegistry);
        $fieldTypeRegistry = $container->get(\PhrameCms\Entity\Contract\FieldTypeRegistryInterface::class);
        self::assertInstanceOf(\PhrameCms\Entity\Contract\FieldTypeRegistryInterface::class, $fieldTypeRegistry);
        $policyEnforcer = $container->get(PolicyEnforcerInterface::class);
        self::assertInstanceOf(PolicyEnforcerInterface::class, $policyEnforcer);
        $fieldPreviewer = $container->get(\PhrameCms\Entity\Operation\EntityFieldPreviewer::class);
        self::assertInstanceOf(\PhrameCms\Entity\Operation\EntityFieldPreviewer::class, $fieldPreviewer);
        $connection = $container->get(\PhrameCms\Database\Contract\ConnectionInterface::class);
        self::assertInstanceOf(\PhrameCms\Database\Contract\ConnectionInterface::class, $connection);

        $op = new EntityUpsertOperation(
            repository: $failingTransitionRepo,
            schemaRegistry: $schemaRegistry,
            fieldTypeRegistry: $fieldTypeRegistry,
            policyEnforcer: $policyEnforcer,
            fieldPreviewer: $fieldPreviewer,
            connection: $connection,
        );

        try {
            $op->execute(
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => 'art_atomic',
                    'fields' => ['title' => 'Should Roll Back'],
                    'state' => 'in_review',
                ],
                new ExecutionContext($editor, 'atomic-rb'),
            );
            self::fail('Expected EntityException from simulated transition failure.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Simulated transition failure', $e->getMessage());
        }

        // Field update MUST be rolled back and zero EntityPostSaveEvent fired!
        $persisted = $innerRepo->findById('art_atomic');
        self::assertNotNull($persisted);
        self::assertSame('Before Atomic', $persisted->fields['title']);
        self::assertSame('draft', $persisted->state->value);
        self::assertCount(1, $innerRepo->revisions('art_atomic'));
        self::assertSame([], $subscriber->postSaveEvents);
    }

    private function bootKernel(
        string $dsn = 'memory',
        ?InMemoryAuditLogger $auditLogger = null,
        ?EventSubscriberInterface $subscriber = null,
        ?ClockInterface $clock = null,
        ?PolicyEnforcerInterface $enforcer = null,
    ): Kernel {
        $resolvedEnforcer = $enforcer ?? $this->createPolicyEnforcer();

        $modules = [
            new DatabaseModule($dsn),
            new ConfigModule(),
            new EntityModule(),
            new class ($resolvedEnforcer, $auditLogger, $subscriber, $clock) implements ModuleInterface {
                public function __construct(
                    private PolicyEnforcerInterface $enforcer,
                    private ?InMemoryAuditLogger $auditLogger,
                    private ?EventSubscriberInterface $subscriber,
                    private ?ClockInterface $clock,
                ) {}

                public function name(): string
                {
                    return 'test.upsert_support';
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
                            'test.upsert.subscriber',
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
        ];

        $kernel = new Kernel($modules);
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
                    ['entity_type' => 'node', 'id' => 'page', 'label' => 'Page', 'default_state' => 'draft'],
                    ['entity_type' => 'node', 'id' => 'auto_pub', 'label' => 'Auto Pub', 'default_state' => 'published'],
                    ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'],
                ],
                'fields' => [
                    [
                        'entity_type' => 'node',
                        'name' => 'title',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Title', 'required' => true],
                            ['bundle' => 'page', 'label' => 'Title', 'required' => true],
                            ['bundle' => 'auto_pub', 'label' => 'Title', 'required' => true],
                        ],
                    ],
                    [
                        'entity_type' => 'node',
                        'name' => 'slug',
                        'type' => 'slug',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Slug', 'required' => true, 'constraints' => ['unique' => true]],
                            ['bundle' => 'page', 'label' => 'Slug', 'required' => true, 'constraints' => ['unique' => true]],
                        ],
                    ],
                    [
                        'entity_type' => 'node',
                        'name' => 'accent_color',
                        'type' => 'color',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Accent Color', 'required' => false, 'constraints' => ['unique' => true]],
                        ],
                    ],
                    [
                        'entity_type' => 'taxonomy',
                        'name' => 'name',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'tag', 'label' => 'Name', 'required' => true],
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

    /**
     * @return PolicyEnforcerInterface&object{checks: list<array{actor: string, operation: string, permissions: list<string>, context: array<string, mixed>}>}
     */
    private function createPolicyEnforcer(): PolicyEnforcerInterface
    {
        return new class implements PolicyEnforcerInterface {
            /** @var list<array{actor: string, operation: string, permissions: list<string>, context: array<string, mixed>}> */
            public array $checks = [];

            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                $this->checks[] = [
                    'actor' => $actor->id(),
                    'operation' => $operation,
                    'permissions' => $requiredPermissions,
                    'context' => $context,
                ];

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
            'entity.node.article.update',
            'entity.node.article.publish',
            'entity.node.page.create',
            'entity.node.page.update',
            'entity.node.page.publish',
            'entity.taxonomy.tag.create',
            'entity.taxonomy.tag.update',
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
