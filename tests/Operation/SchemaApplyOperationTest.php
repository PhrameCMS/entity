<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Operation;

use DateTimeZone;
use PhrameCms\Entity\Tests\Support\AllowAllPolicyTestModule;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigDiffer;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\SchemaRegistry;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Event\ConfigChangedEvent;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\EventSubscription;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Operation\SchemaApplyOperation;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Container\ContainerInterface;
use stdClass;

final class SchemaApplyOperationTest extends TestCase
{
    public function testHappyPathScaffoldsFullContentModelAtomicallyWithSingleSnapshotEventAndAuditRecord(): void
    {
        [$kernel, $bus, $configManager, $auditLogger, $configEvents] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify', 'schema.read']);

        $payload = $this->blogScaffoldPayload();

        $result = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $payload,
            context: new ExecutionContext($actor, 'apply-1'),
        ));

        self::assertFalse($result->dryRun);
        self::assertSame('schema', $result->target);
        self::assertNotNull($result->beforeHash);
        self::assertNotNull($result->afterHash);
        self::assertNotSame($result->beforeHash, $result->afterHash);
        self::assertTrue($result->data['changed']);

        $snapshotId = $result->data['snapshot_id'];
        self::assertIsString($snapshotId);
        self::assertNotSame('', $snapshotId);

        $summary = self::requireMap($result->data['summary']);
        self::assertSame(2, $summary['entity_types']);
        self::assertSame(3, $summary['bundles']);
        self::assertSame(5, $summary['field_storages']);
        self::assertSame(6, $summary['field_instances']);
        self::assertSame($this->expectedBlogCreatedKeys(), $summary['created']);
        self::assertSame([], $summary['updated']);
        self::assertSame([], $summary['unchanged']);

        $diff = self::requireMap($result->data['diff']);
        self::assertSame($diff, $result->diff);
        $added = self::requireList($diff['added']);
        self::assertCount(count($this->expectedBlogCreatedKeys()), $added);
        self::assertSame([], $diff['modified']);
        self::assertSame([], $diff['removed']);

        // Exactly 1 ConfigSnapshot created with actorId and reason 'schema.apply'.
        $snapshots = $configManager->snapshots();
        self::assertCount(1, $snapshots);
        self::assertSame($snapshotId, $snapshots[0]->id);
        self::assertSame('architect', $snapshots[0]->actorId);
        self::assertSame('schema.apply', $snapshots[0]->reason);

        // Exactly 1 ConfigChangedEvent fired.
        self::assertCount(1, $configEvents->events);
        self::assertSame('import', $configEvents->events[0]->operation);
        self::assertSame('architect', $configEvents->events[0]->actorId);
        self::assertSame($snapshotId, $configEvents->events[0]->snapshotId);

        // Exactly 1 OperationBus AuditRecord emitted.
        $auditRecords = $auditLogger->all();
        self::assertCount(1, $auditRecords);
        self::assertSame('schema.apply', $auditRecords[0]->operation);
        self::assertSame('schema', $auditRecords[0]->target);
        self::assertFalse($auditRecords[0]->dryRun);

        // BundleSchemaCompiler::compile() succeeds immediately for all scaffolded bundles.
        $compiler = $kernel->container()->get(BundleSchemaCompilerInterface::class);
        self::assertInstanceOf(BundleSchemaCompilerInterface::class, $compiler);

        $categorySchema = $compiler->compile('taxonomy', 'category');
        self::assertSame('Category', $categorySchema['title']);
        self::assertSame(['name', 'slug'], $categorySchema['required']);

        $articleSchema = $compiler->compile('content', 'article');
        self::assertSame('Article', $articleSchema['title']);
        self::assertSame('{title}', $articleSchema['x-phrame-label-template']);
        self::assertSame(['title'], $articleSchema['required']);
        $articleProps = self::requireMap($articleSchema['properties']);
        self::assertArrayHasKey('title', $articleProps);
        self::assertArrayHasKey('body', $articleProps);
        self::assertArrayHasKey('categories', $articleProps);

        $pageSchema = $compiler->compile('content', 'page');
        self::assertSame('Page', $pageSchema['title']);
        self::assertSame(['title'], $pageSchema['required']);
        $pageProps = self::requireMap($pageSchema['properties']);
        self::assertArrayHasKey('title', $pageProps);
        self::assertArrayNotHasKey('categories', $pageProps);

        // Entity creation works immediately against the compiled schema (including entity_reference).
        $editor = $this->actor('editor', [
            'entity.taxonomy.category.create',
            'entity.content.article.create',
        ]);
        $cat = $bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'taxonomy',
                'bundle' => 'category',
                'id' => 'cat_php',
                'fields' => ['name' => 'PHP', 'slug' => 'php'],
            ],
            new ExecutionContext($editor, 'create-cat'),
        ));
        self::assertSame('cat_php', $cat->target);

        $article = $bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'content',
                'bundle' => 'article',
                'fields' => ['title' => 'Atomic Schemas', 'body' => 'Hello!', 'categories' => ['cat_php']],
            ],
            new ExecutionContext($editor, 'create-art'),
        ));
        $articleRecord = self::requireMap($article->data['entity']);
        self::assertSame('Atomic Schemas', $articleRecord['display_label']);
    }

    public function testIdempotentReplayAndEmptyPayloadAreNoOpsWithoutSnapshots(): void
    {
        [, $bus, $configManager, , $configEvents] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);

        // Empty payload {} is a clean no-op with zero snapshots/events.
        $emptyResult = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [],
            context: new ExecutionContext($actor, 'empty-1'),
        ));
        self::assertFalse($emptyResult->data['changed']);
        self::assertNull($emptyResult->data['snapshot_id']);
        self::assertSame($emptyResult->beforeHash, $emptyResult->afterHash);
        self::assertSame([
            'entity_types' => 0,
            'bundles' => 0,
            'field_storages' => 0,
            'field_instances' => 0,
            'created' => [],
            'updated' => [],
            'unchanged' => [],
        ], $emptyResult->data['summary']);
        self::assertSame(['added' => [], 'modified' => [], 'removed' => []], $emptyResult->data['diff']);
        self::assertCount(0, $configManager->snapshots());
        self::assertCount(0, $configEvents->events);

        // Apply full scaffold once.
        $payload = $this->blogScaffoldPayload();
        $first = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $payload,
            context: new ExecutionContext($actor, 'idem-1'),
        ));
        self::assertTrue($first->data['changed']);
        self::assertIsString($first->data['snapshot_id']);
        self::assertCount(1, $configManager->snapshots());
        self::assertCount(1, $configEvents->events);

        // Replay exact same payload -> changed: false, snapshot_id: null, zero new snapshots or events.
        $second = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $payload,
            context: new ExecutionContext($actor, 'idem-2'),
        ));
        self::assertFalse($second->data['changed']);
        self::assertNull($second->data['snapshot_id']);
        self::assertSame($second->beforeHash, $second->afterHash);
        self::assertSame(['added' => [], 'modified' => [], 'removed' => []], $second->data['diff']);

        $summary = self::requireMap($second->data['summary']);
        self::assertSame(2, $summary['entity_types']);
        self::assertSame(3, $summary['bundles']);
        self::assertSame(5, $summary['field_storages']);
        self::assertSame(6, $summary['field_instances']);
        self::assertSame([], $summary['created']);
        self::assertSame([], $summary['updated']);
        self::assertSame($this->expectedBlogCreatedKeys(), $summary['unchanged']);

        self::assertCount(1, $configManager->snapshots());
        self::assertCount(1, $configEvents->events);
    }

    public function testAdditiveUpdatePreservesOmittedObjectsAndOmittedProperties(): void
    {
        [$kernel, $bus, $configManager] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);

        $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $this->blogScaffoldPayload(),
            context: new ExecutionContext($actor, 'add-1'),
        ));

        // Second apply:
        // - updates article bundle label ONLY (must preserve description, default_state, label_template)
        // - adds a new 'featured' boolean field on content + attaches to article
        // - attaches existing 'body' storage (which has settings format=markdown) to 'page' WITHOUT re-passing settings (must preserve storage settings!)
        // - re-declares entity type 'content' identically (unchanged)
        // - completely omits 'taxonomy', 'category', 'name', 'slug', 'title', 'categories' (all must remain intact)
        $updateResult = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'entity_types' => [
                    ['id' => 'content', 'label' => 'Content'],
                ],
                'bundles' => [
                    ['entity_type' => 'content', 'id' => 'article', 'label' => 'Editorial Article'],
                ],
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'body',
                        'type' => 'text',
                        'instances' => [
                            ['bundle' => 'page', 'label' => 'Page Body'],
                        ],
                    ],
                    [
                        'entity_type' => 'content',
                        'name' => 'featured',
                        'type' => 'boolean',
                        'instances' => [
                            [
                                'bundle' => 'article',
                                'label' => 'Featured',
                                'default_value' => false,
                                'api_visible' => true,
                            ],
                        ],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'add-2'),
        ));

        self::assertTrue($updateResult->data['changed']);
        self::assertIsString($updateResult->data['snapshot_id']);
        self::assertCount(2, $configManager->snapshots());

        $summary = self::requireMap($updateResult->data['summary']);
        self::assertSame(1, $summary['entity_types']);
        self::assertSame(1, $summary['bundles']);
        self::assertSame(2, $summary['field_storages']);
        self::assertSame(2, $summary['field_instances']);
        self::assertSame([
            'field.instance.content.article.featured',
            'field.instance.content.page.body',
            'field.storage.content.featured',
        ], $summary['created']);
        self::assertSame([
            'entity.bundle.content.article',
        ], $summary['updated']);
        self::assertSame([
            'entity.type.content',
            'field.storage.content.body',
        ], $summary['unchanged']);

        $diff = self::requireMap($updateResult->data['diff']);
        self::assertCount(3, self::requireList($diff['added']));
        self::assertCount(1, self::requireList($diff['modified']));
        self::assertSame([], $diff['removed']);

        // Verify omitted properties on updated bundle were preserved.
        $registry = $kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);

        $article = $registry->getBundle('content', 'article');
        self::assertNotNull($article);
        self::assertSame('Editorial Article', $article->label);
        self::assertSame('Editorial articles', $article->description);
        self::assertSame(WorkflowState::InReview, $article->defaultState);
        self::assertSame('{title}', $article->labelTemplate);

        // Verify omitted storage settings on 'content.body' were preserved.
        $bodyStorage = $registry->getFieldStorage('content', 'body');
        self::assertNotNull($bodyStorage);
        self::assertSame(['format' => 'markdown'], $bodyStorage->settings);

        // Verify all omitted types, bundles, storages, and instances remain completely intact.
        self::assertNotNull($registry->getEntityType('taxonomy'));
        self::assertNotNull($registry->getBundle('taxonomy', 'category'));
        self::assertNotNull($registry->getBundle('content', 'page'));
        self::assertNotNull($registry->getFieldStorage('taxonomy', 'name'));
        self::assertNotNull($registry->getFieldStorage('taxonomy', 'slug'));
        self::assertNotNull($registry->getFieldStorage('content', 'title'));
        self::assertNotNull($registry->getFieldStorage('content', 'categories'));
        self::assertNotNull($registry->getFieldInstance('content', 'article', 'title'));
        self::assertNotNull($registry->getFieldInstance('content', 'article', 'categories'));
        self::assertNotNull($registry->getFieldInstance('content', 'page', 'body'));

        // Explicit updates & explicit null clears work on entity types, bundles, storages, and instances.
        $explicitUpdate = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'entity_types' => [
                    [
                        'id' => 'content',
                        'label' => 'Content',
                        'description' => 'Updated content type',
                        'revisionable' => false,
                        'translatable' => true,
                    ],
                ],
                'bundles' => [
                    [
                        'entity_type' => 'content',
                        'id' => 'article',
                        'label' => 'Editorial Article',
                        'description' => 'Updated desc',
                        'default_state' => 'draft',
                        'label_template' => null,
                    ],
                ],
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'featured',
                        'type' => 'boolean',
                        'instances' => [
                            [
                                'bundle' => 'article',
                                'label' => 'Is Featured',
                                'description' => 'Pin to homepage',
                                'required' => true,
                                'default_value' => null,
                                'constraints' => [],
                                'api_visible' => false,
                            ],
                        ],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'add-3'),
        ));
        self::assertTrue($explicitUpdate->data['changed']);

        $updatedContentType = $registry->getEntityType('content');
        self::assertNotNull($updatedContentType);
        self::assertSame('Updated content type', $updatedContentType->description);
        self::assertFalse($updatedContentType->revisionable);
        self::assertTrue($updatedContentType->translatable);

        $clearedBundle = $registry->getBundle('content', 'article');
        self::assertNotNull($clearedBundle);
        self::assertSame('Updated desc', $clearedBundle->description);
        self::assertSame(WorkflowState::Draft, $clearedBundle->defaultState);
        self::assertNull($clearedBundle->labelTemplate);

        $updatedInstance = $registry->getFieldInstance('content', 'article', 'featured');
        self::assertNotNull($updatedInstance);
        self::assertSame('Is Featured', $updatedInstance->label);
        self::assertSame('Pin to homepage', $updatedInstance->description);
        self::assertTrue($updatedInstance->required);
        self::assertNull($updatedInstance->defaultValue);
        self::assertFalse($updatedInstance->apiVisible);
        self::assertSame(0, $updatedInstance->weight);

        // Updating a field instance that already has a non-zero weight via schema.apply preserves that weight.
        $bus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'featured',
                'label' => 'Is Featured',
                'weight' => -15,
            ],
            context: new ExecutionContext($actor, 'add-4-weight'),
        ));
        self::assertSame(-15, $registry->getFieldInstance('content', 'article', 'featured')?->weight);

        $preservedWeightUpdate = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'featured',
                        'type' => 'boolean',
                        'instances' => [
                            [
                                'bundle' => 'article',
                                'label' => 'Featured Flag',
                            ],
                        ],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'add-5-preserve-weight'),
        ));
        self::assertTrue($preservedWeightUpdate->data['changed']);
        $preservedInstance = $registry->getFieldInstance('content', 'article', 'featured');
        self::assertSame('Featured Flag', $preservedInstance->label);
        self::assertSame(-15, $preservedInstance->weight);
    }

    public function testWeightCreateAtomicReorderDryRunDiffAndOmissionPreservation(): void
    {
        [$kernel, $bus, $configManager, , $configEvents] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);

        $registry = $kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);
        $compiler = $kernel->container()->get(BundleSchemaCompilerInterface::class);
        self::assertInstanceOf(BundleSchemaCompilerInterface::class, $compiler);

        // 1. Create instances with explicit negative/positive weights and one omitting weight (defaults to 0).
        $initial = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'entity_types' => [['id' => 'content', 'label' => 'Content']],
                'bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'Article']],
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'title',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Title', 'weight' => 10],
                        ],
                    ],
                    [
                        'entity_type' => 'content',
                        'name' => 'summary',
                        'type' => 'text',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Summary'],
                        ],
                    ],
                    [
                        'entity_type' => 'content',
                        'name' => 'eyebrow',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Eyebrow', 'weight' => -5],
                        ],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'weight-init'),
        ));

        self::assertTrue($initial->data['changed']);
        self::assertCount(1, $configManager->snapshots());
        self::assertCount(1, $configEvents->events);

        self::assertSame(-5, $registry->getFieldInstance('content', 'article', 'eyebrow')?->weight);
        self::assertSame(0, $registry->getFieldInstance('content', 'article', 'summary')?->weight);
        self::assertSame(10, $registry->getFieldInstance('content', 'article', 'title')?->weight);

        self::assertSame(
            ['eyebrow', 'summary', 'title'],
            array_map(
                static fn(FieldInstanceDefinition $inst): string => $inst->fieldName,
                $registry->listFieldInstances('content', 'article'),
            ),
        );
        self::assertSame(
            ['eyebrow', 'summary', 'title'],
            array_keys(self::requireMap($compiler->compile('content', 'article')['properties'])),
        );

        // 2. Dry-run atomic reorder: explicitly reset eyebrow to 0, move title to -20, move summary to 20.
        $reorderInput = [
            'fields' => [
                [
                    'entity_type' => 'content',
                    'name' => 'title',
                    'type' => 'string',
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Title', 'weight' => -20],
                    ],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'eyebrow',
                    'type' => 'string',
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Eyebrow', 'weight' => 0],
                    ],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'summary',
                    'type' => 'text',
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Summary', 'weight' => 20],
                    ],
                ],
            ],
        ];

        $dryRun = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $reorderInput,
            context: new ExecutionContext($actor, 'weight-dry-run', dryRun: true),
        ));

        self::assertTrue($dryRun->dryRun);
        self::assertTrue($dryRun->data['changed']);
        self::assertNull($dryRun->data['snapshot_id']);

        $drySummary = self::requireMap($dryRun->data['summary']);
        self::assertSame([], $drySummary['created']);
        self::assertSame([
            'field.instance.content.article.eyebrow',
            'field.instance.content.article.summary',
            'field.instance.content.article.title',
        ], $drySummary['updated']);
        self::assertSame([
            'field.storage.content.eyebrow',
            'field.storage.content.summary',
            'field.storage.content.title',
        ], $drySummary['unchanged']);

        $dryDiff = self::requireMap($dryRun->data['diff']);
        self::assertSame([], $dryDiff['added']);
        self::assertSame([], $dryDiff['removed']);
        $modified = self::requireList($dryDiff['modified']);
        self::assertCount(3, $modified);

        $modifiedByName = [];
        foreach ($modified as $entry) {
            $entryMap = self::requireMap($entry);
            self::assertIsString($entryMap['name']);
            $modifiedByName[$entryMap['name']] = $entryMap;
        }

        self::assertSame(-5, self::requireMap($modifiedByName['field.instance.content.article.eyebrow']['before'])['weight']);
        self::assertSame(0, self::requireMap($modifiedByName['field.instance.content.article.eyebrow']['after'])['weight']);
        self::assertSame(0, self::requireMap($modifiedByName['field.instance.content.article.summary']['before'])['weight']);
        self::assertSame(20, self::requireMap($modifiedByName['field.instance.content.article.summary']['after'])['weight']);
        self::assertSame(10, self::requireMap($modifiedByName['field.instance.content.article.title']['before'])['weight']);
        self::assertSame(-20, self::requireMap($modifiedByName['field.instance.content.article.title']['after'])['weight']);

        // Dry-run must leave stored weights, snapshot count, and events untouched.
        self::assertSame(-5, $registry->getFieldInstance('content', 'article', 'eyebrow')->weight);
        self::assertSame(0, $registry->getFieldInstance('content', 'article', 'summary')->weight);
        self::assertSame(10, $registry->getFieldInstance('content', 'article', 'title')->weight);
        self::assertCount(1, $configManager->snapshots());
        self::assertCount(1, $configEvents->events);

        // 3. Apply atomic reorder live -> single snapshot and single ConfigChangedEvent for all 3 instances.
        $live = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $reorderInput,
            context: new ExecutionContext($actor, 'weight-live'),
        ));

        self::assertFalse($live->dryRun);
        self::assertTrue($live->data['changed']);
        $reorderSnapshotId = $live->data['snapshot_id'];
        self::assertIsString($reorderSnapshotId);
        self::assertCount(2, $configManager->snapshots());
        self::assertCount(2, $configEvents->events);

        self::assertSame(-20, $registry->getFieldInstance('content', 'article', 'title')->weight);
        self::assertSame(0, $registry->getFieldInstance('content', 'article', 'eyebrow')->weight);
        self::assertSame(20, $registry->getFieldInstance('content', 'article', 'summary')->weight);

        self::assertSame(
            ['title', 'eyebrow', 'summary'],
            array_map(
                static fn(FieldInstanceDefinition $inst): string => $inst->fieldName,
                $registry->listFieldInstances('content', 'article'),
            ),
        );
        self::assertSame(
            ['title', 'eyebrow', 'summary'],
            array_keys(self::requireMap($compiler->compile('content', 'article')['properties'])),
        );

        // 4. Replaying the same weights is an idempotent no-op with zero new snapshots.
        $replay = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $reorderInput,
            context: new ExecutionContext($actor, 'weight-replay'),
        ));
        self::assertFalse($replay->data['changed']);
        self::assertNull($replay->data['snapshot_id']);
        self::assertCount(2, $configManager->snapshots());

        // 5. Updating another attribute while omitting weight preserves the existing non-zero weight.
        $omitWeight = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'title',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Headline'],
                        ],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'weight-omit'),
        ));
        self::assertTrue($omitWeight->data['changed']);
        self::assertSame('Headline', $registry->getFieldInstance('content', 'article', 'title')->label);
        self::assertSame(-20, $registry->getFieldInstance('content', 'article', 'title')->weight);

        // 6. Rolling back the reorder snapshot restores exact pre-reorder weights atomically.
        $configManager->rollback($reorderSnapshotId, 'architect');
        self::assertSame(-5, $registry->getFieldInstance('content', 'article', 'eyebrow')->weight);
        self::assertSame(0, $registry->getFieldInstance('content', 'article', 'summary')->weight);
        self::assertSame(10, $registry->getFieldInstance('content', 'article', 'title')->weight);
    }

    public function testDryRunPreviewsAccurateDiffWithoutWritingOrCreatingSnapshots(): void
    {
        [$kernel, $bus, $configManager, , $configEvents] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);
        $payload = $this->blogScaffoldPayload();

        $dryRun = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $payload,
            context: new ExecutionContext($actor, 'dry-1', dryRun: true),
        ));

        self::assertTrue($dryRun->dryRun);
        self::assertTrue($dryRun->data['changed']);
        self::assertNull($dryRun->data['snapshot_id']);
        self::assertNotSame($dryRun->beforeHash, $dryRun->afterHash);

        $summary = self::requireMap($dryRun->data['summary']);
        self::assertSame(2, $summary['entity_types']);
        self::assertSame(3, $summary['bundles']);
        self::assertSame(5, $summary['field_storages']);
        self::assertSame(6, $summary['field_instances']);
        self::assertSame($this->expectedBlogCreatedKeys(), $summary['created']);
        self::assertSame([], $summary['updated']);
        self::assertSame([], $summary['unchanged']);

        $diff = self::requireMap($dryRun->data['diff']);
        self::assertCount(count($this->expectedBlogCreatedKeys()), self::requireList($diff['added']));
        self::assertSame([], $diff['modified']);
        self::assertSame([], $diff['removed']);

        // Zero DB/config mutations, zero snapshots, zero ConfigChangedEvents.
        $registry = $kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);
        self::assertSame([], $registry->listEntityTypes());
        self::assertSame([], $registry->listBundles());
        self::assertSame([], $registry->listFieldStorages());
        self::assertCount(0, $configManager->snapshots());
        self::assertCount(0, $configEvents->events);

        // Apply live, then dry-run an update to verify updated + unchanged preview without modifying stored config.
        $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $payload,
            context: new ExecutionContext($actor, 'dry-2'),
        ));
        self::assertCount(1, $configManager->snapshots());

        $dryUpdate = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'entity_types' => [['id' => 'content', 'label' => 'Content']],
                'bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'Preview Label']],
            ],
            context: new ExecutionContext($actor, 'dry-3', dryRun: true),
        ));

        self::assertTrue($dryUpdate->dryRun);
        self::assertTrue($dryUpdate->data['changed']);
        self::assertNull($dryUpdate->data['snapshot_id']);
        $dryUpdateSummary = self::requireMap($dryUpdate->data['summary']);
        self::assertSame([], $dryUpdateSummary['created']);
        self::assertSame(['entity.bundle.content.article'], $dryUpdateSummary['updated']);
        self::assertSame(['entity.type.content'], $dryUpdateSummary['unchanged']);

        // Live bundle label must remain untouched and still only 1 snapshot.
        self::assertSame('Article', $registry->getBundle('content', 'article')?->label);
        self::assertCount(1, $configManager->snapshots());
    }

    public function testAtomicFailureLeavesZeroPartialWritesAndZeroSnapshots(): void
    {
        [$kernel, $bus, $configManager, , $configEvents] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);
        $registry = $kernel->container()->get(ConfigEntitySchemaRegistry::class);
        self::assertInstanceOf(ConfigEntitySchemaRegistry::class, $registry);

        // 1. Valid entity_types + bundles followed by unknown field type -> fails atomically with UnknownFieldTypeException.
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'entity_types' => [
                        ['id' => 'content', 'label' => 'Content'],
                    ],
                    'bundles' => [
                        ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
                    ],
                    'fields' => [
                        [
                            'entity_type' => 'content',
                            'name' => 'bad_field',
                            'type' => 'unknown_type',
                            'instances' => [
                                ['bundle' => 'article', 'label' => 'Bad Field'],
                            ],
                        ],
                    ],
                ],
                context: new ExecutionContext($actor, 'fail-unknown'),
            ));
            self::fail('Expected UnknownFieldTypeException.');
        } catch (UnknownFieldTypeException $e) {
            self::assertStringContainsString('unknown_type', $e->getMessage());
            self::assertStringContainsString('Available field types:', $e->getMessage());
        }

        self::assertSame([], $registry->listEntityTypes());
        self::assertSame([], $registry->listBundles());
        self::assertSame([], $registry->listFieldStorages());
        self::assertCount(0, $configManager->snapshots());
        self::assertCount(0, $configEvents->events);

        // 2. Missing parent entity type for bundle -> fails atomically.
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    'bundles' => [['entity_type' => 'missing_type', 'id' => 'article', 'label' => 'Article']],
                ],
                context: new ExecutionContext($actor, 'fail-missing-bundle-parent'),
            ));
            self::fail('Expected SchemaConflictException.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('missing_type', $e->getMessage());
        }
        self::assertSame([], $registry->listEntityTypes());
        self::assertCount(0, $configManager->snapshots());

        // 3. Missing parent entity type for field storage -> fails atomically.
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    'fields' => [['entity_type' => 'missing_type', 'name' => 'title', 'type' => 'string']],
                ],
                context: new ExecutionContext($actor, 'fail-missing-storage-parent'),
            ));
            self::fail('Expected SchemaConflictException.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('missing_type', $e->getMessage());
        }
        self::assertSame([], $registry->listEntityTypes());
        self::assertCount(0, $configManager->snapshots());

        // 4. Missing target bundle for field instance -> fails atomically.
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    'fields' => [
                        [
                            'entity_type' => 'content',
                            'name' => 'title',
                            'type' => 'string',
                            'instances' => [['bundle' => 'missing_bundle', 'label' => 'Title']],
                        ],
                    ],
                ],
                context: new ExecutionContext($actor, 'fail-missing-bundle'),
            ));
            self::fail('Expected SchemaConflictException.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('missing_bundle', $e->getMessage());
        }
        self::assertSame([], $registry->listEntityTypes());
        self::assertCount(0, $configManager->snapshots());

        // 5. Missing target field storage for field instance (via direct applySchemaBatch) -> fails atomically.
        try {
            $registry->applySchemaBatch(
                entityTypes: [new EntityTypeDefinition('content', 'Content')],
                bundles: [new BundleDefinition('content', 'article', 'Article')],
                fieldInstances: [new FieldInstanceDefinition('content', 'article', 'missing_field', 'Missing')],
                actorId: 'architect',
            );
            self::fail('Expected SchemaConflictException.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('missing_field', $e->getMessage());
        }
        self::assertSame([], $registry->listEntityTypes());
        self::assertCount(0, $configManager->snapshots());

        // 6. Malformed StringFieldType regex pattern on storage -> fails atomically with EntityException.
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    'fields' => [
                        [
                            'entity_type' => 'content',
                            'name' => 'code',
                            'type' => 'string',
                            'settings' => ['pattern' => '[unclosed'],
                        ],
                    ],
                ],
                context: new ExecutionContext($actor, 'fail-bad-regex'),
            ));
            self::fail('Expected EntityException for invalid regex.');
        } catch (EntityException $e) {
            self::assertStringContainsString('[unclosed', $e->getMessage());
        }
        self::assertSame([], $registry->listEntityTypes());
        self::assertCount(0, $configManager->snapshots());

        // 7. Invalid entity_reference missing target_entity_type on instance -> fails atomically.
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    'bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'Article']],
                    'fields' => [
                        [
                            'entity_type' => 'content',
                            'name' => 'ref',
                            'type' => 'entity_reference',
                            'instances' => [['bundle' => 'article', 'label' => 'Ref']],
                        ],
                    ],
                ],
                context: new ExecutionContext($actor, 'fail-bad-ref'),
            ));
            self::fail('Expected EntityException for missing target_entity_type.');
        } catch (EntityException $e) {
            self::assertStringContainsString('target_entity_type', $e->getMessage());
        }
        self::assertSame([], $registry->listEntityTypes());
        self::assertCount(0, $configManager->snapshots());

        // 8. Incompatible storage type change on already-attached field -> fails atomically with sorted bundles list.
        $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $this->blogScaffoldPayload(),
            context: new ExecutionContext($actor, 'seed-ok'),
        ));
        self::assertCount(1, $configManager->snapshots());

        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'entity_types' => [['id' => 'brand_new', 'label' => 'Brand New']],
                    'fields' => [
                        ['entity_type' => 'content', 'name' => 'title', 'type' => 'integer'],
                    ],
                ],
                context: new ExecutionContext($actor, 'fail-type-change'),
            ));
            self::fail('Expected SchemaConflictException when changing type of attached field.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('Cannot change field storage "content.title"', $e->getMessage());
            self::assertStringContainsString('article, page', $e->getMessage());
        }

        // Neither 'brand_new' nor storage type change persisted; snapshot count remains 1.
        self::assertNull($registry->getEntityType('brand_new'));
        self::assertSame('string', $registry->getFieldStorage('content', 'title')?->type);
        self::assertCount(1, $configManager->snapshots());

        // 9. Updating storage settings in a way that breaks an existing attached instance's constraints fails atomically.
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'entity_types' => [['id' => 'should_not_persist', 'label' => 'No']],
                    'fields' => [
                        [
                            'entity_type' => 'content',
                            'name' => 'title',
                            'type' => 'string',
                            'settings' => ['maxLength' => 2],
                        ],
                    ],
                ],
                context: new ExecutionContext($actor, 'fail-conflict-constraint'),
            ));
            self::fail('Expected EntityException when updated storage maxLength conflicts with existing attached instance minLength.');
        } catch (EntityException $e) {
            self::assertStringContainsString('minLength', $e->getMessage());
        }
        self::assertNull($registry->getEntityType('should_not_persist'));
        self::assertCount(1, $configManager->snapshots());

        // 9b. Updating storage maxLength AND lowering the existing attached instance's minLength in the SAME batch succeeds!
        $coUpdated = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'title',
                        'type' => 'string',
                        'settings' => ['maxLength' => 2],
                        'instances' => [
                            [
                                'bundle' => 'article',
                                'label' => 'Article Title',
                                'constraints' => ['minLength' => 1],
                            ],
                        ],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'co-update-constraint'),
        ));
        self::assertTrue($coUpdated->data['changed']);
        self::assertSame(2, $registry->getFieldStorage('content', 'title')?->settings['maxLength'] ?? null);
        self::assertSame(1, $registry->getFieldInstance('content', 'article', 'title')?->constraints['minLength'] ?? null);

        // 10. Unattached field storage CAN change type cleanly and resets omitted settings from the old type.
        $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'scratch',
                        'type' => 'string',
                        'settings' => ['maxLength' => 50],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'unattached-1'),
        ));
        $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'scratch',
                        'type' => 'integer',
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'unattached-2'),
        ));
        $scratch = $registry->getFieldStorage('content', 'scratch');
        self::assertNotNull($scratch);
        self::assertSame('integer', $scratch->type);
        self::assertSame([], $scratch->settings);
    }

    public function testStandaloneUrlAndEmailInvalidStorageSettingsFailAtomically(): void
    {
        [$kernel, $bus, $configManager, , $configEvents] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);
        $registry = $kernel->container()->get(ConfigEntitySchemaRegistry::class);
        self::assertInstanceOf(ConfigEntitySchemaRegistry::class, $registry);

        // Standalone url storage with banned scheme fails atomically (live and dry-run).
        foreach ([false, true] as $dryRun) {
            try {
                $bus->execute(new OperationRequest(
                    operation: 'schema.apply',
                    input: [
                        'entity_types' => [['id' => 'content', 'label' => 'Content']],
                        'fields' => [
                            [
                                'entity_type' => 'content',
                                'name' => 'website',
                                'type' => 'url',
                                'settings' => ['allowed_schemes' => ['javascript']],
                            ],
                        ],
                    ],
                    context: new ExecutionContext($actor, 'fail-url-' . ($dryRun ? 'dry' : 'live'), dryRun: $dryRun),
                ));
                self::fail('Expected EntityException for dangerous URL allowed_schemes in schema.apply.');
            } catch (EntityException $e) {
                self::assertStringContainsString('javascript', $e->getMessage());
            }
        }
        self::assertSame([], $registry->listEntityTypes());
        self::assertSame([], $registry->listFieldStorages());
        self::assertCount(0, $configManager->snapshots());
        self::assertCount(0, $configEvents->events);

        // Standalone email storage with minLength > maxLength fails atomically (live and dry-run).
        foreach ([false, true] as $dryRun) {
            try {
                $bus->execute(new OperationRequest(
                    operation: 'schema.apply',
                    input: [
                        'entity_types' => [['id' => 'content', 'label' => 'Content']],
                        'fields' => [
                            [
                                'entity_type' => 'content',
                                'name' => 'contact_email',
                                'type' => 'email',
                                'settings' => ['minLength' => 30, 'maxLength' => 10],
                            ],
                        ],
                    ],
                    context: new ExecutionContext($actor, 'fail-email-' . ($dryRun ? 'dry' : 'live'), dryRun: $dryRun),
                ));
                self::fail('Expected EntityException for inverted email length bounds in schema.apply.');
            } catch (EntityException $e) {
                self::assertStringContainsString('minLength', $e->getMessage());
            }
        }
        self::assertSame([], $registry->listEntityTypes());
        self::assertSame([], $registry->listFieldStorages());
        self::assertCount(0, $configManager->snapshots());
        self::assertCount(0, $configEvents->events);

        // Valid standalone url, email, and color field storages succeed via schema.apply.
        $result = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'entity_types' => [['id' => 'content', 'label' => 'Content']],
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'website',
                        'type' => 'url',
                        'settings' => ['allowed_schemes' => ['https'], 'maxLength' => 255],
                    ],
                    [
                        'entity_type' => 'content',
                        'name' => 'contact_email',
                        'type' => 'email',
                        'settings' => ['minLength' => 5, 'maxLength' => 120],
                    ],
                    [
                        'entity_type' => 'content',
                        'name' => 'accent_color',
                        'type' => 'color',
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'valid-url-email-color'),
        ));
        self::assertTrue($result->data['changed']);
        self::assertSame('url', $registry->getFieldStorage('content', 'website')?->type);
        self::assertSame('email', $registry->getFieldStorage('content', 'contact_email')?->type);
        self::assertSame('color', $registry->getFieldStorage('content', 'accent_color')?->type);
    }

    public function testDuplicateIdentifiersWithinSingleBatchAreRejectedAtomically(): void
    {
        [$kernel, $bus, $configManager] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);
        $registry = $kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);

        $duplicateCases = [
            'duplicate entity_type' => [
                'input' => [
                    'entity_types' => [
                        ['id' => 'content', 'label' => 'Content'],
                        ['id' => 'content', 'label' => 'Content Duplicate'],
                    ],
                ],
                'needle' => 'Duplicate entity type "content"',
            ],
            'duplicate bundle' => [
                'input' => [
                    'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    'bundles' => [
                        ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
                        ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article 2'],
                    ],
                ],
                'needle' => 'Duplicate bundle "content.article"',
            ],
            'duplicate field storage' => [
                'input' => [
                    'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    'fields' => [
                        ['entity_type' => 'content', 'name' => 'title', 'type' => 'string'],
                        ['entity_type' => 'content', 'name' => 'title', 'type' => 'text'],
                    ],
                ],
                'needle' => 'Duplicate field storage "content.title"',
            ],
            'duplicate field instance' => [
                'input' => [
                    'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    'bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'Article']],
                    'fields' => [
                        [
                            'entity_type' => 'content',
                            'name' => 'title',
                            'type' => 'string',
                            'instances' => [
                                ['bundle' => 'article', 'label' => 'Title'],
                                ['bundle' => 'article', 'label' => 'Title 2'],
                            ],
                        ],
                    ],
                ],
                'needle' => 'Duplicate field instance "content.article.title"',
            ],
        ];

        foreach ($duplicateCases as $label => $case) {
            try {
                $bus->execute(new OperationRequest(
                    operation: 'schema.apply',
                    input: $case['input'],
                    context: new ExecutionContext($actor, 'dup-' . $label),
                ));
                self::fail(sprintf('Expected SchemaConflictException for %s.', $label));
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString($case['needle'], $e->getMessage(), $label);
            }

            self::assertSame([], $registry->listEntityTypes(), $label . ' must not persist entity types.');
            self::assertCount(0, $configManager->snapshots(), $label . ' must not create snapshots.');
        }
    }

    public function testConfigManagerRollbackRestoresExactPreApplySchemaState(): void
    {
        [$kernel, $bus, $configManager] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);
        $registry = $kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);

        // Apply initial scaffold -> snapshot 1 captures empty state.
        $apply1 = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: $this->blogScaffoldPayload(),
            context: new ExecutionContext($actor, 'rb-1'),
        ));
        $snap1 = $apply1->data['snapshot_id'];
        self::assertIsString($snap1);
        self::assertCount(2, $registry->listEntityTypes());
        self::assertCount(3, $registry->listBundles());

        // Apply additive update -> snapshot 2 captures post-apply1 state.
        $apply2 = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'Modified Article']],
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'subtitle',
                        'type' => 'string',
                        'instances' => [['bundle' => 'article', 'label' => 'Subtitle']],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'rb-2'),
        ));
        $snap2 = $apply2->data['snapshot_id'];
        self::assertIsString($snap2);
        self::assertSame('Modified Article', $registry->getBundle('content', 'article')?->label);
        self::assertNotNull($registry->getFieldStorage('content', 'subtitle'));
        self::assertNotNull($registry->getFieldInstance('content', 'article', 'subtitle'));

        // Roll back snapshot 2 -> exact post-apply1 state restored.
        $configManager->rollback($snap2, 'architect');
        self::assertSame('Article', $registry->getBundle('content', 'article')->label);
        self::assertNull($registry->getFieldStorage('content', 'subtitle'));
        self::assertNull($registry->getFieldInstance('content', 'article', 'subtitle'));
        self::assertCount(2, $registry->listEntityTypes());
        self::assertCount(3, $registry->listBundles());

        // Roll back snapshot 1 -> exact initial empty state restored.
        $configManager->rollback($snap1, 'architect');
        self::assertSame([], $registry->listEntityTypes());
        self::assertSame([], $registry->listBundles());
        self::assertSame([], $registry->listFieldStorages());
    }

    public function testRbacDeniesActorWithoutSchemaModifyPermission(): void
    {
        [, $bus, $configManager] = $this->bootEnvironment(enforcePolicy: true);

        $readerOnly = $this->actor('reader', ['schema.read']);
        foreach ([false, true] as $dryRun) {
            $denied = false;
            try {
                $bus->execute(new OperationRequest(
                    operation: 'schema.apply',
                    input: [
                        'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    ],
                    context: new ExecutionContext($readerOnly, 'rbac-' . ($dryRun ? 'dry' : 'live'), dryRun: $dryRun),
                ));
            } catch (AuthorizationException $e) {
                $denied = true;
                self::assertSame(['schema.modify'], $e->requiredPermissions());
            }
            self::assertTrue($denied);
        }
        self::assertCount(0, $configManager->snapshots());

        $modifier = $this->actor('modifier', ['schema.modify']);
        $ok = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: ['entity_types' => [['id' => 'content', 'label' => 'Content']]],
            context: new ExecutionContext($modifier, 'rbac-ok'),
        ));
        self::assertTrue($ok->data['changed']);
        self::assertCount(1, $configManager->snapshots());
    }

    public function testDirectExecutionGuardsAndConfigExceptionWrapping(): void
    {
        [$kernel] = $this->bootEnvironment();
        $op = $kernel->container()->get(SchemaApplyOperation::class);
        self::assertInstanceOf(SchemaApplyOperation::class, $op);
        $actor = $this->actor('direct', ['schema.modify']);

        $badDirectInputs = [
            'non-list entity_types' => ['entity_types' => ['id' => 'content']],
            'non-object entity_type item' => ['entity_types' => ['not-an-object']],
            'list entity_type item' => ['entity_types' => [['a', 'b']]],
            'non-bool revisionable' => ['entity_types' => [['id' => 'content', 'label' => 'Content', 'revisionable' => 'yes']]],
            'invalid default_state' => ['bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'A', 'default_state' => 'bogus']]],
            'non-int cardinality' => ['fields' => [['entity_type' => 'content', 'name' => 'title', 'type' => 'string', 'cardinality' => 'many']]],
            'non-list instances' => ['fields' => [['entity_type' => 'content', 'name' => 'title', 'type' => 'string', 'instances' => ['bundle' => 'article']]]],
            'non-int instance weight' => ['fields' => [['entity_type' => 'content', 'name' => 'title', 'type' => 'string', 'instances' => [['bundle' => 'article', 'label' => 'Title', 'weight' => '10']]]]],
        ];

        foreach ($badDirectInputs as $label => $badInput) {
            $threw = false;
            try {
                $op->execute($badInput, new ExecutionContext($actor, 'direct-' . $label));
            } catch (EntityException) {
                $threw = true;
            }
            self::assertTrue($threw, sprintf('Expected EntityException for direct input "%s".', $label));
        }

        // Verify ConfigException thrown during ConfigManager::import() is wrapped in EntityException.
        $failingStorage = new class implements ConfigStorageInterface {
            public function read(string $name): ?array
            {
                return null;
            }

            public function write(string $name, array $data): void
            {
                throw new ConfigException('Simulated storage write failure.', 42);
            }

            public function delete(string $name): void {}

            public function exists(string $name): bool
            {
                return false;
            }

            public function listAll(string $prefix = ''): array
            {
                return [];
            }

            public function readAll(string $prefix = ''): array
            {
                return [];
            }
        };

        $clock = new SystemClock(new DateTimeZone('UTC'));
        $failingManager = new ConfigManager(
            storage: $failingStorage,
            snapshotStore: new InMemorySnapshotStore($clock),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
            differ: new ConfigDiffer(),
            eventDispatcher: new EventDispatcher(new ListenerProvider()),
            clock: $clock,
        );
        $failingRegistry = new ConfigEntitySchemaRegistry($failingManager);

        try {
            $failingRegistry->applySchemaBatch(
                entityTypes: [new EntityTypeDefinition('content', 'Content')],
                actorId: 'architect',
            );
            self::fail('Expected EntityException wrapping ConfigException.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Failed to apply schema batch', $e->getMessage());
            self::assertSame(42, $e->getCode());
            self::assertInstanceOf(ConfigException::class, $e->getPrevious());
        }

        // Verify omitting $actorId on applySchemaBatch() falls back to the registry's configured actorId.
        $customActorStorage = new InMemoryConfigStorage();
        $customActorManager = new ConfigManager(
            storage: $customActorStorage,
            snapshotStore: new InMemorySnapshotStore($clock),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
            differ: new ConfigDiffer(),
            eventDispatcher: new EventDispatcher(new ListenerProvider()),
            clock: $clock,
        );
        $customActorRegistry = new ConfigEntitySchemaRegistry($customActorManager, actorId: 'installer_bot');
        $customResult = $customActorRegistry->applySchemaBatch(
            entityTypes: [new EntityTypeDefinition('content', 'Content')],
        );
        self::assertTrue($customResult->changed());
        self::assertCount(1, $customActorManager->snapshots());
        self::assertSame('installer_bot', $customActorManager->snapshots()[0]->actorId);
    }

    public function testUniqueConstraintsValidationAndAtomicMutationGuards(): void
    {
        [$kernel, $bus, $configManager] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);
        $registry = $kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(ConfigEntitySchemaRegistry::class, $registry);

        // 1. Non-boolean constraints.unique is rejected by input JSON schema with ValidationException (422).
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'entity_types' => [['id' => 'content', 'label' => 'Content']],
                    'bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'Article']],
                    'fields' => [
                        [
                            'entity_type' => 'content',
                            'name' => 'slug',
                            'type' => 'slug',
                            'instances' => [
                                ['bundle' => 'article', 'label' => 'Slug', 'constraints' => ['unique' => 'yes']],
                            ],
                        ],
                    ],
                ],
                context: new ExecutionContext($actor, 'unique-invalid-type'),
            ));
            self::fail('Expected ValidationException for non-boolean constraints.unique on schema.apply.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('/fields/0/instances/0/constraints/unique', $e->toArray()['errors_by_path']);
        }
        self::assertCount(0, $configManager->snapshots());

        // 2. Valid atomic batch with unique: true on eligible single-value fields succeeds.
        $initial = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'entity_types' => [['id' => 'content', 'label' => 'Content']],
                'bundles' => [
                    ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
                    ['entity_type' => 'content', 'id' => 'page', 'label' => 'Page'],
                ],
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'slug',
                        'type' => 'slug',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Slug', 'required' => true, 'constraints' => ['unique' => true]],
                            ['bundle' => 'page', 'label' => 'Slug', 'required' => true, 'constraints' => ['unique' => true]],
                        ],
                    ],
                    [
                        'entity_type' => 'content',
                        'name' => 'code',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Code', 'constraints' => ['unique' => true]],
                            ['bundle' => 'page', 'label' => 'Code', 'constraints' => ['unique' => false]],
                        ],
                    ],
                    [
                        'entity_type' => 'content',
                        'name' => 'tag_label',
                        'type' => 'string',
                        'cardinality' => 1,
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Tag Label', 'constraints' => ['unique' => false]],
                        ],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'unique-initial'),
        ));
        self::assertTrue($initial->data['changed']);
        self::assertTrue($registry->getFieldInstance('content', 'article', 'slug')?->isUnique());
        self::assertTrue($registry->getFieldInstance('content', 'article', 'code')?->isUnique());
        self::assertFalse($registry->getFieldInstance('content', 'page', 'code')?->isUnique());
        $snapshotsAfterInitial = count($configManager->snapshots());

        // 3. Rejects unique: true on ineligible field types in schema.apply atomically without mutating config.
        foreach (['text', 'json', 'boolean', 'float', 'datetime'] as $ineligibleType) {
            try {
                $bus->execute(new OperationRequest(
                    operation: 'schema.apply',
                    input: [
                        'fields' => [
                            [
                                'entity_type' => 'content',
                                'name' => 'bad_' . $ineligibleType,
                                'type' => $ineligibleType,
                                'instances' => [
                                    ['bundle' => 'article', 'label' => 'Bad', 'constraints' => ['unique' => true]],
                                ],
                            ],
                        ],
                    ],
                    context: new ExecutionContext($actor, 'unique-ineligible-' . $ineligibleType),
                ));
                self::fail(sprintf('Expected SchemaConflictException for ineligible type "%s".', $ineligibleType));
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString($ineligibleType, $e->getMessage());
                self::assertStringContainsString('not eligible for unique constraints', $e->getMessage());
            }

            self::assertNull($registry->getFieldStorage('content', 'bad_' . $ineligibleType));
            self::assertCount($snapshotsAfterInitial, $configManager->snapshots());
        }

        // 4. Rejects unique: true on multi-value storages (cardinality: 2 and -1).
        foreach ([2 => 'multi_two', FieldStorageDefinition::UNLIMITED_CARDINALITY => 'multi_unlimited'] as $cardinality => $fieldName) {
            try {
                $bus->execute(new OperationRequest(
                    operation: 'schema.apply',
                    input: [
                        'fields' => [
                            [
                                'entity_type' => 'content',
                                'name' => $fieldName,
                                'type' => 'string',
                                'cardinality' => $cardinality,
                                'instances' => [
                                    ['bundle' => 'article', 'label' => 'Multi', 'constraints' => ['unique' => true]],
                                ],
                            ],
                        ],
                    ],
                    context: new ExecutionContext($actor, 'unique-multi-' . $fieldName),
                ));
                self::fail(sprintf('Expected SchemaConflictException for multi-value cardinality %d.', $cardinality));
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString((string) $cardinality, $e->getMessage());
                self::assertStringContainsString('cardinality 1', $e->getMessage());
            }

            self::assertNull($registry->getFieldStorage('content', $fieldName));
            self::assertCount($snapshotsAfterInitial, $configManager->snapshots());
        }

        // 5. Rejects mutating cardinality to 2 or -1 while an existing non-overridden unique instance remains attached.
        foreach ([2, FieldStorageDefinition::UNLIMITED_CARDINALITY] as $newCardinality) {
            foreach ([false, true] as $dryRun) {
                try {
                    $bus->execute(new OperationRequest(
                        operation: 'schema.apply',
                        input: [
                            'fields' => [
                                [
                                    'entity_type' => 'content',
                                    'name' => 'code',
                                    'type' => 'string',
                                    'cardinality' => $newCardinality,
                                ],
                            ],
                        ],
                        context: new ExecutionContext($actor, 'unique-mutate-' . $newCardinality . '-' . ($dryRun ? 'dry' : 'live'), dryRun: $dryRun),
                    ));
                    self::fail(sprintf('Expected SchemaConflictException when mutating cardinality to %d.', $newCardinality));
                } catch (SchemaConflictException $e) {
                    self::assertStringContainsString('content.article.code', $e->getMessage());
                    self::assertStringContainsString((string) $newCardinality, $e->getMessage());
                }
            }

            self::assertSame(1, $registry->getFieldStorage('content', 'code')?->cardinality);
            self::assertCount($snapshotsAfterInitial, $configManager->snapshots());
        }

        // Also rejects when one bundle (article) is updated to unique: false, while another bundle (page) remains unique.
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'fields' => [
                        [
                            'entity_type' => 'content',
                            'name' => 'slug',
                            'type' => 'slug',
                            'cardinality' => 2,
                            'instances' => [
                                ['bundle' => 'article', 'label' => 'Slug', 'constraints' => ['unique' => false]],
                            ],
                        ],
                    ],
                ],
                context: new ExecutionContext($actor, 'unique-partial-disable'),
            ));
            self::fail('Expected SchemaConflictException while page.slug still has unique: true.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('content.page.slug', $e->getMessage());
        }
        self::assertSame(1, $registry->getFieldStorage('content', 'slug')?->cardinality);
        self::assertTrue($registry->getFieldInstance('content', 'article', 'slug')->isUnique());

        // 6. Updating cardinality succeeds when ONLY non-unique existing instances are attached.
        $nonUniqueUpgrade = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'tag_label',
                        'type' => 'string',
                        'cardinality' => 3,
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'non-unique-cardinality-change'),
        ));
        self::assertTrue($nonUniqueUpgrade->data['changed']);
        self::assertSame(3, $registry->getFieldStorage('content', 'tag_label')?->cardinality);

        // 7. Updating settings on a single-value eligible storage succeeds while a unique instance remains attached.
        $settingsUpdate = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'code',
                        'type' => 'string',
                        'settings' => ['maxLength' => 120],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'unique-settings-update'),
        ));
        self::assertTrue($settingsUpdate->data['changed']);
        self::assertSame(120, $registry->getFieldStorage('content', 'code')->settings['maxLength']);

        // 8. Allows changing cardinality when the SAME atomic batch also sets unique: false on the attached instance.
        $atomicRelax = $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'code',
                        'type' => 'string',
                        'cardinality' => FieldStorageDefinition::UNLIMITED_CARDINALITY,
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Code', 'constraints' => ['unique' => false]],
                        ],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'unique-atomic-relax'),
        ));
        self::assertTrue($atomicRelax->data['changed']);
        self::assertSame(FieldStorageDefinition::UNLIMITED_CARDINALITY, $registry->getFieldStorage('content', 'code')->cardinality);
        self::assertFalse($registry->getFieldInstance('content', 'article', 'code')->isUnique());

        // 9. Direct applySchemaBatch() rejects updating an existing ineligible storage type while a unique instance exists.
        $rawStorage = new InMemoryConfigStorage();
        $clock = new SystemClock(new DateTimeZone('UTC'));
        $rawManager = new ConfigManager(
            storage: $rawStorage,
            snapshotStore: new InMemorySnapshotStore($clock),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
            differ: new ConfigDiffer(),
            eventDispatcher: new EventDispatcher(new ListenerProvider()),
            clock: $clock,
        );
        $rawStorage->write('entity.type.content', ['id' => 'content', 'label' => 'Content']);
        $rawStorage->write('entity.bundle.content.article', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article']);
        $rawStorage->write('field.storage.content.legacy_text', [
            'entity_type' => 'content',
            'name' => 'legacy_text',
            'type' => 'text',
            'cardinality' => 1,
            'settings' => [],
        ]);
        $rawStorage->write('field.instance.content.article.legacy_text', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'legacy_text',
            'label' => 'Legacy Text',
            'constraints' => ['unique' => true],
        ]);
        $rawRegistry = new ConfigEntitySchemaRegistry($rawManager);

        try {
            $rawRegistry->applySchemaBatch(
                fieldStorages: [new FieldStorageDefinition('content', 'legacy_text', 'text', cardinality: 1, settings: ['maxLength' => 500])],
            );
            self::fail('Expected SchemaConflictException when applying ineligible storage with existing unique instance.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('legacy_text', $e->getMessage());
            self::assertStringContainsString('not eligible for unique constraints', $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function blogScaffoldPayload(): array
    {
        return [
            'entity_types' => [
                [
                    'id' => 'taxonomy',
                    'label' => 'Taxonomy',
                    'description' => 'Classification terms',
                    'revisionable' => false,
                ],
                [
                    'id' => 'content',
                    'label' => 'Content',
                    'description' => 'Editorial content',
                    'revisionable' => true,
                    'translatable' => false,
                ],
            ],
            'bundles' => [
                [
                    'entity_type' => 'taxonomy',
                    'id' => 'category',
                    'label' => 'Category',
                    'description' => 'Topic categories',
                    'default_state' => 'published',
                ],
                [
                    'entity_type' => 'content',
                    'id' => 'article',
                    'label' => 'Article',
                    'description' => 'Editorial articles',
                    'default_state' => 'in_review',
                    'label_template' => '{title}',
                ],
                [
                    'entity_type' => 'content',
                    'id' => 'page',
                    'label' => 'Page',
                    'description' => 'Static pages',
                    'default_state' => 'draft',
                ],
            ],
            'fields' => [
                [
                    'entity_type' => 'taxonomy',
                    'name' => 'name',
                    'type' => 'string',
                    'settings' => ['maxLength' => 100],
                    'instances' => [
                        ['bundle' => 'category', 'label' => 'Name', 'required' => true],
                    ],
                ],
                [
                    'entity_type' => 'taxonomy',
                    'name' => 'slug',
                    'type' => 'slug',
                    'instances' => [
                        ['bundle' => 'category', 'label' => 'Slug', 'required' => true],
                    ],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'title',
                    'type' => 'string',
                    'settings' => ['maxLength' => 255],
                    'instances' => [
                        [
                            'bundle' => 'article',
                            'label' => 'Article Title',
                            'required' => true,
                            'constraints' => ['minLength' => 3],
                        ],
                        [
                            'bundle' => 'page',
                            'label' => 'Page Title',
                            'required' => true,
                        ],
                    ],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'body',
                    'type' => 'text',
                    'settings' => ['format' => 'markdown'],
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Body'],
                    ],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'categories',
                    'type' => 'entity_reference',
                    'cardinality' => -1,
                    'settings' => [
                        'target_entity_type' => 'taxonomy',
                        'target_bundles' => ['category'],
                    ],
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Categories'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function expectedBlogCreatedKeys(): array
    {
        return [
            'entity.bundle.content.article',
            'entity.bundle.content.page',
            'entity.bundle.taxonomy.category',
            'entity.type.content',
            'entity.type.taxonomy',
            'field.instance.content.article.body',
            'field.instance.content.article.categories',
            'field.instance.content.article.title',
            'field.instance.content.page.title',
            'field.instance.taxonomy.category.name',
            'field.instance.taxonomy.category.slug',
            'field.storage.content.body',
            'field.storage.content.categories',
            'field.storage.content.title',
            'field.storage.taxonomy.name',
            'field.storage.taxonomy.slug',
        ];
    }

    /**
     * @return array{0: Kernel, 1: OperationBus, 2: ConfigManager, 3: InMemoryAuditLogger, 4: object{events: list<ConfigChangedEvent>}}
     */
    private function bootEnvironment(bool $enforcePolicy = false): array
    {
        $auditLogger = new InMemoryAuditLogger();
        $recorder = new class implements EventSubscriberInterface {
            /** @var list<ConfigChangedEvent> */
            public array $events = [];

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(ConfigChangedEvent::class, 'onConfigChanged'),
                ];
            }

            public function onConfigChanged(ConfigChangedEvent $event): void
            {
                $this->events[] = $event;
            }
        };

        $modules = [
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            new class ($auditLogger, $recorder) implements ModuleInterface {
                public function __construct(
                    private InMemoryAuditLogger $logger,
                    private EventSubscriberInterface $subscriber,
                ) {}

                public function name(): string
                {
                    return 'test.schema_apply_hooks';
                }

                public function dependencies(): array
                {
                    return [];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(AuditLoggerInterface::class, fn(): AuditLoggerInterface => $this->logger);
                    $builder->singleton(
                        'test.config_changed_subscriber',
                        fn(): EventSubscriberInterface => $this->subscriber,
                        [EventSubscriberInterface::SERVICE_TAG],
                    );
                }

                public function boot(ContainerInterface $container): void {}
            },
        ];

        if ($enforcePolicy) {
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

            $modules[] = new class ($enforcer) implements ModuleInterface {
                public function __construct(private PolicyEnforcerInterface $enforcer) {}

                public function name(): string
                {
                    return 'test.policy';
                }

                public function dependencies(): array
                {
                    return [];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(PolicyEnforcerInterface::class, fn(): PolicyEnforcerInterface => $this->enforcer);
                }

                public function boot(ContainerInterface $container): void {}
            };
        } else {
            $modules[] = new AllowAllPolicyTestModule();
        }

        $kernel = new Kernel($modules);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        $configManager = $kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(ConfigManager::class, $configManager);

        return [$kernel, $bus, $configManager, $auditLogger, $recorder];
    }

    public function testSchemaApplyRejectsReservedBaseColumnNamesAtomicallyInDryRunAndLive(): void
    {
        [$kernel, $bus, $configManager] = $this->bootEnvironment();
        $registry = $kernel->container()->get(ConfigEntitySchemaRegistry::class);
        self::assertInstanceOf(ConfigEntitySchemaRegistry::class, $registry);
        $actor = $this->actor('architect', ['schema.modify']);

        foreach (FieldStorageDefinition::RESERVED_FIELD_NAMES as $reservedName) {
            foreach ([true, false] as $dryRun) {
                try {
                    $bus->execute(new OperationRequest(
                        operation: 'schema.apply',
                        input: [
                            'entity_types' => [['id' => 'content', 'label' => 'Content']],
                            'bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'Article']],
                            'fields' => [
                                [
                                    'entity_type' => 'content',
                                    'name' => $reservedName,
                                    'type' => 'string',
                                    'instances' => [
                                        ['bundle' => 'article', 'label' => 'Reserved'],
                                    ],
                                ],
                            ],
                        ],
                        context: new ExecutionContext($actor, sprintf('reserved-%s-%s', $reservedName, $dryRun ? 'dry' : 'live'), dryRun: $dryRun),
                    ));
                    self::fail(sprintf('Expected EntityException for reserved field name "%s" (dryRun=%s).', $reservedName, $dryRun ? 'true' : 'false'));
                } catch (EntityException $e) {
                    self::assertStringContainsString($reservedName, $e->getMessage());
                    self::assertStringContainsString('reserved for base entity columns', $e->getMessage());
                }

                self::assertSame([], $registry->listEntityTypes());
                self::assertSame([], $registry->listBundles());
                self::assertSame([], $registry->listFieldStorages());
                self::assertCount(0, $configManager->snapshots());
            }
        }
    }

    public function testDiffNormalizesEmptySettingsAndConstraintsAsJsonObjectsInDryRunAndLive(): void
    {
        [, $bus] = $this->bootEnvironment();
        $actor = $this->actor('architect', ['schema.modify']);
        $configSchemas = new SchemaRegistry(ConfigEntitySchemaRegistry::schemaProviders());

        $initialPayload = [
            'entity_types' => [
                ['id' => 'content', 'label' => 'Content'],
            ],
            'bundles' => [
                ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
            ],
            'fields' => [
                [
                    'entity_type' => 'content',
                    'name' => 'title',
                    'type' => 'string',
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Title'],
                    ],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'body',
                    'type' => 'text',
                    'settings' => ['format' => 'markdown'],
                    'instances' => [
                        [
                            'bundle' => 'article',
                            'label' => 'Body',
                            'constraints' => ['maxLength' => 5000],
                        ],
                    ],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'metadata',
                    'type' => 'json',
                    'instances' => [
                        [
                            'bundle' => 'article',
                            'label' => 'Metadata',
                            'default_value' => [['key' => 'value']],
                        ],
                    ],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'tags',
                    'type' => 'string',
                    'cardinality' => -1,
                    'instances' => [
                        [
                            'bundle' => 'article',
                            'label' => 'Tags',
                            'default_value' => [],
                        ],
                    ],
                ],
            ],
        ];

        foreach ([true, false] as $dryRun) {
            $result = $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: $initialPayload,
                context: new ExecutionContext($actor, $dryRun ? 'json-obj-add-dry' : 'json-obj-add-live', dryRun: $dryRun),
            ));

            self::assertSame($dryRun, $result->dryRun);
            self::assertSame($result->data['diff'], $result->diff);

            $diff = self::requireMap($result->data['diff']);
            $added = self::requireList($diff['added']);
            $addedByName = [];
            foreach ($added as $entry) {
                $entryMap = self::requireMap($entry);
                self::assertIsString($entryMap['name']);
                $addedByName[$entryMap['name']] = $entryMap;
            }

            // Empty settings and constraints remain empty stdClass instances and serialize to JSON {}.
            $titleStorageAfter = self::requireMap($addedByName['field.storage.content.title']['after']);
            self::assertInstanceOf(stdClass::class, $titleStorageAfter['settings']);
            self::assertSame([], get_object_vars($titleStorageAfter['settings']));

            $titleInstanceAfter = self::requireMap($addedByName['field.instance.content.article.title']['after']);
            self::assertInstanceOf(stdClass::class, $titleInstanceAfter['constraints']);
            self::assertSame([], get_object_vars($titleInstanceAfter['constraints']));

            // Non-empty settings and constraints remain accessible as PHP associative arrays.
            $bodyStorageAfter = self::requireMap($addedByName['field.storage.content.body']['after']);
            self::assertSame(['format' => 'markdown'], $bodyStorageAfter['settings']);

            $bodyInstanceAfter = self::requireMap($addedByName['field.instance.content.article.body']['after']);
            self::assertSame(['maxLength' => 5000], $bodyInstanceAfter['constraints']);

            // List default values stay JSON arrays ([] and [{"key":"value"}]) with array items decoded recursively.
            $metadataInstanceAfter = self::requireMap($addedByName['field.instance.content.article.metadata']['after']);
            self::assertSame([['key' => 'value']], $metadataInstanceAfter['default_value']);

            $tagsInstanceAfter = self::requireMap($addedByName['field.instance.content.article.tags']['after']);
            self::assertSame([], $tagsInstanceAfter['default_value']);

            // Verify raw JSON encoding of diff matches canonical schema-aware config export output.
            $encodedDiff = json_encode($result->data['diff'], JSON_THROW_ON_ERROR);
            self::assertStringContainsString('"settings":{}', $encodedDiff);
            self::assertStringContainsString('"constraints":{}', $encodedDiff);
            self::assertStringNotContainsString('"settings":[]', $encodedDiff);
            self::assertStringNotContainsString('"constraints":[]', $encodedDiff);
            self::assertStringContainsString('"default_value":[]', $encodedDiff);
            self::assertStringContainsString('"default_value":[{"key":"value"}]', $encodedDiff);

            foreach ($addedByName as $configName => $entry) {
                $after = self::requireMap($entry['after']);
                $prettyAfter = json_encode(
                    $after,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                ) . "\n";
                $canonicalExport = Canonicalizer::encodeWithSchemas(
                    Canonicalizer::decode($prettyAfter),
                    $configSchemas->schemasFor($configName),
                );
                self::assertSame($canonicalExport, $prettyAfter, sprintf('Diff payload for "%s" must match canonical export JSON.', $configName));
            }
        }

        // Verify modified diffs normalize BOTH before and after payloads (empty -> non-empty and non-empty -> empty).
        $modifyPayload = [
            'fields' => [
                [
                    'entity_type' => 'content',
                    'name' => 'title',
                    'type' => 'string',
                    'settings' => ['maxLength' => 120],
                    'instances' => [
                        [
                            'bundle' => 'article',
                            'label' => 'Title',
                            'constraints' => ['unique' => true],
                        ],
                    ],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'body',
                    'type' => 'text',
                    'settings' => [],
                    'instances' => [
                        [
                            'bundle' => 'article',
                            'label' => 'Body',
                            'constraints' => [],
                        ],
                    ],
                ],
            ],
        ];

        foreach ([true, false] as $dryRun) {
            $modifyResult = $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: $modifyPayload,
                context: new ExecutionContext($actor, $dryRun ? 'json-obj-mod-dry' : 'json-obj-mod-live', dryRun: $dryRun),
            ));

            self::assertSame($dryRun, $modifyResult->dryRun);
            $encodedModifyDiff = json_encode($modifyResult->data['diff'], JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('"settings":[]', $encodedModifyDiff);
            self::assertStringNotContainsString('"constraints":[]', $encodedModifyDiff);

            $decodedDiff = json_decode($encodedModifyDiff, false, flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $decodedDiff);
            self::assertIsArray($decodedDiff->modified);

            /** @var array<string, stdClass> $modifiedByName */
            $modifiedByName = [];
            foreach ($decodedDiff->modified as $entry) {
                self::assertInstanceOf(stdClass::class, $entry);
                self::assertIsString($entry->name);
                $modifiedByName[$entry->name] = $entry;
            }

            // title storage: before.settings = {}, after.settings = {"maxLength": 120}
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.storage.content.title']->before);
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.storage.content.title']->before->settings);
            self::assertSame([], get_object_vars($modifiedByName['field.storage.content.title']->before->settings));
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.storage.content.title']->after);
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.storage.content.title']->after->settings);
            self::assertSame(['maxLength' => 120], get_object_vars($modifiedByName['field.storage.content.title']->after->settings));

            // title instance: before.constraints = {}, after.constraints = {"unique": true}
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.instance.content.article.title']->before);
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.instance.content.article.title']->before->constraints);
            self::assertSame([], get_object_vars($modifiedByName['field.instance.content.article.title']->before->constraints));
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.instance.content.article.title']->after);
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.instance.content.article.title']->after->constraints);
            self::assertSame(['unique' => true], get_object_vars($modifiedByName['field.instance.content.article.title']->after->constraints));

            // body storage: before.settings = {"format": "markdown"}, after.settings = {}
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.storage.content.body']->before);
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.storage.content.body']->before->settings);
            self::assertSame(['format' => 'markdown'], get_object_vars($modifiedByName['field.storage.content.body']->before->settings));
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.storage.content.body']->after);
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.storage.content.body']->after->settings);
            self::assertSame([], get_object_vars($modifiedByName['field.storage.content.body']->after->settings));

            // body instance: before.constraints = {"maxLength": 5000}, after.constraints = {}
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.instance.content.article.body']->before);
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.instance.content.article.body']->before->constraints);
            self::assertSame(['maxLength' => 5000], get_object_vars($modifiedByName['field.instance.content.article.body']->before->constraints));
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.instance.content.article.body']->after);
            self::assertInstanceOf(stdClass::class, $modifiedByName['field.instance.content.article.body']->after->constraints);
            self::assertSame([], get_object_vars($modifiedByName['field.instance.content.article.body']->after->constraints));
        }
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

    /**
     * @return list<mixed>
     */
    private static function requireList(mixed $value): array
    {
        self::assertIsArray($value);
        self::assertTrue(array_is_list($value));

        return $value;
    }
}
