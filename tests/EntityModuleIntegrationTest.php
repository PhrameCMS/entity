<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Event\EventSubscription;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Entity\Contract\EntityFieldIndexInterface;
use PhrameCms\Entity\Contract\EntityReferenceIndexInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Event\EntityPostDeleteEvent;
use PhrameCms\Entity\Event\EntityPostSaveEvent;
use PhrameCms\Entity\Event\EntityPreDeleteEvent;
use PhrameCms\Entity\Event\EntityPreSaveEvent;
use PhrameCms\Entity\Event\EntityTransitionedEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\EntityReferencedException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Entity\Tests\Support\AllowAllPolicyTestModule;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use stdClass;

final class EntityModuleIntegrationTest extends TestCase
{
    public function testModuleMetadataAndContainerWiring(): void
    {
        $entityModule = new EntityModule();
        self::assertSame('phrame.entity', $entityModule->name());
        self::assertSame(['phrame.database', 'phrame.config'], $entityModule->dependencies());

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            $entityModule,
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        $container = $kernel->container();

        $fieldTypes = $container->tagged(FieldTypeInterface::SERVICE_TAG);
        self::assertCount(12, $fieldTypes);

        $fieldTypeRegistry = $container->get(FieldTypeRegistryInterface::class);
        self::assertInstanceOf(FieldTypeRegistryInterface::class, $fieldTypeRegistry);
        self::assertCount(12, $fieldTypeRegistry->all());
        self::assertTrue($fieldTypeRegistry->has('url'));
        self::assertTrue($fieldTypeRegistry->has('email'));
        self::assertTrue($fieldTypeRegistry->has('color'));

        $schemaProviders = $container->tagged(ConfigSchemaProviderInterface::SERVICE_TAG);
        self::assertCount(4, $schemaProviders);

        $operationRegistry = $container->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $operationRegistry);

        $expectedOperations = [
            'entity.schema',
            'entity_type.create',
            'entity_type.delete',
            'bundle.create',
            'bundle.delete',
            'field_storage.create',
            'field_storage.delete',
            'field_instance.attach',
            'field_instance.detach',
            'schema.apply',
            'entity.list',
            'entity.get',
            'entity.create',
            'entity.update',
            'entity.delete',
            'entity.references',
            'entity.revisions',
            'entity.transition',
            'entity.upsert',
            'entity.batch_create',
        ];
        foreach ($expectedOperations as $operationName) {
            self::assertTrue($operationRegistry->has($operationName), sprintf('Missing operation "%s".', $operationName));
        }

        $referenceIndex = $container->get(EntityReferenceIndexInterface::class);
        self::assertInstanceOf(EntityReferenceIndexInterface::class, $referenceIndex);

        $fieldIndex = $container->get(EntityFieldIndexInterface::class);
        self::assertInstanceOf(EntityFieldIndexInterface::class, $fieldIndex);

        $installer = $container->get(EntitySchemaInstaller::class);
        self::assertInstanceOf(EntitySchemaInstaller::class, $installer);
        self::assertTrue($installer->isInstalled());

        // ConfigManager automatically discovers the 4 tagged ConfigSchemaProviderInterface services.
        $configManager = $container->get(ConfigManager::class);
        self::assertInstanceOf(ConfigManager::class, $configManager);

        $this->expectException(ConfigValidationException::class);
        $configManager->set('entity.type.invalid', ['id' => 'INVALID_UPPERCASE'], 'admin');
    }

    public function testCustomTaggedFieldTypeIsDiscoveredAndInvalidTagThrows(): void
    {
        $customFieldType = new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'custom_code';
            }

            public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
            {
                return ['type' => 'string'];
            }

            public function validate(mixed $value, FieldStorageDefinition $storage, FieldInstanceDefinition $instance): ValidationResult
            {
                return ValidationResult::valid();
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

        $customModule = new class ($customFieldType) implements ModuleInterface {
            public function __construct(private FieldTypeInterface $fieldType) {}

            public function name(): string
            {
                return 'test.custom_field_type';
            }

            public function dependencies(): array
            {
                return ['phrame.entity'];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.custom_code_field_type',
                    fn(): FieldTypeInterface => $this->fieldType,
                    [FieldTypeInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            $customModule,
        ]);
        $kernel->boot();

        $registry = $kernel->container()->get(FieldTypeRegistryInterface::class);
        self::assertInstanceOf(FieldTypeRegistryInterface::class, $registry);
        self::assertTrue($registry->has('custom_code'));
        self::assertCount(13, $registry->all());

        // Invalid tagged service should throw EntityException when FieldTypeRegistry is resolved.
        $brokenModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.broken_field_type';
            }

            public function dependencies(): array
            {
                return ['phrame.entity'];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('test.broken', static fn(): stdClass => new stdClass(), [FieldTypeInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $brokenKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            $brokenModule,
        ]);
        $brokenKernel->boot();

        try {
            $brokenKernel->container()->get(FieldTypeRegistryInterface::class);
            self::fail('Expected ContainerException wrapping EntityException.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(EntityException::class, $e->getPrevious());
        }
    }

    public function testEndToEndKernelSchemaAndContentLifecycleWithDryRun(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $auditModule = new class ($auditLogger) implements ModuleInterface {
            public function __construct(private InMemoryAuditLogger $logger) {}

            public function name(): string
            {
                return 'test.audit';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(AuditLoggerInterface::class, fn(): AuditLoggerInterface => $this->logger);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            $auditModule,
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        $actor = $this->createActor('agent_1', ActorType::Agent);

        // 1. Dry-run entity_type.create does not mutate config.
        $typeDryRun = $bus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'node', 'label' => 'Content'],
            context: new ExecutionContext($actor, 'corr-1', dryRun: true),
        ));
        self::assertTrue($typeDryRun->dryRun);
        $typeDiff = self::requireMap($typeDryRun->diff);
        self::assertNull($typeDiff['before']);
        self::assertSame('node', self::requireMap($typeDiff['after'])['id']);

        $schemaEmpty = $bus->execute(new OperationRequest(
            operation: 'entity.schema',
            input: [],
            context: new ExecutionContext($actor, 'corr-2'),
        ));
        self::assertSame([], $schemaEmpty->data['schemas']);

        // Create entity type live.
        $typeLive = $bus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'node', 'label' => 'Content', 'description' => 'Primary content'],
            context: new ExecutionContext($actor, 'corr-3'),
        ));
        self::assertFalse($typeLive->dryRun);
        self::assertTrue($typeLive->data['changed']);
        self::assertNotNull($typeLive->afterHash);

        // 2. Dry-run and live bundle.create for "article".
        $bundleDryRun = $bus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'],
            context: new ExecutionContext($actor, 'corr-4', dryRun: true),
        ));
        self::assertTrue($bundleDryRun->dryRun);
        self::assertNull(self::requireMap($bundleDryRun->diff)['before']);

        $nodeSchemas = self::requireMap(
            $bus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: ['entity_type' => 'node'],
                context: new ExecutionContext($actor, 'corr-5'),
            ))->data['schemas'],
        );
        self::assertSame([], $nodeSchemas['node']);

        $bundleLive = $bus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: [
                'entity_type' => 'node',
                'id' => 'article',
                'label' => 'Article',
                'description' => 'News articles',
                'default_state' => 'draft',
            ],
            context: new ExecutionContext($actor, 'corr-6'),
        ));
        self::assertFalse($bundleLive->dryRun);
        self::assertTrue($bundleLive->data['changed']);

        // 3. Create field storages (with dry-run check first on "title").
        $storageDryRun = $bus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'],
            context: new ExecutionContext($actor, 'corr-7', dryRun: true),
        ));
        self::assertTrue($storageDryRun->dryRun);
        self::assertNull(self::requireMap($storageDryRun->diff)['before']);

        $bus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'],
            context: new ExecutionContext($actor, 'corr-8'),
        ));
        $bus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: ['entity_type' => 'node', 'name' => 'body', 'type' => 'text'],
            context: new ExecutionContext($actor, 'corr-9'),
        ));
        $bus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: ['entity_type' => 'node', 'name' => 'tags', 'type' => 'string', 'cardinality' => -1],
            context: new ExecutionContext($actor, 'corr-10'),
        ));

        // 4. Attach field instances (dry-run first on "title").
        $attachDryRun = $bus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'title',
                'label' => 'Title',
                'required' => true,
            ],
            context: new ExecutionContext($actor, 'corr-11', dryRun: true),
        ));
        self::assertTrue($attachDryRun->dryRun);

        $bus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'title',
                'label' => 'Title',
                'required' => true,
                'constraints' => ['minLength' => 3],
            ],
            context: new ExecutionContext($actor, 'corr-12'),
        ));
        $bus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'body',
                'label' => 'Body',
                'required' => false,
            ],
            context: new ExecutionContext($actor, 'corr-13'),
        ));
        $bus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'tags',
                'label' => 'Tags',
                'default_value' => ['news'],
            ],
            context: new ExecutionContext($actor, 'corr-14'),
        ));

        // 5. Inspect compiled schema via entity.schema.
        $schemaResult = $bus->execute(new OperationRequest(
            operation: 'entity.schema',
            input: ['entity_type' => 'node', 'bundle' => 'article'],
            context: new ExecutionContext($actor, 'corr-15'),
        ));
        $compiled = self::requireStringMap($schemaResult->data['schema']);
        self::assertSame('Article', $compiled['title']);
        self::assertSame(['title'], $compiled['required']);
        $compiledProperties = self::requireMap($compiled['properties']);
        self::assertArrayHasKey('title', $compiledProperties);
        self::assertArrayHasKey('body', $compiledProperties);
        self::assertArrayHasKey('tags', $compiledProperties);

        // Validate real payload against compiled schema via Core's SchemaValidatorInterface.
        $validator = $kernel->container()->get(SchemaValidatorInterface::class);
        self::assertInstanceOf(SchemaValidatorInterface::class, $validator);
        self::assertTrue($validator->validate(['title' => 'Hello World', 'body' => 'Content'], $compiled)->isValid());

        // 6. Dry-run content creation — must validate & preview diff without writing to DB.
        $createDryRun = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'fields' => ['title' => 'Draft Preview', 'body' => 'Preview body'],
                'log_message' => 'Dry run preview',
            ],
            context: new ExecutionContext($actor, 'corr-16', dryRun: true),
        ));
        self::assertTrue($createDryRun->dryRun);
        $createDiff = self::requireMap($createDryRun->diff);
        self::assertNull($createDiff['before']);
        $createAfter = self::requireMap($createDiff['after']);
        self::assertSame('draft', $createAfter['state']);
        self::assertSame(['news'], self::requireMap($createAfter['fields'])['tags']);

        $listBeforeCreate = $bus->execute(new OperationRequest(
            operation: 'entity.list',
            input: ['entity_type' => 'node', 'bundle' => 'article'],
            context: new ExecutionContext($actor, 'corr-17'),
        ));
        self::assertSame(0, $listBeforeCreate->data['total']);

        // 7. Create article live.
        $created = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'fields' => ['title' => 'Launch Day', 'body' => 'Initial body'],
                'log_message' => 'Initial draft',
            ],
            context: new ExecutionContext($actor, 'corr-18'),
        ));
        self::assertFalse($created->dryRun);
        $entityId = $created->target;
        self::assertIsString($entityId);
        self::assertSame('draft', self::requireMap($created->data['entity'])['state']);

        // Get entity.
        $fetched = $bus->execute(new OperationRequest(
            operation: 'entity.get',
            input: ['id' => $entityId],
            context: new ExecutionContext($actor, 'corr-19'),
        ));
        $fetchedEntity = self::requireMap($fetched->data['entity']);
        self::assertSame('Launch Day', self::requireMap($fetchedEntity['fields'])['title']);

        // 8. Dry-run entity.update then live update.
        $updateDryRun = $bus->execute(new OperationRequest(
            operation: 'entity.update',
            input: [
                'id' => $entityId,
                'fields' => ['title' => 'Updated Title'],
                'log_message' => 'Dry run update',
            ],
            context: new ExecutionContext($actor, 'corr-20', dryRun: true),
        ));
        self::assertTrue($updateDryRun->dryRun);
        $updateDiff = self::requireMap($updateDryRun->diff);
        self::assertSame('Launch Day', self::requireMap(self::requireMap($updateDiff['before'])['fields'])['title']);
        self::assertSame('Updated Title', self::requireMap(self::requireMap($updateDiff['after'])['fields'])['title']);

        // Verify live record untouched after dry-run.
        $liveAfterDryUpdate = $bus->execute(new OperationRequest('entity.get', ['id' => $entityId], new ExecutionContext($actor, 'corr-21')));
        self::assertSame('Launch Day', self::requireMap(self::requireMap($liveAfterDryUpdate->data['entity'])['fields'])['title']);

        $updated = $bus->execute(new OperationRequest(
            operation: 'entity.update',
            input: [
                'id' => $entityId,
                'fields' => ['title' => 'Updated Title', 'tags' => ['cms', 'php']],
                'log_message' => 'Refined title and tags',
            ],
            context: new ExecutionContext($actor, 'corr-22'),
        ));
        self::assertFalse($updated->dryRun);
        $updatedFields = self::requireMap(self::requireMap($updated->data['entity'])['fields']);
        self::assertSame('Updated Title', $updatedFields['title']);
        self::assertSame(['cms', 'php'], $updatedFields['tags']);

        // 9. Dry-run transition then live transitions (draft -> in_review -> published).
        $transitionDryRun = $bus->execute(new OperationRequest(
            operation: 'entity.transition',
            input: ['id' => $entityId, 'state' => 'in_review', 'log_message' => 'Submit for review'],
            context: new ExecutionContext($actor, 'corr-23', dryRun: true),
        ));
        self::assertTrue($transitionDryRun->dryRun);
        $transitionDiff = self::requireMap($transitionDryRun->diff);
        self::assertSame('draft', self::requireMap($transitionDiff['before'])['state']);
        self::assertSame('in_review', self::requireMap($transitionDiff['after'])['state']);

        $bus->execute(new OperationRequest(
            operation: 'entity.transition',
            input: ['id' => $entityId, 'state' => 'in_review', 'log_message' => 'Ready for editorial review'],
            context: new ExecutionContext($actor, 'corr-24'),
        ));
        $published = $bus->execute(new OperationRequest(
            operation: 'entity.transition',
            input: ['id' => $entityId, 'state' => 'published', 'log_message' => 'Approved and published'],
            context: new ExecutionContext($actor, 'corr-25'),
        ));
        self::assertSame('published', self::requireMap($published->data['entity'])['state']);

        // Inspect revisions (newest-first: published, in_review, update, create).
        $revisionsResult = $bus->execute(new OperationRequest(
            operation: 'entity.revisions',
            input: ['id' => $entityId],
            context: new ExecutionContext($actor, 'corr-26'),
        ));
        self::assertSame(4, $revisionsResult->data['count']);
        $revisions = self::requireMap($revisionsResult->data['revisions']);
        self::assertSame('published', self::requireMap($revisions[0])['state']);
        self::assertSame('Approved and published', self::requireMap($revisions[0])['log_message']);
        self::assertSame('in_review', self::requireMap($revisions[1])['state']);
        self::assertSame('draft', self::requireMap($revisions[2])['state']);
        self::assertSame('Refined title and tags', self::requireMap($revisions[2])['log_message']);
        self::assertSame('draft', self::requireMap($revisions[3])['state']);
        self::assertSame('Initial draft', self::requireMap($revisions[3])['log_message']);

        // List published entities.
        $listed = $bus->execute(new OperationRequest(
            operation: 'entity.list',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'state' => 'published',
                'filters' => ['title' => 'Updated Title'],
            ],
            context: new ExecutionContext($actor, 'corr-27'),
        ));
        self::assertSame(1, $listed->data['total']);

        // 10. Dry-run delete then live delete.
        $deleteDryRun = $bus->execute(new OperationRequest(
            operation: 'entity.delete',
            input: ['id' => $entityId],
            context: new ExecutionContext($actor, 'corr-28', dryRun: true),
        ));
        self::assertTrue($deleteDryRun->dryRun);
        self::assertFalse($deleteDryRun->data['deleted']);
        $deleteDiff = self::requireMap($deleteDryRun->diff);
        self::assertNull($deleteDiff['after']);
        self::assertSame('published', self::requireMap($deleteDiff['before'])['state']);

        $deleted = $bus->execute(new OperationRequest(
            operation: 'entity.delete',
            input: ['id' => $entityId],
            context: new ExecutionContext($actor, 'corr-29'),
        ));
        self::assertFalse($deleted->dryRun);
        self::assertTrue($deleted->data['deleted']);

        // Audit records were emitted with dry-run flags and hashes.
        $auditRecords = $auditLogger->all();
        self::assertNotEmpty($auditRecords);
        $lastRecord = $auditRecords[count($auditRecords) - 1];
        self::assertInstanceOf(AuditRecord::class, $lastRecord);
        self::assertSame('entity.delete', $lastRecord->operation);
        self::assertSame($entityId, $lastRecord->target);
        self::assertNotNull($lastRecord->beforeHash);
        self::assertNull($lastRecord->afterHash);

        $this->expectException(EntityNotFoundException::class);
        $bus->execute(new OperationRequest(
            operation: 'entity.get',
            input: ['id' => $entityId],
            context: new ExecutionContext($actor, 'corr-30'),
        ));
    }

    public function testCompositeLabelTemplateEndToEndThroughBundleCreateAndEntityOperations(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $actor = $this->createActor('agent_labels', ActorType::Agent);

        // 1. Setup entity type, bundle with label_template, and fields
        $bus->execute(new OperationRequest(
            'entity_type.create',
            ['id' => 'directory', 'label' => 'Directory'],
            new ExecutionContext($actor, 'lbl-1'),
        ));

        $bundleCreated = $bus->execute(new OperationRequest(
            'bundle.create',
            [
                'entity_type' => 'directory',
                'id' => 'person',
                'label' => 'Person',
                'label_template' => '{first_name} {last_name}',
            ],
            new ExecutionContext($actor, 'lbl-2'),
        ));
        self::assertSame('{first_name} {last_name}', self::requireMap($bundleCreated->data['bundle'])['label_template']);

        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'directory', 'name' => 'first_name', 'type' => 'string'], new ExecutionContext($actor, 'lbl-3')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'directory', 'name' => 'last_name', 'type' => 'string'], new ExecutionContext($actor, 'lbl-4')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'directory', 'bundle' => 'person', 'field_name' => 'first_name', 'label' => 'First Name'], new ExecutionContext($actor, 'lbl-5')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'directory', 'bundle' => 'person', 'field_name' => 'last_name', 'label' => 'Last Name'], new ExecutionContext($actor, 'lbl-6')));

        // 2. Compiled schema exposes x-phrame-label-template
        $schemaResult = $bus->execute(new OperationRequest(
            'entity.schema',
            ['entity_type' => 'directory', 'bundle' => 'person'],
            new ExecutionContext($actor, 'lbl-7'),
        ));
        self::assertSame('{first_name} {last_name}', self::requireMap($schemaResult->data['schema'])['x-phrame-label-template']);

        // 3. Dry-run and live entity.create compute displayLabel from bundle label_template
        $dryCreate = $bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'directory',
                'bundle' => 'person',
                'id' => 'per_ada',
                'fields' => ['first_name' => 'Ada', 'last_name' => 'Lovelace'],
            ],
            new ExecutionContext($actor, 'lbl-8', dryRun: true),
        ));
        self::assertSame('Ada Lovelace', self::requireMap($dryCreate->data['entity'])['display_label']);

        $created = $bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'directory',
                'bundle' => 'person',
                'id' => 'per_ada',
                'fields' => ['first_name' => 'Ada', 'last_name' => 'Lovelace'],
            ],
            new ExecutionContext($actor, 'lbl-9'),
        ));
        self::assertSame('Ada Lovelace', self::requireMap($created->data['entity'])['display_label']);

        // Create second person with only first_name populated
        $bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'directory',
                'bundle' => 'person',
                'id' => 'per_cher',
                'fields' => ['first_name' => 'Cher'],
            ],
            new ExecutionContext($actor, 'lbl-10'),
        ));

        // 4. entity.get and entity.list emit displayLabel reflecting labelTemplate
        $fetched = $bus->execute(new OperationRequest('entity.get', ['id' => 'per_ada'], new ExecutionContext($actor, 'lbl-11')));
        self::assertSame('Ada Lovelace', self::requireMap($fetched->data['entity'])['display_label']);

        $listed = $bus->execute(new OperationRequest(
            'entity.list',
            ['entity_type' => 'directory', 'bundle' => 'person', 'sort' => [['field' => 'id', 'direction' => 'asc']]],
            new ExecutionContext($actor, 'lbl-12'),
        ));
        $items = self::requireMap($listed->data['items']);
        self::assertSame('Ada Lovelace', self::requireMap($items[0])['display_label']);
        self::assertSame('Cher', self::requireMap($items[1])['display_label']);

        // 5. Dry-run and live entity.update reflect updated display_label
        $dryUpdate = $bus->execute(new OperationRequest(
            'entity.update',
            ['id' => 'per_ada', 'fields' => ['last_name' => 'Byron']],
            new ExecutionContext($actor, 'lbl-13', dryRun: true),
        ));
        self::assertSame('Ada Byron', self::requireMap($dryUpdate->data['entity'])['display_label']);

        $liveUpdate = $bus->execute(new OperationRequest(
            'entity.update',
            ['id' => 'per_ada', 'fields' => ['last_name' => 'Byron']],
            new ExecutionContext($actor, 'lbl-14'),
        ));
        self::assertSame('Ada Byron', self::requireMap($liveUpdate->data['entity'])['display_label']);

        // 6. Update bundle label_template to include {state} and verify entity.transition (dry-run + live)
        $bundleUpdated = $bus->execute(new OperationRequest(
            'bundle.create',
            [
                'entity_type' => 'directory',
                'id' => 'person',
                'label' => 'Person',
                'label_template' => '{first_name} {last_name} ({state})',
            ],
            new ExecutionContext($actor, 'lbl-15'),
        ));
        self::assertTrue($bundleUpdated->data['changed']);
        self::assertSame('{first_name} {last_name} ({state})', self::requireMap($bundleUpdated->data['bundle'])['label_template']);

        $dryTransition = $bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => 'per_ada', 'state' => 'published'],
            new ExecutionContext($actor, 'lbl-16', dryRun: true),
        ));
        self::assertSame('Ada Byron (published)', self::requireMap($dryTransition->data['entity'])['display_label']);

        $liveTransition = $bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => 'per_ada', 'state' => 'published'],
            new ExecutionContext($actor, 'lbl-17'),
        ));
        self::assertSame('Ada Byron (published)', self::requireMap($liveTransition->data['entity'])['display_label']);

        // 7. Clear label_template back to null via bundle.create -> schema omits x-phrame-label-template and entities fall back to id
        $bundleCleared = $bus->execute(new OperationRequest(
            'bundle.create',
            [
                'entity_type' => 'directory',
                'id' => 'person',
                'label' => 'Person',
                'label_template' => null,
            ],
            new ExecutionContext($actor, 'lbl-18'),
        ));
        self::assertTrue($bundleCleared->data['changed']);
        self::assertArrayNotHasKey('label_template', self::requireMap($bundleCleared->data['bundle']));

        $clearedSchema = $bus->execute(new OperationRequest(
            'entity.schema',
            ['entity_type' => 'directory', 'bundle' => 'person'],
            new ExecutionContext($actor, 'lbl-19'),
        ));
        self::assertArrayNotHasKey('x-phrame-label-template', self::requireMap($clearedSchema->data['schema']));

        $fetchedFallback = $bus->execute(new OperationRequest('entity.get', ['id' => 'per_ada'], new ExecutionContext($actor, 'lbl-20')));
        self::assertSame('per_ada', self::requireMap($fetchedFallback->data['entity'])['display_label']);
    }

    public function testReferentialIntegrityDeleteProtectionAndEntityReferencesEndToEnd(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $actor = $this->createActor('agent_refs', ActorType::Agent);

        // 1. Setup taxonomy_term.topic, content.article, and directory.person (with custom label_template)
        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy_term', 'label' => 'Taxonomy'], new ExecutionContext($actor, 'r-1')));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy_term', 'id' => 'topic', 'label' => 'Topic'], new ExecutionContext($actor, 'r-2')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'taxonomy_term', 'name' => 'name', 'type' => 'string'], new ExecutionContext($actor, 'r-3')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'taxonomy_term', 'bundle' => 'topic', 'field_name' => 'name', 'label' => 'Name', 'required' => true], new ExecutionContext($actor, 'r-4')));

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], new ExecutionContext($actor, 'r-5')));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($actor, 'r-6')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'content', 'name' => 'title', 'type' => 'string'], new ExecutionContext($actor, 'r-7')));
        $bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'content',
                'name' => 'topics',
                'type' => 'entity_reference',
                'cardinality' => -1,
                'settings' => ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['topic']],
            ],
            new ExecutionContext($actor, 'r-8'),
        ));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($actor, 'r-9')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'topics', 'label' => 'Topics'], new ExecutionContext($actor, 'r-10')));

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'directory', 'label' => 'Directory'], new ExecutionContext($actor, 'r-11')));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'directory', 'id' => 'person', 'label' => 'Person', 'label_template' => '{first_name} {last_name}'], new ExecutionContext($actor, 'r-12')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'directory', 'name' => 'first_name', 'type' => 'string'], new ExecutionContext($actor, 'r-13')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'directory', 'name' => 'last_name', 'type' => 'string'], new ExecutionContext($actor, 'r-14')));
        $bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'directory',
                'name' => 'specialty',
                'type' => 'entity_reference',
                'cardinality' => 1,
                'settings' => ['target_entity_type' => 'taxonomy_term', 'target_bundles' => ['topic']],
            ],
            new ExecutionContext($actor, 'r-15'),
        ));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'directory', 'bundle' => 'person', 'field_name' => 'first_name', 'label' => 'First Name', 'required' => true], new ExecutionContext($actor, 'r-16')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'directory', 'bundle' => 'person', 'field_name' => 'last_name', 'label' => 'Last Name'], new ExecutionContext($actor, 'r-17')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'directory', 'bundle' => 'person', 'field_name' => 'specialty', 'label' => 'Specialty'], new ExecutionContext($actor, 'r-18')));

        // 2. Create two topics and two referencing entities
        $bus->execute(new OperationRequest('entity.create', ['entity_type' => 'taxonomy_term', 'bundle' => 'topic', 'id' => 'topic_php', 'fields' => ['name' => 'PHP']], new ExecutionContext($actor, 'r-19')));
        $bus->execute(new OperationRequest('entity.create', ['entity_type' => 'taxonomy_term', 'bundle' => 'topic', 'id' => 'topic_ai', 'fields' => ['name' => 'AI']], new ExecutionContext($actor, 'r-20')));

        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'art_launch', 'state' => 'published', 'fields' => ['title' => 'Launch Post', 'topics' => ['topic_php', 'topic_ai']]],
            new ExecutionContext($actor, 'r-21'),
        ));
        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'directory', 'bundle' => 'person', 'id' => 'per_ada', 'fields' => ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'specialty' => 'topic_php']],
            new ExecutionContext($actor, 'r-22'),
        ));

        // 3. Inspect reverse references via entity.references (full & limited)
        $refsFull = $bus->execute(new OperationRequest('entity.references', ['id' => 'topic_php'], new ExecutionContext($actor, 'r-23')));
        self::assertFalse($refsFull->dryRun);
        self::assertSame('topic_php', $refsFull->target);
        self::assertSame('topic_php', $refsFull->data['target_id']);
        self::assertSame(2, $refsFull->data['count']);
        $refItems = self::requireMap($refsFull->data['references']);
        self::assertCount(2, $refItems);
        self::assertSame([
            'source_id' => 'art_launch',
            'source_entity_type' => 'content',
            'source_bundle' => 'article',
            'source_display_label' => 'Launch Post',
            'source_state' => 'published',
            'field_name' => 'topics',
        ], $refItems[0]);
        self::assertSame([
            'source_id' => 'per_ada',
            'source_entity_type' => 'directory',
            'source_bundle' => 'person',
            'source_display_label' => 'Ada Lovelace',
            'source_state' => 'draft',
            'field_name' => 'specialty',
        ], $refItems[1]);

        $refsLimited = $bus->execute(new OperationRequest('entity.references', ['id' => 'topic_php', 'limit' => 1], new ExecutionContext($actor, 'r-24')));
        self::assertSame(2, $refsLimited->data['count']);
        self::assertSame(0, $refsLimited->data['redacted_count']);
        self::assertCount(1, self::requireMap($refsLimited->data['references']));

        // 4. entity.delete in dryRun: true MUST block with EntityReferencedException carrying count & displayLabels!
        try {
            $bus->execute(new OperationRequest('entity.delete', ['id' => 'topic_php'], new ExecutionContext($actor, 'r-25', dryRun: true)));
            self::fail('Expected EntityReferencedException on dry-run delete.');
        } catch (EntityReferencedException $e) {
            self::assertSame('topic_php', $e->targetId);
            self::assertSame(2, $e->referenceCount);
            self::assertCount(2, $e->references);
            self::assertSame('Launch Post', $e->references[0]->sourceDisplayLabel);
            self::assertSame('Ada Lovelace', $e->references[1]->sourceDisplayLabel);
            self::assertStringContainsString('still referenced by 2 entity(ies)', $e->getMessage());
            self::assertStringContainsString('Launch Post', $e->getMessage());
            self::assertStringContainsString('Ada Lovelace', $e->getMessage());
        }

        // 5. entity.delete live without force MUST also block and keep entity intact
        try {
            $bus->execute(new OperationRequest('entity.delete', ['id' => 'topic_php'], new ExecutionContext($actor, 'r-26')));
            self::fail('Expected EntityReferencedException on live delete without force.');
        } catch (EntityReferencedException $e) {
            self::assertSame(2, $e->referenceCount);
        }

        // Target still exists!
        $stillThere = $bus->execute(new OperationRequest('entity.get', ['id' => 'topic_php'], new ExecutionContext($actor, 'r-27')));
        self::assertSame('topic_php', self::requireMap($stillThere->data['entity'])['id']);

        // 6. entity.delete with force: true in dryRun: true previews deletion with metadata and does NOT delete
        $dryForceDelete = $bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => 'topic_php', 'force' => true],
            new ExecutionContext($actor, 'r-28', dryRun: true),
        ));
        self::assertTrue($dryForceDelete->dryRun);
        self::assertFalse($dryForceDelete->data['deleted']);
        self::assertTrue($dryForceDelete->data['forced']);
        self::assertSame(2, $dryForceDelete->data['referenced_by_count']);

        // Target still exists after dry-run force delete!
        $bus->execute(new OperationRequest('entity.get', ['id' => 'topic_php'], new ExecutionContext($actor, 'r-29')));

        // 7. entity.delete live with force: true deletes cleanly and returns referenced_by_count & forced: true
        $liveForceDelete = $bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => 'topic_php', 'force' => true],
            new ExecutionContext($actor, 'r-30'),
        ));
        self::assertFalse($liveForceDelete->dryRun);
        self::assertTrue($liveForceDelete->data['deleted']);
        self::assertTrue($liveForceDelete->data['forced']);
        self::assertSame(2, $liveForceDelete->data['referenced_by_count']);

        // 8. Deleting art_launch removes its reference to topic_ai so topic_ai can be deleted without force!
        $artDelete = $bus->execute(new OperationRequest('entity.delete', ['id' => 'art_launch'], new ExecutionContext($actor, 'r-31')));
        self::assertTrue($artDelete->data['deleted']);
        self::assertFalse($artDelete->data['forced']);
        self::assertSame(0, $artDelete->data['referenced_by_count']);

        $aiRefsAfterArtDelete = $bus->execute(new OperationRequest('entity.references', ['id' => 'topic_ai'], new ExecutionContext($actor, 'r-32')));
        self::assertSame(0, $aiRefsAfterArtDelete->data['count']);
        self::assertSame([], $aiRefsAfterArtDelete->data['references']);

        $aiDelete = $bus->execute(new OperationRequest('entity.delete', ['id' => 'topic_ai'], new ExecutionContext($actor, 'r-33')));
        self::assertTrue($aiDelete->data['deleted']);
        self::assertFalse($aiDelete->data['forced']);
        self::assertSame(0, $aiDelete->data['referenced_by_count']);
    }

    public function testEventSubscriberReceivesAllFiveLifecycleEventsEndToEndAndDryRunEmitsNone(): void
    {
        $subscriber = new class implements EventSubscriberInterface {
            /** @var list<object> */
            private array $events = [];

            /**
             * @return list<object>
             */
            public function events(): array
            {
                return $this->events;
            }

            public function eventAt(int $index): object
            {
                return $this->events[$index];
            }

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(EntityPreSaveEvent::class, 'onPreSave'),
                    new EventSubscription(EntityPostSaveEvent::class, 'onPostSave'),
                    new EventSubscription(EntityTransitionedEvent::class, 'onTransitioned'),
                    new EventSubscription(EntityPreDeleteEvent::class, 'onPreDelete'),
                    new EventSubscription(EntityPostDeleteEvent::class, 'onPostDelete'),
                ];
            }

            public function onPreSave(EntityPreSaveEvent $event): void
            {
                $this->events[] = $event;

                if ($event->isNew && !isset($event->fields['slug']) && is_string($event->fields['title'] ?? null)) {
                    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', trim($event->fields['title'])) ?? '');
                    $event->setField('slug', trim($slug, '-'));
                }
            }

            public function onPostSave(EntityPostSaveEvent $event): void
            {
                $this->events[] = $event;
            }

            public function onTransitioned(EntityTransitionedEvent $event): void
            {
                $this->events[] = $event;
            }

            public function onPreDelete(EntityPreDeleteEvent $event): void
            {
                $this->events[] = $event;
            }

            public function onPostDelete(EntityPostDeleteEvent $event): void
            {
                $this->events[] = $event;
            }
        };

        $subscriberModule = new class ($subscriber) implements ModuleInterface {
            public function __construct(private EventSubscriberInterface $subscriber) {}

            public function name(): string
            {
                return 'test.entity_lifecycle_subscriber';
            }

            public function dependencies(): array
            {
                return [EntityModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.entity_lifecycle_subscriber.listener',
                    fn(): EventSubscriberInterface => $this->subscriber,
                    [EventSubscriberInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            $subscriberModule,
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $actor = $this->createActor('agent_events', ActorType::Agent);

        // Setup node.article schema with required title + required slug
        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($actor, 'ev-1')));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($actor, 'ev-2')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($actor, 'ev-3')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'slug', 'type' => 'slug'], new ExecutionContext($actor, 'ev-4')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($actor, 'ev-5')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'slug', 'label' => 'Slug', 'required' => true], new ExecutionContext($actor, 'ev-6')));

        // 1. Dry-run create MUST NOT emit any lifecycle events
        $dryCreate = $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Dry Run', 'slug' => 'dry-run']],
            new ExecutionContext($actor, 'ev-7', dryRun: true),
        ));
        self::assertTrue($dryCreate->dryRun);
        self::assertCount(0, $subscriber->events());

        // 2. Live create (slug omitted -> auto-generated by EntityPreSaveEvent subscriber!)
        $created = $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_ev_1', 'fields' => ['title' => 'Event Bus Launch']],
            new ExecutionContext($actor, 'ev-8'),
        ));
        self::assertSame('event-bus-launch', self::requireMap(self::requireMap($created->data['entity'])['fields'])['slug']);
        self::assertCount(2, $subscriber->events());
        $e0 = $subscriber->eventAt(0);
        self::assertInstanceOf(EntityPreSaveEvent::class, $e0);
        self::assertTrue($e0->isNew);
        $e1 = $subscriber->eventAt(1);
        self::assertInstanceOf(EntityPostSaveEvent::class, $e1);
        self::assertTrue($e1->isNew);
        self::assertNull($e1->previousRecord);

        // 3. Dry-run update MUST NOT emit any lifecycle events
        $bus->execute(new OperationRequest(
            'entity.update',
            ['id' => 'art_ev_1', 'fields' => ['title' => 'Dry Update']],
            new ExecutionContext($actor, 'ev-9', dryRun: true),
        ));
        self::assertCount(2, $subscriber->events());

        // 4. Live update -> PreSave + PostSave with isNew=false and previousRecord
        $bus->execute(new OperationRequest(
            'entity.update',
            ['id' => 'art_ev_1', 'fields' => ['title' => 'Live Update']],
            new ExecutionContext($actor, 'ev-10'),
        ));
        self::assertCount(4, $subscriber->events());
        $e2 = $subscriber->eventAt(2);
        self::assertInstanceOf(EntityPreSaveEvent::class, $e2);
        self::assertFalse($e2->isNew);
        self::assertNotNull($e2->previousRecord);
        $e3 = $subscriber->eventAt(3);
        self::assertInstanceOf(EntityPostSaveEvent::class, $e3);
        self::assertFalse($e3->isNew);
        self::assertNotNull($e3->previousRecord);

        // 5. Dry-run transition MUST NOT emit EntityTransitionedEvent
        $bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => 'art_ev_1', 'state' => 'published'],
            new ExecutionContext($actor, 'ev-11', dryRun: true),
        ));
        self::assertCount(4, $subscriber->events());

        // 6. Live transition -> EntityTransitionedEvent
        $bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => 'art_ev_1', 'state' => 'published'],
            new ExecutionContext($actor, 'ev-12'),
        ));
        self::assertCount(5, $subscriber->events());
        $e4 = $subscriber->eventAt(4);
        self::assertInstanceOf(EntityTransitionedEvent::class, $e4);
        self::assertSame(WorkflowState::Draft, $e4->fromState);
        self::assertSame(WorkflowState::Published, $e4->toState);
        self::assertSame('agent_events', $e4->actorId);
        self::assertSame(ActorType::Agent, $e4->actorType);

        // 7. Dry-run delete MUST NOT emit PreDelete or PostDelete
        $bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => 'art_ev_1'],
            new ExecutionContext($actor, 'ev-13', dryRun: true),
        ));
        self::assertCount(5, $subscriber->events());

        // 8. Live delete -> PreDelete + PostDelete
        $bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => 'art_ev_1'],
            new ExecutionContext($actor, 'ev-14'),
        ));
        self::assertCount(7, $subscriber->events());
        $e5 = $subscriber->eventAt(5);
        self::assertInstanceOf(EntityPreDeleteEvent::class, $e5);
        self::assertSame('art_ev_1', $e5->record->id);
        $e6 = $subscriber->eventAt(6);
        self::assertInstanceOf(EntityPostDeleteEvent::class, $e6);
        self::assertSame('art_ev_1', $e6->record->id);
    }

    public function testEntityModuleWiresRepositoryCleanlyWhenEventDispatcherIsAbsent(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton(SystemClock::class, SystemClock::class);
        $builder->alias(ClockInterface::class, SystemClock::class);
        $builder->singleton(JsonSchemaValidator::class, JsonSchemaValidator::class);
        $builder->alias(SchemaValidatorInterface::class, JsonSchemaValidator::class);

        $dbModule = new DatabaseModule('memory');
        $configModule = new ConfigModule();
        $entityModule = new EntityModule();

        $dbModule->register($builder);
        $configModule->register($builder);
        $entityModule->register($builder);

        $container = $builder->build();
        $dbModule->boot($container);
        $configModule->boot($container);
        $entityModule->boot($container);

        $repository = $container->get(EntityRepositoryInterface::class);
        self::assertInstanceOf(EntityRepositoryInterface::class, $repository);
        self::assertNull($repository->findById('missing'));
    }

    public function testSchemaInstallRunnerAutoDiscoversTaggedEntitySchemaInstaller(): void
    {
        // 1. Pre-boot container discovery verifies status() transitions from false -> installAll() -> true
        $builder = new ContainerBuilder();
        $dbModule = new DatabaseModule('memory');
        $entityModule = new EntityModule(
            entitiesTable: 'custom_entities',
            revisionsTable: 'custom_revisions',
            referencesTable: 'custom_references',
            fieldIndexTable: 'custom_field_index',
            uniqueValuesTable: 'custom_unique_values',
        );
        $dbModule->register($builder);
        $entityModule->register($builder);
        $container = $builder->build();

        $taggedInstallers = $container->tagged(SchemaInstallerInterface::SERVICE_TAG);
        $entityInstallers = array_values(array_filter(
            $taggedInstallers,
            static fn(mixed $installer): bool => $installer instanceof EntitySchemaInstaller,
        ));
        self::assertCount(1, $entityInstallers);

        $runner = $container->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $runner);

        $expectedCustomTables = [
            'custom_entities',
            'custom_revisions',
            'custom_references',
            'custom_field_index',
            'custom_unique_values',
        ];

        $beforeStatus = $runner->status();
        self::assertArrayHasKey(EntityModule::NAME, $beforeStatus);
        self::assertFalse($beforeStatus[EntityModule::NAME]['installed']);
        self::assertSame($expectedCustomTables, $beforeStatus[EntityModule::NAME]['tables']);

        $report = $runner->installAll();
        self::assertContains(EntityModule::NAME, $report->installers);
        self::assertSame($expectedCustomTables, $report->tablesByInstaller[EntityModule::NAME]);

        $afterStatus = $runner->status();
        self::assertTrue($afterStatus[EntityModule::NAME]['installed']);

        // Idempotent re-run via SchemaInstallRunner
        $secondReport = $runner->installAll();
        self::assertSame($report->toArray(), $secondReport->toArray());

        // 2. Full Kernel boot discovers EntitySchemaInstaller and reports installed status
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        $kernelRunner = $kernel->container()->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $kernelRunner);

        $kernelStatus = $kernelRunner->status();
        self::assertArrayHasKey(EntityModule::NAME, $kernelStatus);
        self::assertTrue($kernelStatus[EntityModule::NAME]['installed']);
        self::assertSame(
            [
                EntitySchemaInstaller::ENTITIES_TABLE,
                EntitySchemaInstaller::REVISIONS_TABLE,
                EntitySchemaInstaller::REFERENCES_TABLE,
                EntitySchemaInstaller::FIELD_INDEX_TABLE,
                EntitySchemaInstaller::UNIQUE_VALUES_TABLE,
            ],
            $kernelStatus[EntityModule::NAME]['tables'],
        );

        $kernelReport = $kernelRunner->installAll();
        self::assertContains(EntityModule::NAME, $kernelReport->installers);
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
     * @return array<string, mixed>
     */
    private static function requireStringMap(mixed $value): array
    {
        self::assertIsArray($value);

        $result = [];
        foreach ($value as $k => $v) {
            $result[(string) $k] = $v;
        }

        return $result;
    }

    private function createActor(string $id, ActorType $type): ActorInterface
    {
        return new class ($id, $type) implements ActorInterface {
            public function __construct(
                private string $id,
                private ActorType $type,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return $this->type;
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
    }
}
