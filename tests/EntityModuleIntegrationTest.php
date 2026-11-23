<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PHPUnit\Framework\TestCase;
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
        ]);
        $kernel->boot();

        $container = $kernel->container();

        $fieldTypes = $container->tagged(FieldTypeInterface::SERVICE_TAG);
        self::assertCount(9, $fieldTypes);

        $fieldTypeRegistry = $container->get(FieldTypeRegistryInterface::class);
        self::assertInstanceOf(FieldTypeRegistryInterface::class, $fieldTypeRegistry);
        self::assertCount(9, $fieldTypeRegistry->all());

        $schemaProviders = $container->tagged(ConfigSchemaProviderInterface::SERVICE_TAG);
        self::assertCount(4, $schemaProviders);

        $operationRegistry = $container->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $operationRegistry);

        $expectedOperations = [
            'entity.schema',
            'entity_type.create',
            'bundle.create',
            'field_storage.create',
            'field_instance.attach',
            'entity.list',
            'entity.get',
            'entity.create',
            'entity.update',
            'entity.delete',
            'entity.revisions',
            'entity.transition',
        ];
        foreach ($expectedOperations as $operationName) {
            self::assertTrue($operationRegistry->has($operationName), sprintf('Missing operation "%s".', $operationName));
        }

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
        self::assertCount(10, $registry->all());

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
        self::assertSame('Approved and published', self::requireMap($revisions[0])['logMessage']);
        self::assertSame('in_review', self::requireMap($revisions[1])['state']);
        self::assertSame('draft', self::requireMap($revisions[2])['state']);
        self::assertSame('Refined title and tags', self::requireMap($revisions[2])['logMessage']);
        self::assertSame('draft', self::requireMap($revisions[3])['state']);
        self::assertSame('Initial draft', self::requireMap($revisions[3])['logMessage']);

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
