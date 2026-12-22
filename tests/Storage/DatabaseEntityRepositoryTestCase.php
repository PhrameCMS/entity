<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Storage;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Entity\Contract\EntityFieldIndexInterface;
use PhrameCms\Entity\Contract\EntityReferenceIndexInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Event\BundleSchemaAlterEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Operation\EntityCreateOperation;
use PhrameCms\Entity\Operation\EntityFieldPreviewer;
use PhrameCms\Entity\Operation\EntityUpdateOperation;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Storage\DatabaseEntityFieldIndex;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Entity\Tests\Schema\InMemoryEntitySchemaRegistry;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Clock\ClockInterface;

abstract class DatabaseEntityRepositoryTestCase extends TestCase
{
    abstract protected function createConnection(): ConnectionInterface;

    public function testEntityCrudAndImmutableRevisionHistoryOrdering(): void
    {
        $clock = new class (new DateTimeImmutable('2026-11-23T10:00:00+00:00', new DateTimeZone('UTC'))) implements ClockInterface {
            public function __construct(public DateTimeImmutable $current) {}

            public function now(): DateTimeImmutable
            {
                return $this->current;
            }
        };

        [$repository, , $connection] = $this->createArticleRepository($clock);
        self::assertInstanceOf(EntityRepositoryInterface::class, $repository);

        // Blank ID lookup returns null before creating tables
        self::assertNull($repository->findById('   '));
        self::assertFalse($connection->schema()->hasTable(EntitySchemaInstaller::ENTITIES_TABLE));

        // Create with default state (draft), default field value ('Pending review'), and datetime normalization (+02:00 -> UTC)
        $created = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: [
                'title' => 'First Post',
                'slug' => 'first-post',
                'published_at' => '2026-11-23T12:00:00+02:00',
                'views' => 10,
                'featured' => true,
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            logMessage: 'Initial draft',
            id: 'ent_article_1',
        );

        self::assertSame('ent_article_1', $created->id);
        self::assertSame('content', $created->entityType);
        self::assertSame('article', $created->bundle);
        self::assertSame(WorkflowState::Draft, $created->state);
        self::assertSame('Pending review', $created->fields['status_note']);
        self::assertSame('2026-11-23T10:00:00Z', $created->fields['published_at']);
        self::assertSame('usr_1', $created->createdBy);
        self::assertSame('usr_1', $created->updatedBy);
        self::assertSame('2026-11-23T10:00:00+00:00', $created->createdAt->format(\DateTimeInterface::ATOM));

        $fetched = $repository->findById('ent_article_1');
        self::assertNotNull($fetched);
        self::assertSame($created->toArray(), $fetched->toArray());

        // Update 1 (same clock tick to verify seq tie-breaking in revision ordering)
        $updated1 = $repository->update(
            entityId: 'ent_article_1',
            fields: ['title' => 'First Post Revised', 'status_note' => 'Ready for edit'],
            actorId: 'agt_1',
            actorType: ActorType::Agent,
            logMessage: 'AI copy edit',
        );
        self::assertNotSame($created->revisionId, $updated1->revisionId);
        self::assertSame('First Post Revised', $updated1->fields['title']);
        self::assertSame('first-post', $updated1->fields['slug']);
        self::assertSame('Ready for edit', $updated1->fields['status_note']);
        self::assertSame('usr_1', $updated1->createdBy);
        self::assertSame('agt_1', $updated1->updatedBy);

        // Transition at a later timestamp
        $clock->current = new DateTimeImmutable('2026-11-23T11:00:00+00:00', new DateTimeZone('UTC'));
        $published = $repository->transition(
            entityId: 'ent_article_1',
            target: WorkflowState::Published,
            actorId: 'usr_editor',
            actorType: ActorType::Human,
            logMessage: 'Published live',
        );
        self::assertSame(WorkflowState::Published, $published->state);
        self::assertNotSame($updated1->revisionId, $published->revisionId);

        // Verify immutable revision history is ordered newest-first
        $revisions = $repository->revisions('ent_article_1');
        self::assertCount(3, $revisions);

        self::assertSame($published->revisionId, $revisions[0]->revisionId);
        self::assertSame(WorkflowState::Published, $revisions[0]->state);
        self::assertSame('usr_editor', $revisions[0]->actorId);
        self::assertSame(ActorType::Human, $revisions[0]->actorType);
        self::assertSame('Published live', $revisions[0]->logMessage);

        self::assertSame($updated1->revisionId, $revisions[1]->revisionId);
        self::assertSame(WorkflowState::Draft, $revisions[1]->state);
        self::assertSame('First Post Revised', $revisions[1]->fields['title']);
        self::assertSame('agt_1', $revisions[1]->actorId);
        self::assertSame(ActorType::Agent, $revisions[1]->actorType);
        self::assertSame('AI copy edit', $revisions[1]->logMessage);

        // First revision preserved original immutable fields!
        self::assertSame($created->revisionId, $revisions[2]->revisionId);
        self::assertSame(WorkflowState::Draft, $revisions[2]->state);
        self::assertSame('First Post', $revisions[2]->fields['title']);
        self::assertSame('Pending review', $revisions[2]->fields['status_note']);
        self::assertSame('usr_1', $revisions[2]->actorId);
        self::assertSame(ActorType::Human, $revisions[2]->actorType);
        self::assertSame('Initial draft', $revisions[2]->logMessage);

        // Clear optional field with null on update (alongside a subsequent field to verify loop continues)
        $cleared = $repository->update('ent_article_1', ['status_note' => null, 'views' => 42], 'usr_1', ActorType::Human, 'Cleared note');
        self::assertArrayNotHasKey('status_note', $cleared->fields);
        self::assertSame(42, $cleared->fields['views']);
        $reloadedAfterUpdate = $repository->findById('ent_article_1');
        self::assertNotNull($reloadedAfterUpdate);
        self::assertSame($cleared->revisionId, $reloadedAfterUpdate->revisionId);

        // Delete entity and verify it and its revisions are removed from DB
        $repository->delete('ent_article_1');
        self::assertNull($repository->findById('ent_article_1'));
        self::assertSame(
            0,
            $connection->query()
                ->table(EntitySchemaInstaller::REVISIONS_TABLE)
                ->where('entity_id', '=', 'ent_article_1')
                ->count(),
        );

        $this->expectException(EntityNotFoundException::class);
        $repository->revisions('ent_article_1');
    }

    public function testWorkflowTransitionsValidAndInvalid(): void
    {
        [$repository] = $this->createArticleRepository();

        $entity = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: ['title' => 'Workflow Item', 'slug' => 'workflow-item'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );
        self::assertSame(WorkflowState::Draft, $entity->state);

        // draft -> in_review -> published -> archived -> draft -> published -> draft -> archived -> draft
        $entity = $repository->transition($entity->id, WorkflowState::InReview, 'usr_1', ActorType::Human);
        self::assertSame(WorkflowState::InReview, $entity->state);

        $entity = $repository->transition($entity->id, WorkflowState::Draft, 'usr_1', ActorType::Human);
        self::assertSame(WorkflowState::Draft, $entity->state);

        $entity = $repository->transition($entity->id, WorkflowState::InReview, 'usr_1', ActorType::Human);
        $entity = $repository->transition($entity->id, WorkflowState::Archived, 'usr_1', ActorType::Human);
        self::assertSame(WorkflowState::Archived, $entity->state);

        // Invalid: archived -> published
        try {
            $repository->transition($entity->id, WorkflowState::Published, 'usr_1', ActorType::Human);
            self::fail('Expected InvalidWorkflowTransitionException for archived -> published.');
        } catch (InvalidWorkflowTransitionException $e) {
            self::assertStringContainsString('archived', $e->getMessage());
            self::assertStringContainsString('published', $e->getMessage());
        }

        // Invalid: archived -> in_review
        try {
            $repository->transition($entity->id, WorkflowState::InReview, 'usr_1', ActorType::Human);
            self::fail('Expected InvalidWorkflowTransitionException for archived -> in_review.');
        } catch (InvalidWorkflowTransitionException $e) {
            self::assertStringContainsString('in_review', $e->getMessage());
        }

        // Valid: archived -> draft -> published
        $entity = $repository->transition($entity->id, WorkflowState::Draft, 'usr_1', ActorType::Human);
        $entity = $repository->transition($entity->id, WorkflowState::Published, 'usr_1', ActorType::Human);
        self::assertSame(WorkflowState::Published, $entity->state);

        // Verify persisted state & revisionId on reload after transition
        $reloadedPublished = $repository->findById($entity->id);
        self::assertNotNull($reloadedPublished);
        self::assertSame($entity->revisionId, $reloadedPublished->revisionId);
        self::assertSame(WorkflowState::Published, $reloadedPublished->state);

        // Invalid: published -> in_review
        try {
            $repository->transition($entity->id, WorkflowState::InReview, 'usr_1', ActorType::Human);
            self::fail('Expected InvalidWorkflowTransitionException for published -> in_review.');
        } catch (InvalidWorkflowTransitionException $e) {
            self::assertStringContainsString('published', $e->getMessage());
        }

        // Invalid: self-transition published -> published
        $this->expectException(InvalidWorkflowTransitionException::class);
        $repository->transition($entity->id, WorkflowState::Published, 'usr_1', ActorType::Human);
    }

    public function testEntityReferenceValidationChecksExistenceEntityTypeAndAllowedBundles(): void
    {
        [$repository, $registry] = $this->createArticleRepository();

        // Register taxonomy_term entity type with 'topic' and 'category' bundles, plus 'media' type
        $registry->saveEntityType(new EntityTypeDefinition('taxonomy_term', 'Taxonomy Term'));
        $registry->saveBundle(new BundleDefinition('taxonomy_term', 'topic', 'Topic'));
        $registry->saveBundle(new BundleDefinition('taxonomy_term', 'category', 'Category'));
        $registry->saveFieldStorage(new FieldStorageDefinition('taxonomy_term', 'name', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('taxonomy_term', 'topic', 'name', 'Name', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('taxonomy_term', 'category', 'name', 'Name', required: true));

        $registry->saveEntityType(new EntityTypeDefinition('media', 'Media'));
        $registry->saveBundle(new BundleDefinition('media', 'image', 'Image'));
        $registry->saveFieldStorage(new FieldStorageDefinition('media', 'url', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('media', 'image', 'url', 'URL', required: true));

        // Add single and multi-value entity_reference fields to 'content.article'
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'primary_category',
            type: 'entity_reference',
            cardinality: 1,
            settings: ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['category']],
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'topics',
            type: 'entity_reference',
            cardinality: 3,
            settings: ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['topic', 'category']],
        ));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'primary_category', 'Primary Category'));
        $registry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'topics',
            label: 'Topics',
            constraints: ['target_bundles' => ['topic']],
        ));

        $cat = $repository->create('taxonomy_term', 'category', ['name' => 'Engineering'], 'usr_1', ActorType::Human, id: 'term_cat_1');
        $topic1 = $repository->create('taxonomy_term', 'topic', ['name' => 'PHP'], 'usr_1', ActorType::Human, id: 'term_topic_1');
        $topic2 = $repository->create('taxonomy_term', 'topic', ['name' => 'AI'], 'usr_1', ActorType::Human, id: 'term_topic_2');
        $image = $repository->create('media', 'image', ['url' => 'https://example.test/a.png'], 'usr_1', ActorType::Human, id: 'media_1');

        // Valid references succeed
        $article = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: [
                'title' => 'Typed CMS',
                'slug' => 'typed-cms',
                'primary_category' => $cat->id,
                'topics' => [$topic1->id, $topic2->id],
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );
        self::assertSame($cat->id, $article->fields['primary_category']);
        self::assertSame([$topic1->id, $topic2->id], $article->fields['topics']);

        // Missing target entity ID rejected on create
        try {
            $repository->create(
                entityType: 'content',
                bundle: 'article',
                fields: ['title' => 'Bad Ref', 'slug' => 'bad-ref', 'primary_category' => 'missing_id'],
                actorId: 'usr_1',
                actorType: ActorType::Human,
            );
            self::fail('Expected EntityException for missing reference target.');
        } catch (EntityException $e) {
            self::assertStringContainsString('does not exist', $e->getMessage());
        }

        // Wrong target_entity_type rejected
        try {
            $repository->create(
                entityType: 'content',
                bundle: 'article',
                fields: ['title' => 'Wrong Type', 'slug' => 'wrong-type', 'primary_category' => $image->id],
                actorId: 'usr_1',
                actorType: ActorType::Human,
            );
            self::fail('Expected EntityException for wrong target entity type.');
        } catch (EntityException $e) {
            self::assertStringContainsString('expected "taxonomy_term"', $e->getMessage());
        }

        // Disallowed target_bundles rejected on update
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('expected one of [topic]');
        $repository->update(
            entityId: $article->id,
            fields: ['topics' => [$topic1->id, $cat->id]],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );
    }

    public function testFilteringSortingAndPaginationViaEntityQuery(): void
    {
        $clock = new class (new DateTimeImmutable('2026-11-23T10:00:00+00:00', new DateTimeZone('UTC'))) implements ClockInterface {
            public function __construct(public DateTimeImmutable $current) {}

            public function now(): DateTimeImmutable
            {
                return $this->current;
            }
        };

        [$repository, $registry] = $this->createArticleRepository($clock);
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'tags', 'string', cardinality: -1));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'tags', 'Tags'));

        $repository->create('content', 'article', [
            'title' => 'Alpha PHP Guide',
            'slug' => 'alpha-php-guide',
            'views' => 100,
            'featured' => true,
            'tags' => ['php', 'cms'],
        ], 'usr_1', ActorType::Human, WorkflowState::Published, id: 'ent_1');

        $clock->current = new DateTimeImmutable('2026-11-23T10:05:00+00:00', new DateTimeZone('UTC'));
        $repository->create('content', 'article', [
            'title' => 'Beta AI Workflows',
            'slug' => 'beta-ai-workflows',
            'views' => 250,
            'featured' => false,
            'tags' => ['ai', 'cms'],
        ], 'usr_2', ActorType::Agent, WorkflowState::Published, id: 'ent_2');

        $clock->current = new DateTimeImmutable('2026-11-23T10:10:00+00:00', new DateTimeZone('UTC'));
        $repository->create('content', 'article', [
            'title' => 'Gamma Draft Guide',
            'slug' => 'gamma-draft-guide',
            'views' => 50,
            'featured' => true,
            'tags' => ['php', 'drafts'],
        ], 'usr_1', ActorType::Human, WorkflowState::Draft, id: 'ent_3');

        $clock->current = new DateTimeImmutable('2026-11-23T10:15:00+00:00', new DateTimeZone('UTC'));
        $repository->create('content', 'article', [
            'title' => 'Delta Release Notes',
            'slug' => 'delta-release-notes',
            'views' => 175,
            'featured' => false,
            'tags' => ['release'],
        ], 'usr_3', ActorType::Human, WorkflowState::Published, id: 'ent_4');

        // 1. Filter by WorkflowState + sort by views DESC + pagination
        $page1 = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            sort: [['field' => 'views', 'direction' => 'desc']],
            limit: 2,
            offset: 0,
            state: WorkflowState::Published,
        ));
        self::assertSame(3, $page1->total);
        self::assertSame(2, $page1->limit);
        self::assertSame(0, $page1->offset);
        self::assertSame(['ent_2', 'ent_4'], array_map(static fn($r): string => $r->id, $page1->items));

        $page2 = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            sort: [['field' => 'views', 'direction' => 'desc']],
            limit: 2,
            offset: 2,
            state: WorkflowState::Published,
        ));
        self::assertSame(3, $page2->total);
        self::assertSame(['ent_1'], array_map(static fn($r): string => $r->id, $page2->items));

        // 2. Filter by field equality (boolean and list-membership)
        $featuredPage = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['featured' => true, 'tags' => 'php'],
            sort: [['field' => 'createdAt', 'direction' => 'asc']],
        ));
        self::assertSame(['ent_1', 'ent_3'], array_map(static fn($r): string => $r->id, $featuredPage->items));

        // 3. Filter by IN operator (explicit map & list shorthand)
        $inPage = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['slug' => ['in' => ['alpha-php-guide', 'delta-release-notes']]],
            sort: [['field' => 'title', 'direction' => 'asc']],
        ));
        self::assertSame(['ent_1', 'ent_4'], array_map(static fn($r): string => $r->id, $inPage->items));

        $shorthandInPage = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['tags' => ['ai', 'release']],
            sort: [['field' => 'id', 'direction' => 'asc']],
        ));
        self::assertSame(['ent_2', 'ent_4'], array_map(static fn($r): string => $r->id, $shorthandInPage->items));

        // 4. Filter by CONTAINS (case-insensitive substring) and comparison operators
        $containsPage = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['title' => ['contains' => 'guide'], 'views' => ['>=' => 100]],
        ));
        self::assertSame(['ent_1'], array_map(static fn($r): string => $r->id, $containsPage->items));

        $rangePage = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['views' => ['>' => 50, '<' => 200], 'featured' => ['!=' => true]],
        ));
        self::assertSame(['ent_4'], array_map(static fn($r): string => $r->id, $rangePage->items));

        // 5. Filter by contains on multi-value list, lte/gte/eq/neq aliases, empty IN, and nullable field sorting
        $listContainsPage = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: [
                'tags' => ['contains' => 'rel'],
                'createdBy' => ['eq' => 'usr_3'],
                'views' => ['lte' => 175, 'gte' => 175],
            ],
        ));
        self::assertSame(['ent_4'], array_map(static fn($r): string => $r->id, $listContainsPage->items));

        $emptyInPage = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['slug' => []],
        ));
        self::assertSame(0, $emptyInPage->total);
        self::assertSame([], $emptyInPage->items);

        // Sort with nullable published_at field (nulls first in ASC) + updatedBy/state tie-breaking
        $sortedNulls = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            sort: [
                ['field' => 'state', 'direction' => 'asc'],
                ['field' => 'published_at', 'direction' => 'asc'],
                ['field' => 'updatedAt', 'direction' => 'desc'],
            ],
        ));
        self::assertSame('ent_3', $sortedNulls->items[0]->id);
    }

    public function testErrorPathsForMissingEntitiesDuplicateIdsAndValidationFailures(): void
    {
        [$repository, , $connection] = $this->createArticleRepository();

        // Missing entity on update / transition / delete / revisions
        try {
            $repository->update('missing', ['title' => 'X'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityNotFoundException on update.');
        } catch (EntityNotFoundException) {
        }

        try {
            $repository->transition('missing', WorkflowState::Published, 'usr_1', ActorType::Human);
            self::fail('Expected EntityNotFoundException on transition.');
        } catch (EntityNotFoundException) {
        }

        try {
            $repository->delete('missing');
            self::fail('Expected EntityNotFoundException on delete.');
        } catch (EntityNotFoundException) {
        }

        // Duplicate explicit ID
        $repository->create('content', 'article', ['title' => 'One', 'slug' => 'one'], 'usr_1', ActorType::Human, id: 'dup_id');
        try {
            $repository->create('content', 'article', ['title' => 'Two', 'slug' => 'two'], 'usr_1', ActorType::Human, id: 'dup_id');
            self::fail('Expected EntityException for duplicate ID.');
        } catch (EntityException $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }

        // Invalid bundle or entity type
        try {
            $repository->create('content', 'nonexistent', ['title' => 'X'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityNotFoundException for nonexistent bundle.');
        } catch (EntityNotFoundException) {
        }

        // Invalid field value (bad slug, missing required field, unknown field)
        try {
            $repository->create('content', 'article', ['title' => 'Bad Slug', 'slug' => 'Not A Slug'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException for invalid slug.');
        } catch (EntityException $e) {
            self::assertStringContainsString('validation failed', $e->getMessage());
        }

        // Invalid datetime calendar date rejected by DateTimeFieldType::validate()
        try {
            $repository->create('content', 'article', [
                'title' => 'Bad Date',
                'slug' => 'bad-date',
                'published_at' => '2026-02-30T10:00:00Z',
            ], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException for invalid calendar datetime.');
        } catch (EntityException $e) {
            self::assertStringContainsString('published_at', $e->getMessage());
        }

        // Invalid actorId
        try {
            $repository->create('content', 'article', ['title' => 'No Actor', 'slug' => 'no-actor'], '   ', ActorType::Human);
            self::fail('Expected EntityException for blank actorId.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Actor ID', $e->getMessage());
        }

        // Blank/missing findById and auto-generated ID inside existing transaction
        self::assertNull($repository->findById('   '));
        $autoCreated = $connection->transactional(
            static fn() => $repository->create('content', 'article', ['title' => 'Auto ID', 'slug' => 'auto-id'], 'usr_1', ActorType::Human),
        );
        self::assertStringStartsWith('ent_', $autoCreated->id);
        self::assertSame(28, strlen($autoCreated->id));
        self::assertStringStartsWith('rev_', $autoCreated->revisionId);
        self::assertSame(28, strlen($autoCreated->revisionId));

        // 64-char explicit ID succeeds; 65-char ID fails
        $maxLenId = str_repeat('a', 64);
        $maxCreated = $repository->create('content', 'article', ['title' => 'Max ID', 'slug' => 'max-id'], 'usr_1', ActorType::Human, id: $maxLenId);
        self::assertSame($maxLenId, $maxCreated->id);

        try {
            $repository->create('content', 'article', ['title' => 'Too Long', 'slug' => 'too-long'], 'usr_1', ActorType::Human, id: str_repeat('a', 65));
            self::fail('Expected EntityException for 65-char entity ID.');
        } catch (EntityException $e) {
            self::assertStringContainsString('64 characters', $e->getMessage());
        }

        // Entity with empty fields encodes '{}' in DB and decodes cleanly
        $registry = $this->createEmptyBundleRegistry();
        $emptyRepo = new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $registry,
            fieldTypeRegistry: FieldTypeRegistry::withBuiltInTypes(),
        );
        $emptyEntity = $emptyRepo->create('note', 'blank', [], 'usr_1', ActorType::Human);
        self::assertSame([], $emptyEntity->fields);
        $rawRow = $connection->query()
            ->table(EntitySchemaInstaller::ENTITIES_TABLE)
            ->select('fields')
            ->where('id', '=', $emptyEntity->id)
            ->first();
        self::assertSame('{}', $rawRow['fields'] ?? null);

        // Custom BundleSchemaCompiler with BundleSchemaAlterEvent + custom EntitySchemaInstaller
        $listenerProvider = new ListenerProvider();
        $listenerProvider->addListener(
            BundleSchemaAlterEvent::class,
            static function (BundleSchemaAlterEvent $event): void {
                /** @var array<string, mixed> $props */
                $props = $event->schema['properties'];
                $props['extra_altered'] = ['type' => 'string'];
                $event->schema['properties'] = $props;
            },
        );
        $customCompiler = new BundleSchemaCompiler(
            $registry,
            FieldTypeRegistry::withBuiltInTypes(),
            new EventDispatcher($listenerProvider),
        );
        $customInstaller = new EntitySchemaInstaller($connection, null, 'alt_entities', 'alt_revisions');
        $alteredRepo = new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $registry,
            fieldTypeRegistry: FieldTypeRegistry::withBuiltInTypes(),
            schemaCompiler: $customCompiler,
            schemaValidator: new JsonSchemaValidator(),
            schemaInstaller: $customInstaller,
        );
        $alteredRecord = $alteredRepo->create('note', 'blank', ['extra_altered' => 'hello'], 'usr_1', ActorType::Human);
        self::assertSame(['extra_altered' => 'hello'], $alteredRecord->fields);
        self::assertTrue($connection->schema()->hasTable('alt_entities'));

        // Missing entityType throws EntityNotFoundException
        try {
            $repository->create('missing_type', 'article', ['title' => 'X'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityNotFoundException for missing entityType.');
        } catch (EntityNotFoundException) {
        }

        // Invalid machine name on create throws EntityException
        try {
            $repository->create('BadType', 'article', ['title' => 'X'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException for invalid entityType.');
        } catch (EntityException) {
        }

        // Invalid explicit ID (empty or > 64 chars)
        try {
            $repository->create('content', 'article', ['title' => 'Bad ID', 'slug' => 'bad-id'], 'usr_1', ActorType::Human, id: '  ');
            self::fail('Expected EntityException for blank entity ID.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Entity ID', $e->getMessage());
        }

        // Invalid operand for contains / in filter
        try {
            $repository->list(new EntityQuery('content', 'article', filters: ['title' => ['contains' => 123]]));
            self::fail('Expected EntityException for non-string contains operand.');
        } catch (EntityException $e) {
            self::assertStringContainsString('contains', $e->getMessage());
        }

        try {
            $repository->list(new EntityQuery('content', 'article', filters: ['slug' => ['in' => 'not-an-array']]));
            self::fail('Expected EntityException for non-array in operand.');
        } catch (EntityException $e) {
            self::assertStringContainsString('requires an array', $e->getMessage());
        }

        // Unsupported filter operator
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Unsupported filter operator');
        $repository->list(new EntityQuery('content', 'article', filters: ['title' => ['regex' => '.*']]));
    }

    public function testJsonFieldRoundTripAcrossCreateUpdateTransitionListAndRevisions(): void
    {
        $clock = new class (new DateTimeImmutable('2026-11-23T12:00:00+00:00', new DateTimeZone('UTC'))) implements ClockInterface {
            public function __construct(public DateTimeImmutable $current) {}

            public function now(): DateTimeImmutable
            {
                return $this->current;
            }
        };

        [$repository, $registry, $connection] = $this->createArticleRepository($clock);
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'meta', 'json'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'meta', 'Meta'));

        $initialMeta = [
            'author' => 'Alice',
            'nested' => ['count' => 2],
            'tags' => ['cms', 'php'],
        ];

        $created = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: [
                'title' => 'JSON Article',
                'slug' => 'json-round-trip',
                'meta' => $initialMeta,
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            logMessage: 'Created with json field',
            id: 'ent_json_1',
        );

        self::assertSame($initialMeta, $created->fields['meta']);
        $fetchedAfterCreate = $repository->findById('ent_json_1');
        self::assertNotNull($fetchedAfterCreate);
        self::assertSame($created->toArray(), $fetchedAfterCreate->toArray());

        // Updating an unrelated field must preserve the json field as a denormalized array
        $clock->current = new DateTimeImmutable('2026-11-23T12:01:00+00:00', new DateTimeZone('UTC'));
        $updatedUnrelated = $repository->update(
            entityId: 'ent_json_1',
            fields: ['title' => 'JSON Article Revised'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            logMessage: 'Updated title only',
        );
        self::assertSame($initialMeta, $updatedUnrelated->fields['meta']);
        $fetchedAfterUnrelated = $repository->findById('ent_json_1');
        self::assertNotNull($fetchedAfterUnrelated);
        self::assertSame($updatedUnrelated->toArray(), $fetchedAfterUnrelated->toArray());

        // Updating the json field itself must also return denormalized array matching findById()
        $clock->current = new DateTimeImmutable('2026-11-23T12:02:00+00:00', new DateTimeZone('UTC'));
        $updatedMeta = [
            'author' => 'Bob',
            'nested' => ['count' => 5],
            'tags' => ['entity'],
        ];
        $updatedJson = $repository->update(
            entityId: 'ent_json_1',
            fields: ['meta' => $updatedMeta],
            actorId: 'agt_1',
            actorType: ActorType::Agent,
            logMessage: 'Updated json metadata',
        );
        self::assertSame($updatedMeta, $updatedJson->fields['meta']);
        $fetchedAfterJsonUpdate = $repository->findById('ent_json_1');
        self::assertNotNull($fetchedAfterJsonUpdate);
        self::assertSame($updatedJson->toArray(), $fetchedAfterJsonUpdate->toArray());

        // Transitioning must preserve denormalized fields and uniform normalized revision JSON payload
        $clock->current = new DateTimeImmutable('2026-11-23T12:03:00+00:00', new DateTimeZone('UTC'));
        $transitioned = $repository->transition(
            entityId: 'ent_json_1',
            target: WorkflowState::InReview,
            actorId: 'usr_editor',
            actorType: ActorType::Human,
            logMessage: 'Submitted for review',
        );
        self::assertSame($updatedMeta, $transitioned->fields['meta']);
        $fetchedAfterTransition = $repository->findById('ent_json_1');
        self::assertNotNull($fetchedAfterTransition);
        self::assertSame($transitioned->toArray(), $fetchedAfterTransition->toArray());

        $updateRevisionRow = $connection->query()
            ->table(EntitySchemaInstaller::REVISIONS_TABLE)
            ->select('fields')
            ->where('revision_id', '=', $updatedJson->revisionId)
            ->first();
        $transitionRevisionRow = $connection->query()
            ->table(EntitySchemaInstaller::REVISIONS_TABLE)
            ->select('fields')
            ->where('revision_id', '=', $transitioned->revisionId)
            ->first();
        self::assertNotNull($updateRevisionRow);
        self::assertNotNull($transitionRevisionRow);
        self::assertSame($updateRevisionRow['fields'] ?? null, $transitionRevisionRow['fields'] ?? null);

        // list() returns matching denormalized EntityRecord
        $page = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['slug' => 'json-round-trip'],
        ));
        self::assertCount(1, $page->items);
        self::assertSame($transitioned->toArray(), $page->items[0]->toArray());

        // revisions() returns denormalized arrays for every revision newest-first
        $revisions = $repository->revisions('ent_json_1');
        self::assertCount(4, $revisions);
        self::assertSame($updatedMeta, $revisions[0]->fields['meta']);
        self::assertSame($updatedMeta, $revisions[1]->fields['meta']);
        self::assertSame($initialMeta, $revisions[2]->fields['meta']);
        self::assertSame($initialMeta, $revisions[3]->fields['meta']);
    }

    public function testCompositeLabelTemplateResolutionAndSingleBundleLookupInList(): void
    {
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $innerRegistry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);

        $innerRegistry->saveEntityType(new EntityTypeDefinition('directory', 'Directory'));
        $innerRegistry->saveBundle(new BundleDefinition(
            entityType: 'directory',
            id: 'person',
            label: 'Person',
            labelTemplate: '{first_name} {last_name} [{state}]',
        ));
        $innerRegistry->saveFieldStorage(new FieldStorageDefinition('directory', 'first_name', 'string'));
        $innerRegistry->saveFieldStorage(new FieldStorageDefinition('directory', 'last_name', 'string'));
        $innerRegistry->saveFieldInstance(new FieldInstanceDefinition('directory', 'person', 'first_name', 'First Name'));
        $innerRegistry->saveFieldInstance(new FieldInstanceDefinition('directory', 'person', 'last_name', 'Last Name'));

        $countingRegistry = new class ($innerRegistry) implements EntitySchemaRegistryInterface {
            public int $getBundleCalls = 0;

            public function __construct(private readonly EntitySchemaRegistryInterface $inner) {}

            public function saveEntityType(EntityTypeDefinition $definition): void
            {
                $this->inner->saveEntityType($definition);
            }

            public function getEntityType(string $id): ?EntityTypeDefinition
            {
                return $this->inner->getEntityType($id);
            }

            public function deleteEntityType(string $id): void
            {
                $this->inner->deleteEntityType($id);
            }

            public function listEntityTypes(): array
            {
                return $this->inner->listEntityTypes();
            }

            public function saveBundle(BundleDefinition $definition): void
            {
                $this->inner->saveBundle($definition);
            }

            public function getBundle(string $entityType, string $id): ?BundleDefinition
            {
                ++$this->getBundleCalls;

                return $this->inner->getBundle($entityType, $id);
            }

            public function deleteBundle(string $entityType, string $id): void
            {
                $this->inner->deleteBundle($entityType, $id);
            }

            public function listBundles(?string $entityType = null): array
            {
                return $this->inner->listBundles($entityType);
            }

            public function saveFieldStorage(FieldStorageDefinition $definition): void
            {
                $this->inner->saveFieldStorage($definition);
            }

            public function getFieldStorage(string $entityType, string $name): ?FieldStorageDefinition
            {
                return $this->inner->getFieldStorage($entityType, $name);
            }

            public function deleteFieldStorage(string $entityType, string $name): void
            {
                $this->inner->deleteFieldStorage($entityType, $name);
            }

            public function listFieldStorages(?string $entityType = null): array
            {
                return $this->inner->listFieldStorages($entityType);
            }

            public function saveFieldInstance(FieldInstanceDefinition $definition): void
            {
                $this->inner->saveFieldInstance($definition);
            }

            public function getFieldInstance(string $entityType, string $bundle, string $fieldName): ?FieldInstanceDefinition
            {
                return $this->inner->getFieldInstance($entityType, $bundle, $fieldName);
            }

            public function deleteFieldInstance(string $entityType, string $bundle, string $fieldName): void
            {
                $this->inner->deleteFieldInstance($entityType, $bundle, $fieldName);
            }

            public function listFieldInstances(string $entityType, string $bundle): array
            {
                return $this->inner->listFieldInstances($entityType, $bundle);
            }
        };

        $repository = new DatabaseEntityRepository(
            connection: $this->createConnection(),
            schemaRegistry: $countingRegistry,
            fieldTypeRegistry: $fieldTypes,
        );

        $ada = $repository->create(
            entityType: 'directory',
            bundle: 'person',
            fields: ['first_name' => 'Ada', 'last_name' => 'Lovelace'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'person_1',
        );
        self::assertSame('Ada Lovelace [draft]', $ada->displayLabel());
        self::assertSame('Ada Lovelace [draft]', $ada->toArray()['display_label']);

        $grace = $repository->create(
            entityType: 'directory',
            bundle: 'person',
            fields: ['first_name' => 'Grace'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'person_2',
        );
        self::assertSame('Grace [draft]', $grace->displayLabel());

        $alan = $repository->create(
            entityType: 'directory',
            bundle: 'person',
            fields: ['first_name' => 'Alan', 'last_name' => 'Turing'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'person_3',
        );
        self::assertSame('Alan Turing [draft]', $alan->displayLabel());

        // Update refreshes displayLabel
        $updatedGrace = $repository->update('person_2', ['last_name' => 'Hopper'], 'usr_1', ActorType::Human);
        self::assertSame('Grace Hopper [draft]', $updatedGrace->displayLabel());

        // Transition refreshes {state} in displayLabel
        $publishedAda = $repository->transition('person_1', WorkflowState::Published, 'usr_1', ActorType::Human);
        self::assertSame('Ada Lovelace [published]', $publishedAda->displayLabel());
        self::assertSame('Ada Lovelace [published]', $repository->findById('person_1')?->displayLabel());

        // list() with 3 rows must call getBundle() exactly ONCE (no N+1 bundle lookups)
        $countingRegistry->getBundleCalls = 0;
        $page = $repository->list(new EntityQuery(
            entityType: 'directory',
            bundle: 'person',
            sort: [['field' => 'id', 'direction' => 'asc']],
        ));

        self::assertSame(1, $countingRegistry->getBundleCalls);
        self::assertCount(3, $page->items);
        self::assertSame('Ada Lovelace [published]', $page->items[0]->displayLabel());
        self::assertSame('Grace Hopper [draft]', $page->items[1]->displayLabel());
        self::assertSame('Alan Turing [draft]', $page->items[2]->displayLabel());

        // Empty list() result should not need any bundle lookup
        $countingRegistry->getBundleCalls = 0;
        $emptyPage = $repository->list(new EntityQuery(
            entityType: 'directory',
            bundle: 'person',
            state: WorkflowState::Archived,
        ));
        self::assertSame(0, $countingRegistry->getBundleCalls);
        self::assertSame(0, $emptyPage->total);
    }

    public function testEntityReferenceIndexSyncsOnCreateUpdateDeleteAndSupportsMultiValueAndRebuild(): void
    {
        [$repository, $registry, $connection] = $this->createArticleRepository();
        self::assertInstanceOf(EntityReferenceIndexInterface::class, $repository);

        // Blank target ID returns empty / 0 without error
        self::assertSame(0, $repository->countReferencing('   '));
        self::assertSame([], $repository->findReferencing('   '));

        // Setup taxonomy_term (topic) and directory (person with label_template)
        $registry->saveEntityType(new EntityTypeDefinition('taxonomy_term', 'Taxonomy Term'));
        $registry->saveBundle(new BundleDefinition('taxonomy_term', 'topic', 'Topic'));
        $registry->saveFieldStorage(new FieldStorageDefinition('taxonomy_term', 'name', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('taxonomy_term', 'topic', 'name', 'Name', required: true));

        $registry->saveEntityType(new EntityTypeDefinition('directory', 'Directory'));
        $registry->saveBundle(new BundleDefinition('directory', 'person', 'Person', labelTemplate: '{first_name} {last_name}'));
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'first_name', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'last_name', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'directory',
            name: 'favorite_topic',
            type: 'entity_reference',
            cardinality: 1,
            settings: ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['topic']],
        ));
        $registry->saveFieldInstance(new FieldInstanceDefinition('directory', 'person', 'first_name', 'First Name', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('directory', 'person', 'last_name', 'Last Name'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('directory', 'person', 'favorite_topic', 'Favorite Topic'));

        // Single-value, bounded multi-value (cardinality: 3), and unlimited multi-value (cardinality: -1) entity_reference fields
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'primary_topic',
            type: 'entity_reference',
            cardinality: 1,
            settings: ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['topic']],
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'related_topics',
            type: 'entity_reference',
            cardinality: -1,
            settings: ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['topic']],
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'featured_topics',
            type: 'entity_reference',
            cardinality: 3,
            settings: ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['topic']],
        ));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'primary_topic', 'Primary Topic'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'related_topics', 'Related Topics'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'featured_topics', 'Featured Topics'));

        $phpTopic = $repository->create('taxonomy_term', 'topic', ['name' => 'PHP'], 'usr_1', ActorType::Human, id: 'term_php');
        $aiTopic = $repository->create('taxonomy_term', 'topic', ['name' => 'AI'], 'usr_1', ActorType::Human, id: 'term_ai');
        $cmsTopic = $repository->create('taxonomy_term', 'topic', ['name' => 'CMS'], 'usr_1', ActorType::Human, id: 'term_cms');

        self::assertSame(0, $repository->countReferencing('term_php'));
        self::assertSame([], $repository->findReferencing('term_php'));

        // 1. Create entities with single-value and multi-value references
        $art1 = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: [
                'title' => 'PhrameCMS Architecture',
                'slug' => 'phramecms-architecture',
                'primary_topic' => 'term_php',
                'related_topics' => ['term_ai', 'term_cms'],
                'featured_topics' => ['term_php', 'term_ai'],
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            state: WorkflowState::Published,
            id: 'art_1',
        );

        $person1 = $repository->create(
            entityType: 'directory',
            bundle: 'person',
            fields: [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'favorite_topic' => 'term_php',
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'person_1',
        );

        // Verify raw index table rows including metadata & deltas
        $art1Rows = $connection->query()
            ->table(EntitySchemaInstaller::REFERENCES_TABLE)
            ->where('source_id', '=', $art1->id)
            ->orderBy('field_name', 'ASC')
            ->orderBy('delta', 'ASC')
            ->get();
        self::assertCount(5, $art1Rows);
        self::assertSame('content', $art1Rows[0]['source_entity_type']);
        self::assertSame('article', $art1Rows[0]['source_bundle']);
        self::assertSame('featured_topics', $art1Rows[0]['field_name']);
        self::assertSame(0, self::requireRowInt($art1Rows[0]['delta'] ?? null));
        self::assertSame('term_php', $art1Rows[0]['target_id']);
        self::assertSame('featured_topics', $art1Rows[1]['field_name']);
        self::assertSame(1, self::requireRowInt($art1Rows[1]['delta'] ?? null));
        self::assertSame('term_ai', $art1Rows[1]['target_id']);
        self::assertSame('primary_topic', $art1Rows[2]['field_name']);
        self::assertSame(0, self::requireRowInt($art1Rows[2]['delta'] ?? null));
        self::assertSame('term_php', $art1Rows[2]['target_id']);
        self::assertSame('related_topics', $art1Rows[3]['field_name']);
        self::assertSame(0, self::requireRowInt($art1Rows[3]['delta'] ?? null));
        self::assertSame('term_ai', $art1Rows[3]['target_id']);
        self::assertSame('related_topics', $art1Rows[4]['field_name']);
        self::assertSame(1, self::requireRowInt($art1Rows[4]['delta'] ?? null));
        self::assertSame('term_cms', $art1Rows[4]['target_id']);

        // Count & findReferencing for term_php (art_1.featured_topics, art_1.primary_topic, person_1.favorite_topic)
        self::assertSame(3, $repository->countReferencing($phpTopic->id));
        self::assertSame(2, $repository->countReferencing($aiTopic->id));
        self::assertSame(1, $repository->countReferencing($cmsTopic->id));

        $phpUsages = $repository->findReferencing($phpTopic->id);
        self::assertCount(3, $phpUsages);
        self::assertSame('art_1', $phpUsages[0]->sourceId);
        self::assertSame('content', $phpUsages[0]->sourceEntityType);
        self::assertSame('article', $phpUsages[0]->sourceBundle);
        self::assertSame('PhrameCMS Architecture', $phpUsages[0]->sourceDisplayLabel);
        self::assertSame(WorkflowState::Published, $phpUsages[0]->sourceState);
        self::assertSame('featured_topics', $phpUsages[0]->fieldName);

        self::assertSame('art_1', $phpUsages[1]->sourceId);
        self::assertSame('primary_topic', $phpUsages[1]->fieldName);

        self::assertSame($person1->id, $phpUsages[2]->sourceId);
        self::assertSame('directory', $phpUsages[2]->sourceEntityType);
        self::assertSame('person', $phpUsages[2]->sourceBundle);
        self::assertSame('Ada Lovelace', $phpUsages[2]->sourceDisplayLabel);
        self::assertSame(WorkflowState::Draft, $phpUsages[2]->sourceState);
        self::assertSame('favorite_topic', $phpUsages[2]->fieldName);

        // Limit parameter caps returned usages while keeping deterministic ordering
        $limitedUsages = $repository->findReferencing($phpTopic->id, limit: 2);
        self::assertCount(2, $limitedUsages);
        self::assertSame('featured_topics', $limitedUsages[0]->fieldName);
        self::assertSame('primary_topic', $limitedUsages[1]->fieldName);

        // Transitioning source entity updates sourceState reported by findReferencing()
        $repository->transition($person1->id, WorkflowState::Published, 'usr_1', ActorType::Human);
        $afterTransition = $repository->findReferencing($phpTopic->id);
        self::assertSame(WorkflowState::Published, $afterTransition[2]->sourceState);

        // 2. Update: replace single reference, remove/replace multi-value references, clear optional field via null & empty list
        $repository->update(
            entityId: $art1->id,
            fields: [
                'primary_topic' => 'term_cms',
                'related_topics' => ['term_php'],
                'featured_topics' => [],
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );

        self::assertSame(2, $repository->countReferencing($phpTopic->id)); // art_1.related_topics + person_1.favorite_topic
        self::assertSame(0, $repository->countReferencing($aiTopic->id));
        self::assertSame(1, $repository->countReferencing($cmsTopic->id)); // art_1.primary_topic

        // Clearing optional reference field via null removes its index entry
        $repository->update(
            entityId: $person1->id,
            fields: ['favorite_topic' => null],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );
        self::assertSame(1, $repository->countReferencing($phpTopic->id));

        // 3. Rebuild: simulate pre-populated entities with wiped/stale reference index
        $connection->query()->table(EntitySchemaInstaller::REFERENCES_TABLE)->delete();
        $connection->query()->table(EntitySchemaInstaller::REFERENCES_TABLE)->insert([
            'source_id' => $art1->id,
            'source_entity_type' => 'content',
            'source_bundle' => 'article',
            'field_name' => 'primary_topic',
            'delta' => 0,
            'target_id' => 'term_ai', // stale bogus reference
        ]);
        self::assertSame(0, $repository->countReferencing($phpTopic->id));
        self::assertSame(1, $repository->countReferencing($aiTopic->id));

        $rebuiltCount = $repository->rebuild();
        self::assertSame(2, $rebuiltCount); // art_1.primary_topic -> term_cms, art_1.related_topics[0] -> term_php
        self::assertSame(1, $repository->countReferencing($phpTopic->id));
        self::assertSame(0, $repository->countReferencing($aiTopic->id));
        self::assertSame(1, $repository->countReferencing($cmsTopic->id));

        $rebuiltCmsUsages = $repository->findReferencing($cmsTopic->id);
        self::assertCount(1, $rebuiltCmsUsages);
        self::assertSame('art_1', $rebuiltCmsUsages[0]->sourceId);
        self::assertSame('primary_topic', $rebuiltCmsUsages[0]->fieldName);

        // 4. Delete referencing entity removes all of its reference index rows
        $repository->delete($art1->id);
        self::assertSame(0, $repository->countReferencing($phpTopic->id));
        self::assertSame(0, $repository->countReferencing($cmsTopic->id));
        self::assertSame(
            0,
            $connection->query()
                ->table(EntitySchemaInstaller::REFERENCES_TABLE)
                ->where('source_id', '=', $art1->id)
                ->count(),
        );

        // Invalid limit (< 1) throws EntityException
        try {
            $repository->findReferencing($phpTopic->id, limit: 0);
            self::fail('Expected EntityException for invalid reference lookup limit.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Reference lookup limit', $e->getMessage());
        }

        // Invalid offset (< 0) throws EntityException
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Reference lookup offset');
        $repository->findReferencing($phpTopic->id, limit: 10, offset: -1);
    }

    public function testFindReferencingChunksHighFanInSourceIdsAndSupportsOffsetPagination(): void
    {
        [$repository, $registry, $connection] = $this->createArticleRepository();

        $registry->saveEntityType(new EntityTypeDefinition('taxonomy_term', 'Taxonomy Term'));
        $registry->saveBundle(new BundleDefinition('taxonomy_term', 'topic', 'Topic'));
        $registry->saveFieldStorage(new FieldStorageDefinition('taxonomy_term', 'name', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('taxonomy_term', 'topic', 'name', 'Name', required: true));

        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'primary_topic',
            type: 'entity_reference',
            cardinality: 1,
            settings: ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['topic']],
        ));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'primary_topic', 'Primary Topic'));

        $topic = $repository->create('taxonomy_term', 'topic', ['name' => 'High Fan-In Topic'], 'usr_1', ActorType::Human, id: 'term_hot');
        $now = '2026-11-23T12:00:00.000000+00:00';
        $totalSources = 1050;

        $connection->transactional(static function () use ($connection, $topic, $now, $totalSources): void {
            for ($i = 1; $i <= $totalSources; $i++) {
                $sourceId = sprintf('src_%04d', $i);
                $state = ($i % 2 === 0) ? WorkflowState::Published->value : WorkflowState::Draft->value;
                $fieldsJson = json_encode([
                    'title' => sprintf('Article %04d', $i),
                    'slug' => sprintf('article-%04d', $i),
                    'primary_topic' => $topic->id,
                ], JSON_THROW_ON_ERROR);

                $connection->query()->table(EntitySchemaInstaller::ENTITIES_TABLE)->insert([
                    'id' => $sourceId,
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'revision_id' => sprintf('rev_%04d', $i),
                    'state' => $state,
                    'fields' => $fieldsJson,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'created_by' => 'usr_1',
                    'updated_by' => 'usr_1',
                ]);

                $connection->query()->table(EntitySchemaInstaller::REFERENCES_TABLE)->insert([
                    'source_id' => $sourceId,
                    'source_entity_type' => 'content',
                    'source_bundle' => 'article',
                    'field_name' => 'primary_topic',
                    'delta' => 0,
                    'target_id' => $topic->id,
                ]);
            }
        });

        self::assertSame($totalSources, $repository->countReferencing($topic->id));

        // High fan-in lookup (>1,000 distinct source IDs) succeeds across chunked SQL IN clauses
        $allUsages = $repository->findReferencing($topic->id, limit: $totalSources + 50);
        self::assertCount($totalSources, $allUsages);
        self::assertSame('src_0001', $allUsages[0]->sourceId);
        self::assertSame('Article 0001', $allUsages[0]->sourceDisplayLabel);
        self::assertSame(WorkflowState::Draft, $allUsages[0]->sourceState);
        self::assertSame('src_0500', $allUsages[499]->sourceId);
        self::assertSame('src_0501', $allUsages[500]->sourceId);
        self::assertSame('src_1000', $allUsages[999]->sourceId);
        self::assertSame(WorkflowState::Published, $allUsages[999]->sourceState);
        self::assertSame('src_1050', $allUsages[1049]->sourceId);
        self::assertSame('Article 1050', $allUsages[1049]->sourceDisplayLabel);

        // Offset pagination returns exact slice across chunk boundaries
        $page = $repository->findReferencing($topic->id, limit: 25, offset: 1000);
        self::assertCount(25, $page);
        self::assertSame('src_1001', $page[0]->sourceId);
        self::assertSame('src_1025', $page[24]->sourceId);

        // Offset beyond total count returns empty array cleanly
        self::assertSame([], $repository->findReferencing($topic->id, limit: 10, offset: 2000));

        // Corrupt state on stored source entity throws EntityException
        $connection->query()
            ->table(EntitySchemaInstaller::ENTITIES_TABLE)
            ->where('id', '=', 'src_0001')
            ->update(['state' => 'invalid_state']);

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('invalid state');
        $repository->findReferencing($topic->id, limit: 1);
    }

    public function testFieldIndexMaintenanceOnCreateUpdateDeleteAndNonIndexableTypes(): void
    {
        [$repository, $registry, $connection] = $this->createIndexedShowcaseRepository(indexed: true);
        self::assertInstanceOf(EntityFieldIndexInterface::class, $repository->fieldIndex());

        $cat = $repository->create('taxonomy_term', 'category', ['name' => 'Tech'], 'usr_1', ActorType::Human, id: 'cat_tech');
        $cat2 = $repository->create('taxonomy_term', 'category', ['name' => 'Science'], 'usr_1', ActorType::Human, id: 'cat_sci');

        // Create populates indexed scalar & multi-value rows, while skipping non-indexed & non-indexable (text/json) fields
        $created = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: [
                'title' => 'Indexed Article',
                'slug' => 'indexed-article',
                'published_at' => '2026-11-23T12:00:00+02:00',
                'views' => 42,
                'rating' => 4.5,
                'featured' => true,
                'category' => $cat->id,
                'tags' => ['php', 'cms'],
                'summary' => 'Not indexed string',
                'body' => 'Text field ignored even with indexed=true',
                'meta' => ['k' => 'v'],
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'art_idx_1',
        );

        $rows = $connection->query()
            ->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
            ->where('entity_id', '=', $created->id)
            ->orderBy('field_name', 'ASC')
            ->orderBy('delta', 'ASC')
            ->get();

        // Expected indexed fields: category, featured, published_at, rating, slug, tags[0], tags[1], title, views (9 rows)
        self::assertCount(9, $rows);

        $byFieldDelta = [];
        foreach ($rows as $row) {
            $fieldName = is_string($row['field_name'] ?? null) ? $row['field_name'] : '';
            $delta = self::requireRowInt($row['delta'] ?? null);
            $byFieldDelta[$fieldName . ':' . $delta] = $row;
        }

        self::assertSame('cat_tech', $byFieldDelta['category:0']['value_string'] ?? null);
        self::assertNull($byFieldDelta['category:0']['value_int'] ?? null);
        self::assertSame(true, (bool) ($byFieldDelta['featured:0']['value_bool'] ?? false));
        self::assertSame('2026-11-23T10:00:00.000000Z', $byFieldDelta['published_at:0']['value_string'] ?? null);
        $rawRating = $byFieldDelta['rating:0']['value_float'] ?? null;
        self::assertTrue(is_float($rawRating) || is_int($rawRating) || is_numeric($rawRating));
        self::assertEqualsWithDelta(4.5, (float) $rawRating, 0.0001);
        self::assertSame('indexed-article', $byFieldDelta['slug:0']['value_string'] ?? null);
        self::assertSame('php', $byFieldDelta['tags:0']['value_string'] ?? null);
        self::assertSame('cms', $byFieldDelta['tags:1']['value_string'] ?? null);
        self::assertSame('Indexed Article', $byFieldDelta['title:0']['value_string'] ?? null);
        self::assertSame(42, self::requireRowInt($byFieldDelta['views:0']['value_int'] ?? null));
        self::assertArrayNotHasKey('summary:0', $byFieldDelta);
        self::assertArrayNotHasKey('body:0', $byFieldDelta);
        self::assertArrayNotHasKey('meta:0', $byFieldDelta);

        // Update: modify values, clear optional fields to null, shrink multi-value list
        $repository->update(
            entityId: $created->id,
            fields: [
                'views' => 99,
                'rating' => null,
                'featured' => false,
                'category' => $cat2->id,
                'tags' => ['sql'],
                'published_at' => null,
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );

        $updatedRows = $connection->query()
            ->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
            ->where('entity_id', '=', $created->id)
            ->orderBy('field_name', 'ASC')
            ->orderBy('delta', 'ASC')
            ->get();

        // Remaining: category, featured, slug, tags[0], title, views (6 rows; rating, published_at, tags[1] removed)
        self::assertCount(6, $updatedRows);
        $updatedMap = [];
        foreach ($updatedRows as $row) {
            $fieldName = is_string($row['field_name'] ?? null) ? $row['field_name'] : '';
            $delta = self::requireRowInt($row['delta'] ?? null);
            $updatedMap[$fieldName . ':' . $delta] = $row;
        }
        self::assertSame(99, self::requireRowInt($updatedMap['views:0']['value_int'] ?? null));
        self::assertSame(false, (bool) ($updatedMap['featured:0']['value_bool'] ?? true));
        self::assertSame('cat_sci', $updatedMap['category:0']['value_string'] ?? null);
        self::assertSame('sql', $updatedMap['tags:0']['value_string'] ?? null);
        self::assertArrayNotHasKey('tags:1', $updatedMap);
        self::assertArrayNotHasKey('rating:0', $updatedMap);
        self::assertArrayNotHasKey('published_at:0', $updatedMap);

        // Delete removes all index rows for the entity
        $repository->delete($created->id);
        self::assertSame(
            0,
            $connection->query()
                ->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
                ->where('entity_id', '=', $created->id)
                ->count(),
        );
    }

    public function testIndexedAndNonIndexedQueryParityAcrossAllTypesAndMixedFallback(): void
    {
        $clock = new class (new DateTimeImmutable('2026-11-23T10:00:00+00:00', new DateTimeZone('UTC'))) implements ClockInterface {
            public function __construct(public DateTimeImmutable $current) {}

            public function now(): DateTimeImmutable
            {
                return $this->current;
            }
        };

        [$indexedRepo] = $this->createIndexedShowcaseRepository(indexed: true, clock: $clock);
        [$plainRepo] = $this->createIndexedShowcaseRepository(indexed: false, clock: $clock, tablePrefix: 'plain_');

        $seed = static function (DatabaseEntityRepository $repo) use ($clock): void {
            $clock->current = new DateTimeImmutable('2026-11-23T10:00:00+00:00', new DateTimeZone('UTC'));
            $repo->create('taxonomy_term', 'category', ['name' => 'Engineering'], 'usr_1', ActorType::Human, id: 'cat_eng');
            $repo->create('taxonomy_term', 'category', ['name' => 'Product'], 'usr_1', ActorType::Human, id: 'cat_prod');

            $fixtures = [
                [
                    'id' => 'ent_1',
                    'time' => '2026-11-23T10:01:00+00:00',
                    'actor' => 'usr_1',
                    'state' => WorkflowState::Published,
                    'fields' => [
                        'title' => 'Alpha PHP Guide',
                        'slug' => 'alpha-php',
                        'published_at' => '2026-11-20T08:00:00Z',
                        'views' => 100,
                        'rating' => 4.5,
                        'featured' => true,
                        'category' => 'cat_eng',
                        'tags' => ['php', 'cms'],
                        'summary' => 'Deep dive into PHP 8.5',
                    ],
                ],
                [
                    'id' => 'ent_2',
                    'time' => '2026-11-23T10:02:00+00:00',
                    'actor' => 'usr_2',
                    'state' => WorkflowState::Published,
                    'fields' => [
                        'title' => 'Beta AI Notes',
                        'slug' => 'beta-ai',
                        'published_at' => '2026-11-22T12:00:00Z',
                        'views' => 250,
                        'rating' => 3.0,
                        'featured' => false,
                        'category' => 'cat_prod',
                        'tags' => ['ai', 'cms'],
                        'summary' => 'Agentic CMS overview',
                    ],
                ],
                [
                    'id' => 'ent_3',
                    'time' => '2026-11-23T10:03:00+00:00',
                    'actor' => 'usr_1',
                    'state' => WorkflowState::Draft,
                    'fields' => [
                        'title' => 'Gamma Draft Guide',
                        'slug' => 'gamma-draft',
                        'views' => 50,
                        'featured' => true,
                        'category' => 'cat_eng',
                        'tags' => ['php', 'drafts'],
                        'summary' => 'Work in progress',
                    ],
                ],
                [
                    'id' => 'ent_4',
                    'time' => '2026-11-23T10:04:00+00:00',
                    'actor' => 'usr_3',
                    'state' => WorkflowState::Published,
                    'fields' => [
                        'title' => 'Delta Release 100%_Ready!',
                        'slug' => 'delta-release',
                        'published_at' => '2026-11-21T09:30:00Z',
                        'views' => 175,
                        'rating' => 4.5,
                        'featured' => false,
                        'tags' => ['release'],
                        'summary' => 'Release notes for v1',
                    ],
                ],
                [
                    'id' => 'ent_5',
                    'time' => '2026-11-23T10:05:00+00:00',
                    'actor' => 'usr_2',
                    'state' => WorkflowState::Published,
                    'fields' => [
                        'title' => 'Epsilon Minimal',
                        'slug' => 'epsilon-minimal',
                        'views' => 100,
                        'rating' => 5.0,
                        'featured' => false,
                        'tags' => [],
                        'summary' => 'Minimal entry',
                    ],
                ],
            ];

            foreach ($fixtures as $fixture) {
                $clock->current = new DateTimeImmutable($fixture['time'], new DateTimeZone('UTC'));
                $repo->create(
                    entityType: 'content',
                    bundle: 'article',
                    fields: $fixture['fields'],
                    actorId: $fixture['actor'],
                    actorType: ActorType::Human,
                    state: $fixture['state'],
                    id: $fixture['id'],
                );
            }
        };

        $seed($indexedRepo);
        $seed($plainRepo);

        $queries = [
            'default sort + pagination' => new EntityQuery('content', 'article', limit: 2, offset: 1),
            'string exact + slug in' => new EntityQuery('content', 'article', filters: ['slug' => ['alpha-php', 'delta-release']], sort: [['field' => 'title', 'direction' => 'asc']]),
            'string contains with LIKE metacharacters' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => '100%_ready!']]),
            'string contains case-insensitive' => new EntityQuery('content', 'article', filters: ['title' => ['contains' => 'guide']], sort: [['field' => 'views', 'direction' => 'desc']]),
            'integer range + boolean equality' => new EntityQuery('content', 'article', filters: ['views' => ['>=' => 100, '<' => 250], 'featured' => false], sort: [['field' => 'views', 'direction' => 'asc']]),
            'integer fractional float range' => new EntityQuery('content', 'article', filters: ['views' => ['>' => 99.5, '<=' => 175.5]], sort: [['field' => 'id', 'direction' => 'asc']]),
            'float equality with int operand + sort desc nullable' => new EntityQuery('content', 'article', filters: ['rating' => ['>=' => 3]], sort: [['field' => 'rating', 'direction' => 'desc']]),
            'float nullable sort asc (nulls first)' => new EntityQuery('content', 'article', sort: [['field' => 'rating', 'direction' => 'asc']]),
            'float nullable sort desc (nulls last)' => new EntityQuery('content', 'article', sort: [['field' => 'rating', 'direction' => 'desc']]),
            'boolean neq + state filter' => new EntityQuery('content', 'article', filters: ['featured' => ['!=' => true]], state: WorkflowState::Published, sort: [['field' => 'views', 'direction' => 'desc']], limit: 2, offset: 1),
            'datetime range + sort asc nullable' => new EntityQuery('content', 'article', filters: ['published_at' => ['>=' => '2026-11-20T08:00:00Z', '<=' => '2026-11-21T23:59:59Z']], sort: [['field' => 'published_at', 'direction' => 'asc']]),
            'entity_reference filter' => new EntityQuery('content', 'article', filters: ['category' => 'cat_eng'], sort: [['field' => 'views', 'direction' => 'asc']]),
            'entity_reference null filter' => new EntityQuery('content', 'article', filters: ['category' => null], sort: [['field' => 'id', 'direction' => 'asc']]),
            'entity_reference not null filter' => new EntityQuery('content', 'article', filters: ['category' => ['!=' => null]], sort: [['field' => 'id', 'direction' => 'asc']]),
            'entity_reference in with null' => new EntityQuery('content', 'article', filters: ['category' => ['in' => ['cat_prod', null]]], sort: [['field' => 'id', 'direction' => 'asc']]),
            'multi-value equality' => new EntityQuery('content', 'article', filters: ['tags' => 'php'], sort: [['field' => 'created_at', 'direction' => 'asc']]),
            'multi-value neq includes empty/missing' => new EntityQuery('content', 'article', filters: ['tags' => ['!=' => 'php']], sort: [['field' => 'id', 'direction' => 'asc']]),
            'multi-value in' => new EntityQuery('content', 'article', filters: ['tags' => ['in' => ['ai', 'release']]], sort: [['field' => 'id', 'direction' => 'asc']]),
            'multi-value contains' => new EntityQuery('content', 'article', filters: ['tags' => ['contains' => 'rel']], sort: [['field' => 'id', 'direction' => 'asc']]),
            'multi-value contains empty string excludes empty list' => new EntityQuery('content', 'article', filters: ['tags' => ['contains' => '']], sort: [['field' => 'id', 'direction' => 'asc']]),
            'empty in returns empty page' => new EntityQuery('content', 'article', filters: ['slug' => []]),
            'base columns filter and sort' => new EntityQuery('content', 'article', filters: ['createdBy' => ['in' => ['usr_1', 'usr_2']], 'state' => 'published'], sort: [['field' => 'createdAt', 'direction' => 'desc']]),
            'offset beyond total' => new EntityQuery('content', 'article', filters: ['featured' => false], sort: [['field' => 'views', 'direction' => 'asc']], limit: 2, offset: 10),
            'mixed query: indexed filter + non-indexed filter + pagination' => new EntityQuery(
                entityType: 'content',
                bundle: 'article',
                filters: ['featured' => false, 'summary' => ['contains' => 'v1']],
                sort: [['field' => 'views', 'direction' => 'desc']],
                limit: 1,
                offset: 0,
            ),
            'mixed query: indexed filter + non-indexed sort + pagination' => new EntityQuery(
                entityType: 'content',
                bundle: 'article',
                filters: ['views' => ['>=' => 100]],
                sort: [['field' => 'summary', 'direction' => 'asc']],
                limit: 2,
                offset: 1,
            ),
        ];

        foreach ($queries as $label => $query) {
            $indexedPage = $indexedRepo->list($query);
            $plainPage = $plainRepo->list($query);

            self::assertSame($plainPage->total, $indexedPage->total, sprintf('Total mismatch for "%s".', $label));
            self::assertSame($plainPage->limit, $indexedPage->limit, sprintf('Limit mismatch for "%s".', $label));
            self::assertSame($plainPage->offset, $indexedPage->offset, sprintf('Offset mismatch for "%s".', $label));
            self::assertSame(
                array_map(static fn($r): string => $r->id, $plainPage->items),
                array_map(static fn($r): string => $r->id, $indexedPage->items),
                sprintf('Item order/membership mismatch for "%s".', $label),
            );
        }
    }

    public function testFieldIndexRebuildBackfillsNewlyIndexedFieldsAndSupportsScopedRebuilds(): void
    {
        [$repository, $registry, $connection] = $this->createIndexedShowcaseRepository(indexed: false);

        // Add a second entity type (directory.person) with an indexed field to test scoped rebuilds
        $registry->saveEntityType(new EntityTypeDefinition('directory', 'Directory'));
        $registry->saveBundle(new BundleDefinition('directory', 'person', 'Person'));
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'name', 'string', settings: ['indexed' => true]));
        $registry->saveFieldInstance(new FieldInstanceDefinition('directory', 'person', 'name', 'Name', required: true));

        $repository->create('content', 'article', [
            'title' => 'Before Indexing One',
            'slug' => 'before-one',
            'views' => 10,
            'rating' => 4.0,
            'featured' => true,
        ], 'usr_1', ActorType::Human, id: 'art_b1');

        $repository->create('content', 'article', [
            'title' => 'Before Indexing Two',
            'slug' => 'before-two',
            'views' => 200,
            'rating' => 5.0,
            'featured' => false,
        ], 'usr_1', ActorType::Human, id: 'art_b2');

        $repository->create('directory', 'person', ['name' => 'Ada'], 'usr_1', ActorType::Human, id: 'per_1');

        // Initially only directory.person.name is indexed (1 row)
        self::assertSame(
            1,
            $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)->count(),
        );

        // Now enable indexed: true on content.views and content.rating
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'views', 'integer', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'rating', 'float', settings: ['indexed' => true]));

        // Scoped rebuild by entityType + fieldName backfills only content.views (2 rows) and preserves directory.person.name (1 row)
        $viewsCount = $repository->rebuildFieldIndex(entityType: 'content', fieldName: 'views');
        self::assertSame(2, $viewsCount);
        self::assertSame(
            3,
            $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)->count(),
        );

        // Scoped rebuild by fieldName only backfills rating (2 rows) without touching views or name
        $ratingCount = $repository->fieldIndex()->rebuild(fieldName: 'rating');
        self::assertSame(2, $ratingCount);
        self::assertSame(
            5,
            $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)->count(),
        );

        // Scoped rebuild by entityType only rebuilds all indexed content fields (4 rows) while preserving directory rows
        $contentOnlyCount = $repository->rebuildFieldIndex(entityType: 'content');
        self::assertSame(4, $contentOnlyCount);
        self::assertSame(
            5,
            $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)->count(),
        );
        self::assertSame(
            1,
            $connection->query()
                ->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
                ->where('entity_type', '=', 'directory')
                ->count(),
        );

        // Insert a stale bogus row and verify full rebuild() clears it and writes exact 5 rows
        $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)->insert([
            'entity_id' => 'art_b1',
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'stale_field',
            'delta' => 0,
            'value_string' => 'stale',
            'value_int' => null,
            'value_float' => null,
            'value_bool' => null,
        ]);
        self::assertSame(6, $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)->count());

        $fullCount = $repository->rebuildFieldIndex();
        self::assertSame(5, $fullCount);
        self::assertSame(5, $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)->count());

        // Indexed queries now find backfilled entities accurately
        $page = $repository->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['views' => ['>=' => 100]],
            sort: [['field' => 'rating', 'direction' => 'desc']],
        ));
        self::assertSame(1, $page->total);
        self::assertSame(['art_b2'], array_map(static fn($r): string => $r->id, $page->items));

        // Invalid machine name on rebuild throws EntityException
        try {
            $repository->rebuildFieldIndex(entityType: 'BadType');
            self::fail('Expected EntityException for invalid entityType on rebuild.');
        } catch (EntityException $e) {
            self::assertStringContainsString('entity type', $e->getMessage());
        }

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('field name');
        $repository->rebuildFieldIndex(fieldName: 'BadField');
    }

    public function testValidateAndNormalizeFieldsWrapsCoreExceptionAcrossValidatorAndFieldTypeBoundaries(): void
    {
        $registry = $this->createEmptyBundleRegistry();
        $registry->saveFieldStorage(new FieldStorageDefinition('note', 'title', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('note', 'blank', 'title', 'Title'));

        $alterState = new class {
            public bool $injectBadPattern = true;
        };
        $listenerProvider = new ListenerProvider();
        $listenerProvider->addListener(
            BundleSchemaAlterEvent::class,
            static function (BundleSchemaAlterEvent $event) use ($alterState): void {
                if (!$alterState->injectBadPattern) {
                    return;
                }

                /** @var array<string, mixed> $props */
                $props = $event->schema['properties'];
                $props['title'] = ['type' => 'string', 'pattern' => '[unclosed'];
                $event->schema['properties'] = $props;
            },
        );

        $connection = $this->createConnection();
        $repository = new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $registry,
            fieldTypeRegistry: FieldTypeRegistry::withBuiltInTypes(),
            schemaCompiler: new BundleSchemaCompiler(
                $registry,
                FieldTypeRegistry::withBuiltInTypes(),
                new EventDispatcher($listenerProvider),
            ),
            schemaValidator: new JsonSchemaValidator(),
            schemaInstaller: new EntitySchemaInstaller($connection),
        );

        // 1. Malformed regex injected via BundleSchemaAlterEvent triggers CoreException in JsonSchemaValidator,
        //    which DatabaseEntityRepository must wrap as EntityException on create() and update().
        try {
            $repository->create('note', 'blank', ['title' => 'Hello'], 'usr_1', ActorType::Human, id: 'ent_wrap_1');
            self::fail('Expected EntityException when schema validator throws CoreException on create.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Entity fields validation failed for "note.blank"', $e->getMessage());
            self::assertInstanceOf(CoreException::class, $e->getPrevious());
        }

        $alterState->injectBadPattern = false;
        $repository->create('note', 'blank', ['title' => 'Hello'], 'usr_1', ActorType::Human, id: 'ent_wrap_1');

        $alterState->injectBadPattern = true;
        try {
            $repository->update('ent_wrap_1', ['title' => 'Updated'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException when schema validator throws CoreException on update.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Entity fields validation failed for "note.blank"', $e->getMessage());
            self::assertInstanceOf(CoreException::class, $e->getPrevious());
        }

        // 2. FieldTypeInterface::validate() throwing CoreException (single and multi-value) wraps in EntityException,
        //    while throwing EntityException propagates unchanged.
        $coreCrashType = new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'core_crash';
            }

            public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
            {
                return ['type' => 'string'];
            }

            public function validate(mixed $value, FieldStorageDefinition $storage, FieldInstanceDefinition $instance): ValidationResult
            {
                throw new CoreException('Custom core regex crash.');
            }

            public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return $value;
            }

            public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return $value;
            }
        };

        $entityFailType = new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'entity_fail';
            }

            public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
            {
                return ['type' => 'string'];
            }

            public function validate(mixed $value, FieldStorageDefinition $storage, FieldInstanceDefinition $instance): ValidationResult
            {
                throw new EntityException('Domain field failure.');
            }

            public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return $value;
            }

            public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return $value;
            }
        };

        $customTypes = new FieldTypeRegistry([
            ...array_values(FieldTypeRegistry::withBuiltInTypes()->all()),
            $coreCrashType,
            $entityFailType,
        ]);
        $customConfigManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $customRegistry = new ConfigEntitySchemaRegistry($customConfigManager, $customTypes);
        $customRegistry->saveEntityType(new EntityTypeDefinition('note', 'Note'));
        $customRegistry->saveBundle(new BundleDefinition('note', 'custom', 'Custom'));
        $customRegistry->saveFieldStorage(new FieldStorageDefinition('note', 'single_bad', 'core_crash'));
        $customRegistry->saveFieldStorage(new FieldStorageDefinition('note', 'multi_bad', 'core_crash', cardinality: 2));
        $customRegistry->saveFieldStorage(new FieldStorageDefinition('note', 'entity_bad', 'entity_fail'));
        $customRegistry->saveFieldInstance(new FieldInstanceDefinition('note', 'custom', 'single_bad', 'Single'));
        $customRegistry->saveFieldInstance(new FieldInstanceDefinition('note', 'custom', 'multi_bad', 'Multi'));
        $customRegistry->saveFieldInstance(new FieldInstanceDefinition('note', 'custom', 'entity_bad', 'Entity'));

        $customRepo = new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $customRegistry,
            fieldTypeRegistry: $customTypes,
        );

        try {
            $customRepo->create('note', 'custom', ['single_bad' => 'v'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException when single field validate throws CoreException.');
        } catch (EntityException $e) {
            self::assertSame('Field "single_bad" validation failed: Custom core regex crash.', $e->getMessage());
            self::assertInstanceOf(CoreException::class, $e->getPrevious());
        }

        try {
            $customRepo->create('note', 'custom', ['multi_bad' => ['v']], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException when multi-value field validate throws CoreException.');
        } catch (EntityException $e) {
            self::assertSame('Field "multi_bad[0]" validation failed: Custom core regex crash.', $e->getMessage());
            self::assertInstanceOf(CoreException::class, $e->getPrevious());
        }

        try {
            $customRepo->create('note', 'custom', ['entity_bad' => 'v'], 'usr_1', ActorType::Human);
            self::fail('Expected EntityException rethrown unchanged.');
        } catch (EntityException $e) {
            self::assertSame('Domain field failure.', $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    public function testIndexedUrlEmailAndColorFieldsCreateQueryFilterSortAndRebuild(): void
    {
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);

        $registry->saveEntityType(new EntityTypeDefinition('directory', 'Directory'));
        $registry->saveBundle(new BundleDefinition('directory', 'brand', 'Brand'));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'directory',
            name: 'website',
            type: 'url',
            settings: ['indexed' => true, 'maxLength' => 255],
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'directory',
            name: 'contact_email',
            type: 'email',
            settings: ['indexed' => true, 'maxLength' => 255],
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'directory',
            name: 'accent_color',
            type: 'color',
            settings: ['indexed' => true],
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'directory',
            name: 'palette',
            type: 'color',
            cardinality: 3,
            settings: ['indexed' => true],
        ));

        $registry->saveFieldInstance(new FieldInstanceDefinition('directory', 'brand', 'website', 'Website', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('directory', 'brand', 'contact_email', 'Contact Email', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('directory', 'brand', 'accent_color', 'Accent Color', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('directory', 'brand', 'palette', 'Palette'));

        $connection = $this->createConnection();
        $repository = new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
        );

        // Create entities (including uppercase hex colors that normalize to lowercase #rrggbb)
        $alpha = $repository->create(
            entityType: 'directory',
            bundle: 'brand',
            fields: [
                'website' => 'https://alpha.example.com',
                'contact_email' => 'hello@alpha.example.com',
                'accent_color' => '#FF00AA',
                'palette' => ['#112233', '#AABBCC'],
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'brand_alpha',
        );

        self::assertSame('#ff00aa', $alpha->fields['accent_color']);
        self::assertSame(['#112233', '#aabbcc'], $alpha->fields['palette']);

        $beta = $repository->create(
            entityType: 'directory',
            bundle: 'brand',
            fields: [
                'website' => 'https://beta.example.org/app',
                'contact_email' => 'team@beta.example.org',
                'accent_color' => '#00FF88',
                'palette' => ['#000000'],
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'brand_beta',
        );
        self::assertSame('#00ff88', $beta->fields['accent_color']);

        // Verify indexed values are persisted in value_string column (with normalized lowercase colors)
        $alphaIndexRows = $connection->query()
            ->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
            ->where('entity_id', '=', 'brand_alpha')
            ->orderBy('field_name', 'ASC')
            ->orderBy('delta', 'ASC')
            ->get();

        self::assertCount(5, $alphaIndexRows);
        $indexByKey = [];
        foreach ($alphaIndexRows as $row) {
            $fieldName = is_string($row['field_name'] ?? null) ? $row['field_name'] : '';
            $delta = self::requireRowInt($row['delta'] ?? null);
            $indexByKey[$fieldName . ':' . $delta] = $row['value_string'] ?? null;
        }
        self::assertSame([
            'accent_color:0' => '#ff00aa',
            'contact_email:0' => 'hello@alpha.example.com',
            'palette:0' => '#112233',
            'palette:1' => '#aabbcc',
            'website:0' => 'https://alpha.example.com',
        ], $indexByKey);

        // Exact filter on indexed email
        $byEmail = $repository->list(new EntityQuery(
            entityType: 'directory',
            bundle: 'brand',
            filters: ['contact_email' => 'team@beta.example.org'],
        ));
        self::assertSame(1, $byEmail->total);
        self::assertSame('brand_beta', $byEmail->items[0]->id);

        // Contains filter on indexed url
        $byUrl = $repository->list(new EntityQuery(
            entityType: 'directory',
            bundle: 'brand',
            filters: ['website' => ['contains' => 'alpha.example.com']],
        ));
        self::assertSame(1, $byUrl->total);
        self::assertSame('brand_alpha', $byUrl->items[0]->id);

        // Exact filter on normalized indexed color + multi-value color filter + sort
        $byColor = $repository->list(new EntityQuery(
            entityType: 'directory',
            bundle: 'brand',
            filters: ['accent_color' => '#ff00aa', 'palette' => '#aabbcc'],
        ));
        self::assertSame(1, $byColor->total);
        self::assertSame('brand_alpha', $byColor->items[0]->id);

        $sortedByColor = $repository->list(new EntityQuery(
            entityType: 'directory',
            bundle: 'brand',
            sort: [['field' => 'accent_color', 'direction' => 'asc']],
        ));
        self::assertSame(['brand_beta', 'brand_alpha'], array_map(static fn($r): string => $r->id, $sortedByColor->items));

        // Update updates index rows cleanly
        $repository->update(
            entityId: 'brand_alpha',
            fields: ['accent_color' => '#1234AB'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );
        $afterUpdate = $repository->list(new EntityQuery(
            entityType: 'directory',
            bundle: 'brand',
            filters: ['accent_color' => '#1234ab'],
        ));
        self::assertSame(1, $afterUpdate->total);
        self::assertSame('brand_alpha', $afterUpdate->items[0]->id);

        // Rebuild index preserves all 9 rows across both entities (5 for alpha + 4 for beta)
        $rebuiltCount = $repository->rebuildFieldIndex(entityType: 'directory');
        self::assertSame(9, $rebuiltCount);

        // Invalid values rejected on create
        try {
            $repository->create(
                entityType: 'directory',
                bundle: 'brand',
                fields: [
                    'website' => 'javascript:alert(1)',
                    'contact_email' => 'ok@example.com',
                    'accent_color' => '#00ff88',
                ],
                actorId: 'usr_1',
                actorType: ActorType::Human,
            );
            self::fail('Expected EntityException for javascript URL.');
        } catch (EntityException $e) {
            self::assertStringContainsString('website', $e->getMessage());
        }

        try {
            $repository->create(
                entityType: 'directory',
                bundle: 'brand',
                fields: [
                    'website' => 'https://example.com',
                    'contact_email' => "bad@example.com\n",
                    'accent_color' => '#00ff88',
                ],
                actorId: 'usr_1',
                actorType: ActorType::Human,
            );
            self::fail('Expected EntityException for newline email.');
        } catch (EntityException $e) {
            self::assertStringContainsString('contact_email', $e->getMessage());
        }

        try {
            $repository->create(
                entityType: 'directory',
                bundle: 'brand',
                fields: [
                    'website' => 'https://example.com',
                    'contact_email' => 'ok@example.com',
                    'accent_color' => '#fff',
                ],
                actorId: 'usr_1',
                actorType: ActorType::Human,
            );
            self::fail('Expected EntityException for 3-digit hex color.');
        } catch (EntityException $e) {
            self::assertStringContainsString('accent_color', $e->getMessage());
        }
    }

    /**
     * @return array{DatabaseEntityRepository, ConfigEntitySchemaRegistry, ConnectionInterface}
     */
    protected function createIndexedShowcaseRepository(
        bool $indexed,
        ?ClockInterface $clock = null,
        ?ConnectionInterface $connection = null,
        string $tablePrefix = 'phrame_',
    ): array {
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);

        $registry->saveEntityType(new EntityTypeDefinition('taxonomy_term', 'Taxonomy Term'));
        $registry->saveBundle(new BundleDefinition('taxonomy_term', 'category', 'Category'));
        $registry->saveFieldStorage(new FieldStorageDefinition('taxonomy_term', 'name', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('taxonomy_term', 'category', 'name', 'Name', required: true));

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));

        $idx = ['indexed' => $indexed];
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string', settings: $idx));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug', settings: $indexed ? ['indexed' => true, 'maxLength' => 255] : $idx));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'published_at', 'datetime', settings: $idx));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'views', 'integer', settings: $idx));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'rating', 'float', settings: $idx));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'featured', 'boolean', settings: $idx));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'category',
            type: 'entity_reference',
            cardinality: 1,
            settings: ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['category'], 'indexed' => $indexed],
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'tags', 'string', cardinality: -1, settings: $idx));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'summary', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'body', 'text', settings: $idx));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'meta', 'json', settings: $idx));

        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'slug', 'Slug', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'published_at', 'Published At'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'views', 'Views'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'rating', 'Rating'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'featured', 'Featured'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'category', 'Category'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'tags', 'Tags'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'summary', 'Summary'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'body', 'Body'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'meta', 'Meta'));

        $resolvedConnection = $connection ?? $this->createConnection();
        $repository = new DatabaseEntityRepository(
            connection: $resolvedConnection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            clock: $clock,
            entitiesTable: $tablePrefix . 'entities',
            revisionsTable: $tablePrefix . 'entity_revisions',
            referencesTable: $tablePrefix . 'entity_references',
            fieldIndexTable: $tablePrefix . 'entity_field_index',
            uniqueValuesTable: $tablePrefix . 'entity_unique_values',
        );

        return [$repository, $registry, $resolvedConnection];
    }

    /**
     * @return array{DatabaseEntityRepository, ConfigEntitySchemaRegistry, ConnectionInterface}
     */
    private function createArticleRepository(?ClockInterface $clock = null): array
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

        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'status_note', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'published_at', 'datetime'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'views', 'integer'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'featured', 'boolean'));

        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'slug', 'Slug', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'status_note', 'Status Note', defaultValue: 'Pending review'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'published_at', 'Published At'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'views', 'Views'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'featured', 'Featured'));

        $connection = $this->createConnection();
        $repository = new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            clock: $clock,
        );

        return [$repository, $registry, $connection];
    }

    public function testPerBundleUniqueConstraintsEnforcedAcrossWorkflowStatesUpdatesDeletesAndFieldTypes(): void
    {
        [$repository, $registry, $connection] = $this->createUniqueShowcaseRepository();

        // Seed taxonomy topics for unique entity_reference testing.
        $topic1 = $repository->create('taxonomy_term', 'topic', ['name' => 'PHP'], 'usr_1', ActorType::Human, id: 'top_1');
        $topic2 = $repository->create('taxonomy_term', 'topic', ['name' => 'CMS'], 'usr_1', ActorType::Human, id: 'top_2');

        // 1. Create first article in draft state with unique slug, sku_number (int), external_id (optional string), and primary_topic (entity_reference).
        $art1 = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: [
                'title' => 'Alpha',
                'slug' => 'alpha-slug',
                'sku_number' => 101,
                'external_id' => 'ext-1',
                'primary_topic' => $topic1->id,
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            state: WorkflowState::Draft,
            id: 'art_1',
        );

        self::assertSame('art_1', $repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'alpha-slug'));
        self::assertSame('art_1', $repository->findEntityIdByUniqueValue('content', 'article', 'sku_number', 101));
        self::assertNull($repository->findEntityIdByUniqueValue('content', 'article', 'sku_number', '101'));
        self::assertNull($repository->findEntityIdByUniqueValue('content', 'article', 'slug', null));
        self::assertNull($repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'unused-slug'));

        // 2. Duplicate slug fails in ALL workflow states: draft, in_review, published, archived.
        $statesToTest = [
            WorkflowState::Draft,
            WorkflowState::InReview,
            WorkflowState::Published,
            WorkflowState::Archived,
        ];
        foreach ($statesToTest as $index => $expectedState) {
            if ($index > 0) {
                $repository->transition($art1->id, $expectedState, 'usr_1', ActorType::Human);
            }

            try {
                $repository->create(
                    entityType: 'content',
                    bundle: 'article',
                    fields: ['title' => 'Dup', 'slug' => 'alpha-slug'],
                    actorId: 'usr_1',
                    actorType: ActorType::Human,
                );
                self::fail(sprintf('Expected ValidationException for duplicate slug while existing entity is "%s".', $expectedState->value));
            } catch (ValidationException $e) {
                self::assertCount(1, $e->errors());
                self::assertSame('/slug', $e->errors()[0]->path);
                self::assertSame('unique', $e->errors()[0]->keyword);
                self::assertStringContainsString('content.article', $e->errors()[0]->message);
            }
        }

        // Transition art_1 back to draft for subsequent checks.
        $repository->transition($art1->id, WorkflowState::Draft, 'usr_1', ActorType::Human);

        // 3. Unique integer & entity_reference collisions fail with exact JSON pointers, and multiple collisions report all paths.
        try {
            $repository->create(
                entityType: 'content',
                bundle: 'article',
                fields: [
                    'title' => 'Multi Collision',
                    'slug' => 'beta-slug',
                    'sku_number' => 101,
                    'primary_topic' => $topic1->id,
                ],
                actorId: 'usr_1',
                actorType: ActorType::Human,
            );
            self::fail('Expected ValidationException for colliding sku_number and primary_topic.');
        } catch (ValidationException $e) {
            $paths = array_map(static fn($err): string => $err->path, $e->errors());
            $keywords = array_map(static fn($err): ?string => $err->keyword, $e->errors());
            self::assertContains('/sku_number', $paths);
            self::assertContains('/primary_topic', $paths);
            self::assertSame(['unique', 'unique'], $keywords);
        }

        // 4. Same slug, integer, and entity_reference in a DIFFERENT bundle (content.page) succeeds.
        $page1 = $repository->create(
            entityType: 'content',
            bundle: 'page',
            fields: [
                'title' => 'Page Alpha',
                'slug' => 'alpha-slug',
                'sku_number' => 101,
                'primary_topic' => $topic1->id,
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'page_1',
        );
        self::assertSame('page_1', $repository->findEntityIdByUniqueValue('content', 'page', 'slug', 'alpha-slug'));
        self::assertSame('art_1', $repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'alpha-slug'));

        // 5. Optional unique fields omitted on multiple entities succeed (multiple nulls allowed).
        $art2 = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: ['title' => 'Beta', 'slug' => 'beta-slug', 'sku_number' => 202, 'primary_topic' => $topic2->id],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'art_2',
        );
        $art3 = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: ['title' => 'Gamma', 'slug' => 'gamma-slug'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'art_3',
        );
        self::assertArrayNotHasKey('external_id', $art2->fields);
        self::assertArrayNotHasKey('external_id', $art3->fields);
        self::assertArrayNotHasKey('sku_number', $art3->fields);

        // 6. Long string (> 300 chars) hashes safely into 64-char value_hash and enforces uniqueness.
        $longValue = str_repeat('a', 320);
        $repository->update($art2->id, ['external_id' => $longValue], 'usr_1', ActorType::Human);
        try {
            $repository->update($art3->id, ['external_id' => $longValue], 'usr_1', ActorType::Human);
            self::fail('Expected ValidationException for duplicate long unique string.');
        } catch (ValidationException $e) {
            self::assertSame('/external_id', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }

        // 7. Updating an entity keeping its own slug succeeds; updating to another entity's slug fails.
        $selfUpdated = $repository->update(
            entityId: $art1->id,
            fields: ['title' => 'Alpha Updated', 'slug' => 'alpha-slug'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );
        self::assertSame('Alpha Updated', $selfUpdated->fields['title']);
        self::assertSame('alpha-slug', $selfUpdated->fields['slug']);

        try {
            $repository->update(
                entityId: $art1->id,
                fields: ['slug' => 'beta-slug'],
                actorId: 'usr_1',
                actorType: ActorType::Human,
            );
            self::fail('Expected ValidationException when updating slug to another entity value.');
        } catch (ValidationException $e) {
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        // Failed update did not mutate art_1.
        self::assertSame('alpha-slug', $repository->findById($art1->id)?->fields['slug'] ?? null);

        // 8. Updating slug to a new value frees the old slug for another entity; clearing optional unique field to null frees its value too.
        $repository->update(
            entityId: $art1->id,
            fields: ['slug' => 'alpha-renamed', 'external_id' => null],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );
        self::assertNull($repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'alpha-slug'));
        self::assertNull($repository->findEntityIdByUniqueValue('content', 'article', 'external_id', 'ext-1'));
        self::assertSame('art_1', $repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'alpha-renamed'));

        $art4 = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: ['title' => 'Reused', 'slug' => 'alpha-slug', 'external_id' => 'ext-1'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'art_4',
        );
        self::assertSame('art_4', $repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'alpha-slug'));
        self::assertSame('art_4', $repository->findEntityIdByUniqueValue('content', 'article', 'external_id', 'ext-1'));

        // Clearing external_id to null on a second entity also succeeds (multiple nulls after clearing).
        $repository->update($art2->id, ['external_id' => null], 'usr_1', ActorType::Human);
        $reloadedArt2 = $repository->findById($art2->id);
        self::assertNotNull($reloadedArt2);
        self::assertArrayNotHasKey('external_id', $reloadedArt2->fields);

        // 9. Deleting an entity explicitly removes its unique index rows and frees its slug for reuse.
        $repository->delete($art4->id);
        self::assertSame(
            0,
            $connection->query()
                ->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_id', '=', $art4->id)
                ->count(),
        );
        self::assertNull($repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'alpha-slug'));

        $art5 = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: ['title' => 'After Delete', 'slug' => 'alpha-slug'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'art_5',
        );
        self::assertSame('art_5', $repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'alpha-slug'));

        // Page's unique row remained intact throughout.
        self::assertSame($page1->id, $repository->findEntityIdByUniqueValue('content', 'page', 'slug', 'alpha-slug'));
    }

    public function testDryRunCreateAndUpdateEnforceUniquenessWithoutMutatingStorage(): void
    {
        [$repository, $registry, $connection] = $this->createUniqueShowcaseRepository();

        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $compiler = new BundleSchemaCompiler($registry, $fieldTypes);
        $validator = new JsonSchemaValidator();
        $previewer = new EntityFieldPreviewer($registry, $fieldTypes, $compiler, $validator, $repository);
        $policyEnforcer = new class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {}
        };
        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'usr_dry';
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

        $createOp = new EntityCreateOperation($repository, $registry, $policyEnforcer, $previewer);
        $updateOp = new EntityUpdateOperation($repository, $policyEnforcer, $previewer, schemaRegistry: $registry);

        // 1. Dry-run create with unused slug succeeds without writing entity or unique rows.
        $dryOk = $createOp->execute(
            ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'art_1', 'fields' => ['title' => 'First', 'slug' => 'unique-dry']],
            new ExecutionContext($actor, 'd-1', dryRun: true),
        );
        self::assertTrue($dryOk->dryRun);
        self::assertNull($repository->findById('art_1'));
        self::assertSame(0, $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)->count());

        // 2. Live create with same slug now succeeds.
        $createOp->execute(
            ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'art_1', 'fields' => ['title' => 'First', 'slug' => 'unique-dry']],
            new ExecutionContext($actor, 'd-2'),
        );
        $createOp->execute(
            ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'art_2', 'fields' => ['title' => 'Second', 'slug' => 'other-dry']],
            new ExecutionContext($actor, 'd-3'),
        );

        // 3. Dry-run create with duplicate slug throws ValidationException on /slug without mutating storage.
        try {
            $createOp->execute(
                ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'art_3', 'fields' => ['title' => 'Dup', 'slug' => 'unique-dry']],
                new ExecutionContext($actor, 'd-4', dryRun: true),
            );
            self::fail('Expected ValidationException on dry-run duplicate create.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->errors());
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        self::assertNull($repository->findById('art_3'));

        // 4. Dry-run update keeping own slug succeeds.
        $drySelf = $updateOp->execute(
            ['id' => 'art_1', 'fields' => ['title' => 'First Edited', 'slug' => 'unique-dry']],
            new ExecutionContext($actor, 'd-5', dryRun: true),
        );
        self::assertTrue($drySelf->dryRun);

        // 5. Dry-run update colliding with another entity's slug throws ValidationException on /slug without mutating storage.
        try {
            $updateOp->execute(
                ['id' => 'art_2', 'fields' => ['slug' => 'unique-dry']],
                new ExecutionContext($actor, 'd-6', dryRun: true),
            );
            self::fail('Expected ValidationException on dry-run duplicate update.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->errors());
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        self::assertSame('other-dry', $repository->findById('art_2')?->fields['slug'] ?? null);
    }

    public function testUniqueConstraintRaceConditionDatabaseViolationTranslatesToValidationExceptionAndRollsBack(): void
    {
        $innerConnection = $this->createConnection();

        // Decorator that simulates a concurrent transaction inserting a competing row into
        // phrame_entity_unique_values AFTER our pre-check passes and right before our INSERT.
        $raceConnection = new class ($innerConnection) implements ConnectionInterface {
            /** @var array<string, mixed>|null */
            public ?array $pendingRaceRow = null;

            public function __construct(private readonly ConnectionInterface $inner) {}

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
                $innerQb = $this->inner->query();

                return new class ($innerQb, $this->pendingRaceRow) implements QueryBuilderInterface {
                    private ?string $currentTable = null;

                    /**
                     * @param array<string, mixed>|null $pendingRaceRow
                     */
                    public function __construct(
                        private readonly QueryBuilderInterface $inner,
                        private ?array &$pendingRaceRow,
                    ) {}

                    public function table(string $table): self
                    {
                        $this->currentTable = $table;
                        $this->inner->table($table);

                        return $this;
                    }

                    public function select(string ...$columns): self
                    {
                        $this->inner->select(...$columns);

                        return $this;
                    }

                    public function where(string $column, string $operator, mixed $value = null): self
                    {
                        $this->inner->where($column, $operator, $value);

                        return $this;
                    }

                    public function andWhere(string $column, string $operator, mixed $value = null): self
                    {
                        $this->inner->andWhere($column, $operator, $value);

                        return $this;
                    }

                    public function orWhere(string $column, string $operator, mixed $value = null): self
                    {
                        $this->inner->orWhere($column, $operator, $value);

                        return $this;
                    }

                    public function orderBy(string $column, string $direction = 'ASC'): self
                    {
                        $this->inner->orderBy($column, $direction);

                        return $this;
                    }

                    public function limit(?int $limit): self
                    {
                        $this->inner->limit($limit);

                        return $this;
                    }

                    public function offset(?int $offset): self
                    {
                        $this->inner->offset($offset);

                        return $this;
                    }

                    public function get(): array
                    {
                        return $this->inner->get();
                    }

                    public function first(): ?array
                    {
                        return $this->inner->first();
                    }

                    public function count(): int
                    {
                        return $this->inner->count();
                    }

                    public function insert(array $values): int
                    {
                        if (
                            $this->currentTable === EntitySchemaInstaller::UNIQUE_VALUES_TABLE
                            && $this->pendingRaceRow !== null
                        ) {
                            $raceRow = $this->pendingRaceRow;
                            $this->pendingRaceRow = null;
                            $this->inner->insert($raceRow);
                        }

                        return $this->inner->insert($values);
                    }

                    public function update(array $values): int
                    {
                        return $this->inner->update($values);
                    }

                    public function delete(): int
                    {
                        return $this->inner->delete();
                    }
                };
            }

            public function schema(): SchemaBuilderInterface
            {
                return $this->inner->schema();
            }
        };

        [$repository] = $this->createUniqueShowcaseRepository(connection: $raceConnection);

        // Seed a winner entity that exists in phrame_entities (so FK holds on DBs enforcing FKs).
        $winner = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: ['title' => 'Winner', 'slug' => 'winner-initial'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'art_winner',
        );

        // 1. Race during create(): simulate concurrent insert of 'raced-slug' into phrame_entity_unique_values
        // right before art_loser inserts its unique row -> real DB UniqueConstraintViolationException!
        $raceConnection->pendingRaceRow = [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'slug',
            'value_hash' => hash('sha256', '"raced-slug"'),
            'entity_id' => $winner->id,
        ];

        try {
            $repository->create(
                entityType: 'content',
                bundle: 'article',
                fields: ['title' => 'Loser', 'slug' => 'raced-slug'],
                actorId: 'usr_1',
                actorType: ActorType::Human,
                id: 'art_loser',
            );
            self::fail('Expected ValidationException when DB unique constraint is violated during create().');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->errors());
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
            self::assertStringContainsString('content.article', $e->errors()[0]->message);
        }

        // Transaction rolled back cleanly: art_loser was NOT persisted in entities or revisions!
        self::assertNull($repository->findById('art_loser'));
        self::assertSame(
            0,
            $innerConnection->query()
                ->table(EntitySchemaInstaller::REVISIONS_TABLE)
                ->where('entity_id', '=', 'art_loser')
                ->count(),
        );

        // 2. Race during update(): simulate concurrent insert of 'raced-update-slug' right before update inserts its unique row.
        $target = $repository->create(
            entityType: 'content',
            bundle: 'article',
            fields: ['title' => 'Target', 'slug' => 'target-original'],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'art_target',
        );

        $raceConnection->pendingRaceRow = [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'slug',
            'value_hash' => hash('sha256', '"raced-update-slug"'),
            'entity_id' => $winner->id,
        ];

        try {
            $repository->update(
                entityId: $target->id,
                fields: ['slug' => 'raced-update-slug'],
                actorId: 'usr_1',
                actorType: ActorType::Human,
            );
            self::fail('Expected ValidationException when DB unique constraint is violated during update().');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->errors());
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }

        // Transaction rolled back cleanly: art_target still owns 'target-original' in both entities and unique table!
        self::assertSame('target-original', $repository->findById($target->id)?->fields['slug'] ?? null);
        self::assertSame($target->id, $repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'target-original'));
    }

    /**
     * @return array{DatabaseEntityRepository, ConfigEntitySchemaRegistry, ConnectionInterface}
     */
    private function createUniqueShowcaseRepository(?ConnectionInterface $connection = null): array
    {
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);

        $registry->saveEntityType(new EntityTypeDefinition('taxonomy_term', 'Taxonomy Term'));
        $registry->saveBundle(new BundleDefinition('taxonomy_term', 'topic', 'Topic'));
        $registry->saveFieldStorage(new FieldStorageDefinition('taxonomy_term', 'name', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('taxonomy_term', 'topic', 'name', 'Name', required: true));

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));
        $registry->saveBundle(new BundleDefinition('content', 'page', 'Page'));

        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'sku_number', 'integer'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'external_id', 'string', settings: ['maxLength' => 500]));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'primary_topic',
            type: 'entity_reference',
            cardinality: 1,
            settings: ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['topic']],
        ));

        foreach (['article', 'page'] as $bundle) {
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', $bundle, 'title', 'Title', required: true));
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', $bundle, 'slug', 'Slug', required: true, constraints: ['unique' => true]));
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', $bundle, 'sku_number', 'SKU Number', constraints: ['unique' => true]));
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', $bundle, 'external_id', 'External ID', constraints: ['unique' => true]));
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', $bundle, 'primary_topic', 'Primary Topic', constraints: ['unique' => true]));
        }

        $resolvedConnection = $connection ?? $this->createConnection();
        $repository = new DatabaseEntityRepository(
            connection: $resolvedConnection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
        );

        return [$repository, $registry, $resolvedConnection];
    }

    private function createEmptyBundleRegistry(): ConfigEntitySchemaRegistry
    {
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $registry = new ConfigEntitySchemaRegistry($configManager, FieldTypeRegistry::withBuiltInTypes());
        $registry->saveEntityType(new EntityTypeDefinition('note', 'Note'));
        $registry->saveBundle(new BundleDefinition('note', 'blank', 'Blank'));

        return $registry;
    }

    private static function requireRowInt(mixed $value): int
    {
        self::assertTrue(is_int($value) || (is_string($value) && ctype_digit($value)), 'Expected integer database column value.');

        return (int) $value;
    }

    public function testIndexedStringMappedFieldsHandle255CharAndReject256CharWithoutSqlState22001(): void
    {
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);

        $registry->saveEntityType(new EntityTypeDefinition('directory', 'Directory'));
        $registry->saveBundle(new BundleDefinition('directory', 'entry', 'Entry'));

        // Indexed fields bounded <= 255 (string/slug default to 255 and email defaults to 254; url requires explicit maxLength).
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'title', 'string', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'slug', 'slug', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'website', 'url', settings: ['indexed' => true, 'maxLength' => 255]));
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'contact_email', 'email', settings: ['indexed' => true]));

        // Unindexed counterparts allow > 255 characters without touching the VARCHAR(255) field index.
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'long_note', 'string', settings: ['maxLength' => 500]));
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'long_slug', 'slug', settings: ['maxLength' => 500]));
        $registry->saveFieldStorage(new FieldStorageDefinition('directory', 'long_url', 'url'));

        foreach (['title', 'slug', 'website', 'contact_email', 'long_note', 'long_slug', 'long_url'] as $fieldName) {
            $registry->saveFieldInstance(new FieldInstanceDefinition('directory', 'entry', $fieldName, ucfirst($fieldName)));
        }

        $connection = $this->createConnection();
        $repository = new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
        );
        $fieldIndex = new DatabaseEntityFieldIndex(
            connection: $connection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
        );

        // Exact 255-character values (including multibyte UTF-8 on string) and max valid 254-char RFC 5321 email.
        $str255 = str_repeat('é', 255);
        $slug255 = str_repeat('a', 255);
        $url255 = 'https://example.com/' . str_repeat('p', 235);
        $email254 = str_repeat('a', 64) . '@' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 63) . '.com';

        self::assertSame(255, mb_strlen($str255, 'UTF-8'));
        self::assertSame(255, strlen($slug255));
        self::assertSame(255, strlen($url255));
        self::assertSame(254, strlen($email254));

        // 256-character values for unindexed fields.
        $str256 = str_repeat('x', 256);
        $slug256 = str_repeat('z', 256);
        $url256 = 'https://example.com/' . str_repeat('q', 236);
        $email255 = str_repeat('a', 60) . '@' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 60) . '.' . str_repeat('e', 7) . '.com';
        $email256 = str_repeat('a', 60) . '@' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 60) . '.' . str_repeat('e', 8) . '.com';

        self::assertSame(256, strlen($str256));
        self::assertSame(256, strlen($slug256));
        self::assertSame(256, strlen($url256));
        self::assertSame(255, strlen($email255));
        self::assertSame(256, strlen($email256));

        // 1. Create with exact max-length indexed values + 256-char unindexed values succeeds cleanly.
        $created = $repository->create(
            entityType: 'directory',
            bundle: 'entry',
            fields: [
                'title' => $str255,
                'slug' => $slug255,
                'website' => $url255,
                'contact_email' => $email254,
                'long_note' => $str256,
                'long_slug' => $slug256,
                'long_url' => $url256,
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
            id: 'entry_255',
        );
        self::assertSame($str255, $created->fields['title']);
        self::assertSame($slug255, $created->fields['slug']);
        self::assertSame($url255, $created->fields['website']);
        self::assertSame($email254, $created->fields['contact_email']);

        // 2. Indexed queries match exact 255-char values.
        $found = $repository->list(new EntityQuery(
            entityType: 'directory',
            bundle: 'entry',
            filters: [
                'title' => $str255,
                'slug' => $slug255,
                'website' => $url255,
                'contact_email' => $email254,
            ],
        ));
        self::assertSame(1, $found->total);
        self::assertSame('entry_255', $found->items[0]->id);

        // 3. Update with alternate 255-char indexed values succeeds cleanly.
        $str255Updated = str_repeat('ü', 255);
        $slug255Updated = str_repeat('b', 255);
        $url255Updated = 'https://example.org/' . str_repeat('r', 235);
        $updated = $repository->update(
            entityId: 'entry_255',
            fields: [
                'title' => $str255Updated,
                'slug' => $slug255Updated,
                'website' => $url255Updated,
                'contact_email' => $email254,
            ],
            actorId: 'usr_1',
            actorType: ActorType::Human,
        );
        self::assertSame($str255Updated, $updated->fields['title']);

        // 4. rebuild() succeeds with zero SQLSTATE[22001] errors and preserves 4 indexed entries.
        self::assertSame(4, $fieldIndex->rebuild('directory'));

        // 5. 256-char values (and 255/256-char emails) are rejected cleanly with ValidationException on create AND update.
        $invalidPayloads = [
            'title' => $str256,
            'slug' => $slug256,
            'website' => $url256,
            'contact_email_255' => $email255,
            'contact_email_256' => $email256,
        ];
        foreach ($invalidPayloads as $case => $badValue) {
            $field = str_starts_with($case, 'contact_email') ? 'contact_email' : $case;

            $createRejected = false;
            try {
                $repository->create(
                    entityType: 'directory',
                    bundle: 'entry',
                    fields: [$field => $badValue],
                    actorId: 'usr_1',
                    actorType: ActorType::Human,
                );
            } catch (EntityException $e) {
                $createRejected = true;
                self::assertStringContainsString('validation failed', $e->getMessage());
                self::assertStringNotContainsString('SQLSTATE', $e->getMessage());
            }
            self::assertTrue($createRejected, sprintf('Expected validation EntityException on create for %s.', $case));

            $updateRejected = false;
            try {
                $repository->update(
                    entityId: 'entry_255',
                    fields: [$field => $badValue],
                    actorId: 'usr_1',
                    actorType: ActorType::Human,
                );
            } catch (EntityException $e) {
                $updateRejected = true;
                self::assertStringContainsString('validation failed', $e->getMessage());
                self::assertStringNotContainsString('SQLSTATE', $e->getMessage());
            }
            self::assertTrue($updateRejected, sprintf('Expected validation EntityException on update for %s.', $case));
        }

        // 6. Defense-in-depth: DatabaseEntityFieldIndex rejects >255-char values with EntityException even if schema registry was bypassed.
        $unvalidatedRegistry = new InMemoryEntitySchemaRegistry();
        $unvalidatedRegistry->saveEntityType(new EntityTypeDefinition('directory', 'Directory'));
        $unvalidatedRegistry->saveBundle(new BundleDefinition('directory', 'entry', 'Entry'));
        $unvalidatedRegistry->saveFieldStorage(new FieldStorageDefinition('directory', 'title', 'string', settings: ['indexed' => true, 'maxLength' => 500]));
        $unvalidatedRegistry->saveFieldInstance(new FieldInstanceDefinition('directory', 'entry', 'title', 'Title'));
        $bypassIndex = new DatabaseEntityFieldIndex(
            connection: $connection,
            schemaRegistry: $unvalidatedRegistry,
            fieldTypeRegistry: $fieldTypes,
        );

        try {
            $bypassIndex->indexEntity('entry_255', 'directory', 'entry', ['title' => $str256]);
            self::fail('Expected EntityException from DatabaseEntityFieldIndex for 256-char indexed value.');
        } catch (EntityException $e) {
            self::assertStringContainsString('255', $e->getMessage());
            self::assertStringContainsString('256', $e->getMessage());
        }
    }

    public function testDatetimeIndexedAndFallbackParityAcrossFractionalSecondsAndOffsets(): void
    {
        $setupRepo = function (bool $indexed, string $prefix): array {
            $configManager = new ConfigManager(
                storage: new InMemoryConfigStorage(),
                snapshotStore: new InMemorySnapshotStore(),
                schemaValidator: new JsonSchemaValidator(),
                schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
            );
            $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
            $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);

            $registry->saveEntityType(new EntityTypeDefinition('event', 'Event'));
            $registry->saveBundle(new BundleDefinition('event', 'log', 'Log'));
            $registry->saveFieldStorage(new FieldStorageDefinition('event', 'occurred_at', 'datetime', settings: ['indexed' => $indexed]));
            $registry->saveFieldStorage(new FieldStorageDefinition('event', 'milestones', 'datetime', cardinality: -1, settings: ['indexed' => $indexed]));
            $registry->saveFieldInstance(new FieldInstanceDefinition('event', 'log', 'occurred_at', 'Occurred At'));
            $registry->saveFieldInstance(new FieldInstanceDefinition('event', 'log', 'milestones', 'Milestones'));

            $connection = $this->createConnection();
            $entitiesTable = $prefix . 'entities';
            $revisionsTable = $prefix . 'revisions';
            $referencesTable = $prefix . 'references';
            $fieldIndexTable = $prefix . 'field_index';
            $uniqueTable = $prefix . 'unique_values';

            $repository = new DatabaseEntityRepository(
                connection: $connection,
                schemaRegistry: $registry,
                fieldTypeRegistry: $fieldTypes,
                entitiesTable: $entitiesTable,
                revisionsTable: $revisionsTable,
                referencesTable: $referencesTable,
                fieldIndexTable: $fieldIndexTable,
                uniqueValuesTable: $uniqueTable,
            );
            $fieldIndex = new DatabaseEntityFieldIndex(
                connection: $connection,
                schemaRegistry: $registry,
                fieldTypeRegistry: $fieldTypes,
                entitiesTable: $entitiesTable,
                revisionsTable: $revisionsTable,
                referencesTable: $referencesTable,
                fieldIndexTable: $fieldIndexTable,
            );

            $fixtures = [
                ['id' => 'dt_frac_5', 'occurred_at' => '2026-01-01T12:00:00.5Z', 'milestones' => ['2026-01-01T12:00:00.500Z']],
                ['id' => 'dt_whole', 'occurred_at' => '2026-01-01T12:00:00Z', 'milestones' => ['2026-01-01T12:00:00Z', '2026-01-02T00:00:00Z']],
                ['id' => 'dt_frac_12', 'occurred_at' => '2026-01-01T12:00:00.12Z', 'milestones' => []],
                ['id' => 'dt_null', 'occurred_at' => null, 'milestones' => []],
                ['id' => 'dt_offset', 'occurred_at' => '2026-01-01T14:00:00.250+02:00', 'milestones' => ['2026-01-01T14:00:00.25+02:00']],
                ['id' => 'dt_frac_1', 'occurred_at' => '2026-01-01T12:00:00.1Z', 'milestones' => ['2026-01-01T12:00:00.1Z']],
            ];

            foreach ($fixtures as $fixture) {
                $fields = ['milestones' => $fixture['milestones']];
                if ($fixture['occurred_at'] !== null) {
                    $fields['occurred_at'] = $fixture['occurred_at'];
                }

                $repository->create(
                    entityType: 'event',
                    bundle: 'log',
                    fields: $fields,
                    actorId: 'usr_1',
                    actorType: ActorType::Human,
                    id: $fixture['id'],
                );
            }

            return [$repository, $fieldIndex];
        };

        /** @var DatabaseEntityRepository $indexedRepo */
        /** @var DatabaseEntityFieldIndex $fieldIndex */
        [$indexedRepo, $fieldIndex] = $setupRepo(true, 'dt_idx_');
        /** @var DatabaseEntityRepository $plainRepo */
        [$plainRepo] = $setupRepo(false, 'dt_plain_');

        // Public serialized RFC 3339 format remains unchanged (trimmed fractional zeros).
        self::assertSame('2026-01-01T12:00:00Z', $indexedRepo->findById('dt_whole')?->fields['occurred_at']);
        self::assertSame('2026-01-01T12:00:00.1Z', $indexedRepo->findById('dt_frac_1')?->fields['occurred_at']);
        self::assertSame('2026-01-01T12:00:00.25Z', $indexedRepo->findById('dt_offset')?->fields['occurred_at']);

        $queries = [
            'sort asc chronological' => [
                new EntityQuery('event', 'log', sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_null', 'dt_whole', 'dt_frac_1', 'dt_frac_12', 'dt_offset', 'dt_frac_5'],
            ],
            'sort desc chronological' => [
                new EntityQuery('event', 'log', sort: [['field' => 'occurred_at', 'direction' => 'desc']]),
                ['dt_frac_5', 'dt_offset', 'dt_frac_12', 'dt_frac_1', 'dt_whole', 'dt_null'],
            ],
            'eq with +02:00 offset' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['eq' => '2026-01-01T14:00:00+02:00']]),
                ['dt_whole'],
            ],
            'eq shorthand with lowercase t/z and trailing zeros' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => '2026-01-01t12:00:00.500z']),
                ['dt_frac_5'],
            ],
            'neq with +02:00 offset' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['neq' => '2026-01-01T14:00:00+02:00']], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_null', 'dt_frac_1', 'dt_frac_12', 'dt_offset', 'dt_frac_5'],
            ],
            'lt fractional .12Z' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['lt' => '2026-01-01T12:00:00.12Z']], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_whole', 'dt_frac_1'],
            ],
            'lte with +02:00 offset and trailing zero' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['lte' => '2026-01-01T14:00:00.120+02:00']], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_whole', 'dt_frac_1', 'dt_frac_12'],
            ],
            'gt whole second Z' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['gt' => '2026-01-01T12:00:00Z']], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_frac_1', 'dt_frac_12', 'dt_offset', 'dt_frac_5'],
            ],
            'gte lowercase t/z with full microseconds' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['gte' => '2026-01-01t12:00:00.250000z']], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_offset', 'dt_frac_5'],
            ],
            'closed range across mixed formats' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['gte' => '2026-01-01T12:00:00.1Z', 'lte' => '2026-01-01T14:00:00.25+02:00']], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_frac_1', 'dt_frac_12', 'dt_offset'],
            ],
            'in with offset, lowercase, and trailing zeros' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['in' => ['2026-01-01T14:00:00+02:00', '2026-01-01t12:00:00.50z', '2026-01-01T12:00:00.100Z']]], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_whole', 'dt_frac_1', 'dt_frac_5'],
            ],
            'shorthand list with null and offset' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['2026-01-01T14:00:00+02:00', null]], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_null', 'dt_whole'],
            ],
            'invalid datetime eq returns empty' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['eq' => 'not-a-date']]),
                [],
            ],
            'invalid datetime neq returns all' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['neq' => 'not-a-date']], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_null', 'dt_whole', 'dt_frac_1', 'dt_frac_12', 'dt_offset', 'dt_frac_5'],
            ],
            'contains evaluates against public RFC 3339 format' => [
                new EntityQuery('event', 'log', filters: ['occurred_at' => ['contains' => '2026-01-01T12:00:00Z']]),
                ['dt_whole'],
            ],
            'multi-value datetime eq with +02:00 offset' => [
                new EntityQuery('event', 'log', filters: ['milestones' => '2026-01-01T14:00:00+02:00']),
                ['dt_whole'],
            ],
            'multi-value datetime in with lowercase t/z' => [
                new EntityQuery('event', 'log', filters: ['milestones' => ['in' => ['2026-01-01t12:00:00.250z', '2026-01-01t12:00:00.5z']]], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_offset', 'dt_frac_5'],
            ],
            'multi-value datetime exact list eq with +02:00 offset' => [
                new EntityQuery('event', 'log', filters: ['milestones' => ['eq' => ['2026-01-01T14:00:00+02:00', '2026-01-02T00:00:00Z']]]),
                ['dt_whole'],
            ],
            'multi-value datetime exact list neq with lowercase t/z' => [
                new EntityQuery('event', 'log', filters: ['milestones' => ['neq' => ['2026-01-01t12:00:00z', '2026-01-02t00:00:00z']]], sort: [['field' => 'occurred_at', 'direction' => 'asc']]),
                ['dt_null', 'dt_frac_1', 'dt_frac_12', 'dt_offset', 'dt_frac_5'],
            ],
        ];

        $assertParity = static function () use ($queries, $indexedRepo, $plainRepo): void {
            foreach ($queries as $label => [$query, $expectedIds]) {
                $indexedPage = $indexedRepo->list($query);
                $plainPage = $plainRepo->list($query);

                $indexedIds = array_map(static fn($r): string => $r->id, $indexedPage->items);
                $plainIds = array_map(static fn($r): string => $r->id, $plainPage->items);

                self::assertSame($expectedIds, $indexedIds, sprintf('Indexed mismatch for "%s".', $label));
                self::assertSame($expectedIds, $plainIds, sprintf('PHP fallback mismatch for "%s".', $label));
                self::assertSame($plainPage->total, $indexedPage->total, sprintf('Total mismatch for "%s".', $label));
            }
        };

        $assertParity();

        // Rebuilding the index produces fixed-width UTC microseconds and preserves exact parity.
        self::assertSame(10, $fieldIndex->rebuild('event'));
        $assertParity();
    }

    public function testInvalidFilterOperatorsAndOperandsThrowOnEmptyBundleAndShortCircuitedQueries(): void
    {
        $setupRepo = function (bool $indexed, string $prefix): DatabaseEntityRepository {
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
            $registry->saveFieldStorage(new FieldStorageDefinition(
                'content',
                'title',
                'string',
                settings: ['maxLength' => 120, 'indexed' => $indexed],
            ));
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'summary', 'text'));
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title'));
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'summary', 'Summary'));

            return new DatabaseEntityRepository(
                connection: $this->createConnection(),
                schemaRegistry: $registry,
                fieldTypeRegistry: $fieldTypes,
                entitiesTable: $prefix . 'entities',
                revisionsTable: $prefix . 'revisions',
                referencesTable: $prefix . 'references',
                fieldIndexTable: $prefix . 'field_index',
                uniqueValuesTable: $prefix . 'unique_values',
            );
        };

        $indexedRepo = $setupRepo(true, 'empty_idx_');
        $plainRepo = $setupRepo(false, 'empty_plain_');

        $invalidCases = [
            'unsupported operator on dynamic field' => [
                ['title' => ['bogus' => 'hello']],
                'Unsupported filter operator "bogus" on field "title".',
            ],
            'unsupported operator on base column' => [
                ['state' => ['regex' => '^published$']],
                'Unsupported filter operator "regex" on field "state".',
            ],
            'non-array in operand' => [
                ['title' => ['in' => 'not-an-array']],
                'Filter operator "in" on field "title" requires an array.',
            ],
            'non-string contains operand' => [
                ['title' => ['contains' => 123]],
                'Filter operator "contains" on field "title" requires a string operand, got int.',
            ],
            'invalid second filter after unindexed fallback trigger' => [
                ['summary' => 'no-match', 'title' => ['bogus' => 'x']],
                'Unsupported filter operator "bogus" on field "title".',
            ],
        ];

        // 1. Empty bundle (0 rows): BOTH SQL pushdown and PHP fallback reject invalid filters identically.
        foreach (['indexed' => $indexedRepo, 'plain' => $plainRepo] as $mode => $repo) {
            foreach ($invalidCases as $label => [$filters, $expectedMessage]) {
                try {
                    $repo->list(new EntityQuery('content', 'article', filters: $filters));
                    self::fail(sprintf('[%s/empty] Expected EntityException for "%s".', $mode, $label));
                } catch (EntityException $e) {
                    self::assertSame($expectedMessage, $e->getMessage(), sprintf('[%s/empty] Wrong message for "%s".', $mode, $label));
                }
            }
        }

        // 2. Non-empty bundle where first filter matches 0 rows (short-circuit): invalid second filter STILL throws.
        foreach (['indexed' => $indexedRepo, 'plain' => $plainRepo] as $mode => $repo) {
            $repo->create(
                entityType: 'content',
                bundle: 'article',
                fields: ['title' => 'Hello', 'summary' => 'Different'],
                actorId: 'usr_1',
                actorType: ActorType::Human,
                id: 'art_1',
            );

            try {
                $repo->list(new EntityQuery(
                    entityType: 'content',
                    bundle: 'article',
                    filters: ['summary' => 'does-not-match', 'title' => ['contains' => 99]],
                ));
                self::fail(sprintf('[%s/short-circuit] Expected EntityException.', $mode));
            } catch (EntityException $e) {
                self::assertSame(
                    'Filter operator "contains" on field "title" requires a string operand, got int.',
                    $e->getMessage(),
                );
            }
        }
    }

    public function testBaseColumnFilterAndSortParityAcrossSqlAndPhpFallbackIncludingReadPublishedState(): void
    {
        $setupRepo = function (bool $indexed, string $prefix): array {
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
            $registry->saveFieldStorage(new FieldStorageDefinition(
                'content',
                'title',
                'string',
                settings: ['maxLength' => 120, 'indexed' => $indexed],
            ));
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'notes', 'text'));
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title'));
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'notes', 'Notes'));

            $connection = $this->createConnection();
            $entitiesTable = $prefix . 'entities';

            $repo = new DatabaseEntityRepository(
                connection: $connection,
                schemaRegistry: $registry,
                fieldTypeRegistry: $fieldTypes,
                entitiesTable: $entitiesTable,
                revisionsTable: $prefix . 'revisions',
                referencesTable: $prefix . 'references',
                fieldIndexTable: $prefix . 'field_index',
                uniqueValuesTable: $prefix . 'unique_values',
            );

            $repo->create(
                entityType: 'content',
                bundle: 'article',
                fields: ['title' => 'Alpha', 'notes' => 'shared'],
                actorId: 'usr_a',
                actorType: ActorType::Human,
                state: WorkflowState::Draft,
                id: 'art_draft',
            );
            $repo->create(
                entityType: 'content',
                bundle: 'article',
                fields: ['title' => 'Beta', 'notes' => 'shared'],
                actorId: 'usr_b',
                actorType: ActorType::Human,
                state: WorkflowState::Published,
                id: 'art_pub_1',
            );
            $repo->create(
                entityType: 'content',
                bundle: 'article',
                fields: ['title' => 'Gamma', 'notes' => 'shared'],
                actorId: 'usr_a',
                actorType: ActorType::Human,
                state: WorkflowState::Published,
                id: 'art_pub_2',
            );
            $repo->create(
                entityType: 'content',
                bundle: 'article',
                fields: ['title' => 'Delta', 'notes' => 'shared'],
                actorId: 'usr_c',
                actorType: ActorType::Human,
                state: WorkflowState::Archived,
                id: 'art_arch',
            );

            // Simulate a legacy stored JSON payload containing a colliding "state" key on a published entity:
            // base-column precedence ensures BOTH SQL pushdown and PHP fallback still resolve base `state`.
            $connection->query()
                ->table($entitiesTable)
                ->where('id', '=', 'art_pub_1')
                ->update([
                    'fields' => json_encode(
                        ['title' => 'Beta', 'notes' => 'shared', 'state' => 'draft'],
                        JSON_THROW_ON_ERROR,
                    ),
                ]);

            return [$repo];
        };

        /** @var DatabaseEntityRepository $indexedRepo */
        [$indexedRepo] = $setupRepo(true, 'base_idx_');
        /** @var DatabaseEntityRepository $plainRepo */
        [$plainRepo] = $setupRepo(false, 'base_plain_');

        $queries = [
            'read_published state filter + workflow state' => [
                new EntityQuery(
                    entityType: 'content',
                    bundle: 'article',
                    filters: ['state' => 'published'],
                    sort: [['field' => 'id', 'direction' => 'asc']],
                    state: WorkflowState::Published,
                ),
                ['art_pub_1', 'art_pub_2'],
            ],
            'read_published state filter forced to PHP fallback via unindexed field' => [
                new EntityQuery(
                    entityType: 'content',
                    bundle: 'article',
                    filters: ['state' => 'published', 'notes' => 'shared'],
                    sort: [['field' => 'state', 'direction' => 'asc'], ['field' => 'id', 'direction' => 'asc']],
                    state: WorkflowState::Published,
                ),
                ['art_pub_1', 'art_pub_2'],
            ],
            'filter state draft ignores legacy JSON state key on published entity' => [
                new EntityQuery(
                    entityType: 'content',
                    bundle: 'article',
                    filters: ['state' => 'draft'],
                    sort: [['field' => 'id', 'direction' => 'asc']],
                ),
                ['art_draft'],
            ],
            'sort by state asc then id asc ignores legacy JSON state key' => [
                new EntityQuery(
                    entityType: 'content',
                    bundle: 'article',
                    sort: [['field' => 'state', 'direction' => 'asc'], ['field' => 'id', 'direction' => 'asc']],
                ),
                ['art_arch', 'art_draft', 'art_pub_1', 'art_pub_2'],
            ],
            'filter created_by and sort by title desc' => [
                new EntityQuery(
                    entityType: 'content',
                    bundle: 'article',
                    filters: ['created_by' => 'usr_a'],
                    sort: [['field' => 'title', 'direction' => 'desc']],
                ),
                ['art_pub_2', 'art_draft'],
            ],
            'filter state in list forced to PHP fallback via unindexed field' => [
                new EntityQuery(
                    entityType: 'content',
                    bundle: 'article',
                    filters: ['state' => ['in' => ['draft', 'archived']], 'notes' => 'shared'],
                    sort: [['field' => 'state', 'direction' => 'desc']],
                ),
                ['art_draft', 'art_arch'],
            ],
        ];

        foreach ($queries as $label => [$query, $expectedIds]) {
            $indexedPage = $indexedRepo->list($query);
            $plainPage = $plainRepo->list($query);

            $indexedIds = array_map(static fn($r): string => $r->id, $indexedPage->items);
            $plainIds = array_map(static fn($r): string => $r->id, $plainPage->items);

            self::assertSame($expectedIds, $indexedIds, sprintf('Indexed mismatch for "%s".', $label));
            self::assertSame($expectedIds, $plainIds, sprintf('PHP fallback mismatch for "%s".', $label));
            self::assertSame($plainPage->total, $indexedPage->total, sprintf('Total mismatch for "%s".', $label));
        }
    }

    public function testAnyOfOrFilterGroupsParityAcrossSqlPushdownAndPhpFallback(): void
    {
        $setupRepo = function (bool $indexed, string $prefix): DatabaseEntityRepository {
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

            $registry->saveFieldStorage(new FieldStorageDefinition('species', 'common_name', 'string', settings: ['indexed' => $indexed]));
            $registry->saveFieldStorage(new FieldStorageDefinition('species', 'scientific_name', 'string', settings: ['indexed' => $indexed]));
            $registry->saveFieldStorage(new FieldStorageDefinition('species', 'conservation_status', 'string', settings: ['indexed' => $indexed]));
            $registry->saveFieldStorage(new FieldStorageDefinition('species', 'max_height_m', 'integer', settings: ['indexed' => $indexed]));
            $registry->saveFieldStorage(new FieldStorageDefinition('species', 'notes', 'text'));

            foreach (['common_name', 'scientific_name', 'conservation_status', 'max_height_m', 'notes'] as $fieldName) {
                $registry->saveFieldInstance(new FieldInstanceDefinition('species', 'tree', $fieldName, ucfirst($fieldName)));
            }

            $repo = new DatabaseEntityRepository(
                connection: $this->createConnection(),
                schemaRegistry: $registry,
                fieldTypeRegistry: $fieldTypes,
                entitiesTable: $prefix . 'entities',
                revisionsTable: $prefix . 'revisions',
                referencesTable: $prefix . 'references',
                fieldIndexTable: $prefix . 'field_index',
                uniqueValuesTable: $prefix . 'unique_values',
            );

            $records = [
                ['tree_1', WorkflowState::Published, 'usr_a', ['common_name' => 'White Oak', 'scientific_name' => 'Quercus alba oak-group', 'conservation_status' => 'LC', 'max_height_m' => 30, 'notes' => 'Temperate hardwood']],
                ['tree_2', WorkflowState::Published, 'usr_b', ['common_name' => 'Coast Redwood', 'scientific_name' => 'Sequoia sempervirens', 'conservation_status' => 'EN', 'max_height_m' => 115, 'notes' => 'Coastal fog forest']],
                ['tree_3', WorkflowState::Published, 'usr_a', ['common_name' => 'Mountain Ash', 'scientific_name' => 'Eucalyptus regnans', 'conservation_status' => 'LC', 'max_height_m' => 95, 'notes' => 'Tallest flowering tree']],
                ['tree_4', WorkflowState::Published, 'usr_c', ['common_name' => 'Chêne Vert', 'scientific_name' => 'Quercus ilex', 'conservation_status' => 'LC', 'max_height_m' => 25, 'notes' => 'Mediterranean oak']],
                ['tree_5', WorkflowState::Draft, 'usr_b', ['common_name' => 'Draft Oak', 'scientific_name' => 'Quercus draft', 'conservation_status' => 'EN', 'max_height_m' => 120, 'notes' => 'Coastal draft specimen']],
            ];

            foreach ($records as [$id, $state, $actorId, $fields]) {
                $repo->create(
                    entityType: 'species',
                    bundle: 'tree',
                    fields: $fields,
                    actorId: $actorId,
                    actorType: ActorType::Human,
                    state: $state,
                    id: $id,
                );
            }

            return $repo;
        };

        $indexedRepo = $setupRepo(true, 'anyof_idx_');
        $plainRepo = $setupRepo(false, 'anyof_plain_');

        /** @var array<string, array{0: EntityQuery, 1: list<string>, 2: int}> $cases */
        $cases = [
            'multi-field text search deduplicates entity matching both branches' => [
                new EntityQuery(
                    entityType: 'species',
                    bundle: 'tree',
                    sort: [['field' => 'id', 'direction' => 'asc']],
                    state: WorkflowState::Published,
                    anyOf: [
                        ['common_name' => ['contains' => 'oak']],
                        ['scientific_name' => ['contains' => 'quercus']],
                    ],
                ),
                ['tree_1', 'tree_4'],
                2,
            ],
            'heterogeneous OR with sorting and pagination slice' => [
                new EntityQuery(
                    entityType: 'species',
                    bundle: 'tree',
                    sort: [['field' => 'max_height_m', 'direction' => 'desc']],
                    limit: 2,
                    offset: 1,
                    anyOf: [
                        ['conservation_status' => 'EN'],
                        ['max_height_m' => ['gte' => 90]],
                    ],
                ),
                ['tree_2', 'tree_3'],
                3,
            ],
            'multi-field AND inside branches combined with top-level filters and state' => [
                new EntityQuery(
                    entityType: 'species',
                    bundle: 'tree',
                    filters: ['created_by' => ['in' => ['usr_a', 'usr_b']]],
                    sort: [['field' => 'id', 'direction' => 'asc']],
                    state: WorkflowState::Published,
                    anyOf: [
                        ['conservation_status' => 'LC', 'max_height_m' => ['gte' => 50]],
                        ['conservation_status' => 'EN'],
                    ],
                ),
                ['tree_2', 'tree_3'],
                2,
            ],
            'unindexed text field inside anyOf branch forces PHP fallback with identical pagination' => [
                new EntityQuery(
                    entityType: 'species',
                    bundle: 'tree',
                    sort: [['field' => 'max_height_m', 'direction' => 'desc']],
                    limit: 2,
                    offset: 0,
                    state: WorkflowState::Published,
                    anyOf: [
                        ['common_name' => ['contains' => 'ash']],
                        ['notes' => ['contains' => 'coastal']],
                        ['notes' => ['contains' => 'mediterranean']],
                    ],
                ),
                ['tree_2', 'tree_3'],
                3,
            ],
            'non-ASCII contains inside anyOf branch preserves UTF-8 case-folding parity' => [
                new EntityQuery(
                    entityType: 'species',
                    bundle: 'tree',
                    sort: [['field' => 'id', 'direction' => 'asc']],
                    anyOf: [
                        ['common_name' => ['contains' => 'CHÊNE']],
                        ['common_name' => ['contains' => 'redwood']],
                    ],
                ),
                ['tree_2', 'tree_4'],
                2,
            ],
            'base column combined with indexed field in anyOf' => [
                new EntityQuery(
                    entityType: 'species',
                    bundle: 'tree',
                    sort: [['field' => 'id', 'direction' => 'asc']],
                    state: WorkflowState::Published,
                    anyOf: [
                        ['id' => 'tree_1'],
                        ['max_height_m' => ['gte' => 100]],
                    ],
                ),
                ['tree_1', 'tree_2'],
                2,
            ],
            'single-branch anyOf' => [
                new EntityQuery(
                    entityType: 'species',
                    bundle: 'tree',
                    anyOf: [
                        ['conservation_status' => 'EN', 'state' => 'published'],
                    ],
                ),
                ['tree_2'],
                1,
            ],
            'max 10 branches in anyOf' => [
                new EntityQuery(
                    entityType: 'species',
                    bundle: 'tree',
                    sort: [['field' => 'id', 'direction' => 'asc']],
                    anyOf: [
                        ['id' => 'tree_1'],
                        ['id' => 'missing_2'],
                        ['id' => 'missing_3'],
                        ['id' => 'missing_4'],
                        ['id' => 'missing_5'],
                        ['id' => 'missing_6'],
                        ['id' => 'missing_7'],
                        ['id' => 'missing_8'],
                        ['id' => 'missing_9'],
                        ['id' => 'tree_4'],
                    ],
                ),
                ['tree_1', 'tree_4'],
                2,
            ],
        ];

        foreach ($cases as $label => [$query, $expectedIds, $expectedTotal]) {
            $indexedPage = $indexedRepo->list($query);
            $plainPage = $plainRepo->list($query);

            $indexedIds = array_map(static fn($r): string => $r->id, $indexedPage->items);
            $plainIds = array_map(static fn($r): string => $r->id, $plainPage->items);

            self::assertSame($expectedIds, $indexedIds, sprintf('Indexed IDs mismatch for "%s".', $label));
            self::assertSame($expectedIds, $plainIds, sprintf('PHP fallback IDs mismatch for "%s".', $label));
            self::assertSame($expectedTotal, $indexedPage->total, sprintf('Indexed total mismatch for "%s".', $label));
            self::assertSame($expectedTotal, $plainPage->total, sprintf('PHP fallback total mismatch for "%s".', $label));
        }

        // Invalid filter operator inside anyOf throws EntityException on both indexed and PHP fallback paths.
        foreach ([$indexedRepo, $plainRepo] as $repo) {
            try {
                $repo->list(new EntityQuery(
                    entityType: 'species',
                    bundle: 'tree',
                    anyOf: [['common_name' => ['regex' => '.*']]],
                ));
                self::fail('Expected EntityException for invalid operator in anyOf.');
            } catch (EntityException $e) {
                self::assertStringContainsString('Unsupported filter operator', $e->getMessage());
            }
        }
    }
}
