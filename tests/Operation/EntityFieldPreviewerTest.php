<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Operation;

use DateTimeZone;
use LogicException;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Operation\EntityCreateOperation;
use PhrameCms\Entity\Operation\EntityFieldPreviewer;
use PhrameCms\Entity\Operation\EntityUpdateOperation;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;
use PhrameCms\Entity\Tests\Schema\InMemoryEntitySchemaRegistry;
use PhrameCms\Entity\Workflow\WorkflowState;
use PHPUnit\Framework\TestCase;

final class EntityFieldPreviewerTest extends TestCase
{
    public function testCustomRepositoryDecoratorHasAssertUniqueConstraintsInvokedDuringDryRunCreateAndUpdate(): void
    {
        $registry = $this->createUniqueSchemaRegistry();
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $compiler = new BundleSchemaCompiler($registry, $fieldTypes);
        $validator = new JsonSchemaValidator();
        $clock = new SystemClock(new DateTimeZone('UTC'));

        $innerRepository = new DatabaseEntityRepository(
            connection: new InMemoryConnection(),
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            clock: $clock,
            schemaCompiler: $compiler,
            schemaValidator: $validator,
        );

        $decorator = new class ($innerRepository) implements EntityRepositoryInterface {
            /**
             * @var list<array{entityType: string, bundle: string, normalizedFields: array<string, mixed>, excludeEntityId: ?string}>
             */
            public array $assertUniqueCalls = [];

            public function __construct(
                private readonly EntityRepositoryInterface $inner,
            ) {}

            public function findById(string $id): ?EntityRecord
            {
                return $this->inner->findById($id);
            }

            public function list(EntityQuery $query): EntityPage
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
                ?WorkflowState $state = null,
                string $logMessage = '',
                ?string $id = null,
            ): EntityRecord {
                return $this->inner->create($entityType, $bundle, $fields, $actorId, $actorType, $state, $logMessage, $id);
            }

            public function update(
                string $entityId,
                array $fields,
                string $actorId,
                ActorType $actorType,
                string $logMessage = '',
            ): EntityRecord {
                return $this->inner->update($entityId, $fields, $actorId, $actorType, $logMessage);
            }

            public function transition(
                string $entityId,
                WorkflowState $target,
                string $actorId,
                ActorType $actorType,
                string $logMessage = '',
            ): EntityRecord {
                return $this->inner->transition($entityId, $target, $actorId, $actorType, $logMessage);
            }

            public function delete(string $entityId): void
            {
                $this->inner->delete($entityId);
            }

            public function findEntityIdByUniqueValue(
                string $entityType,
                string $bundle,
                string $fieldName,
                mixed $normalizedValue,
            ): ?string {
                return $this->inner->findEntityIdByUniqueValue($entityType, $bundle, $fieldName, $normalizedValue);
            }

            public function assertUniqueConstraints(
                string $entityType,
                string $bundle,
                array $normalizedFields,
                ?string $excludeEntityId = null,
            ): void {
                $this->assertUniqueCalls[] = [
                    'entityType' => $entityType,
                    'bundle' => $bundle,
                    'normalizedFields' => $normalizedFields,
                    'excludeEntityId' => $excludeEntityId,
                ];

                $this->inner->assertUniqueConstraints($entityType, $bundle, $normalizedFields, $excludeEntityId);
            }
        };

        $previewer = new EntityFieldPreviewer(
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            schemaCompiler: $compiler,
            schemaValidator: $validator,
            repository: $decorator,
        );

        $policyEnforcer = new class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {}
        };
        $actor = $this->createActor('usr_decorator');
        $createOp = new EntityCreateOperation($decorator, $registry, $policyEnforcer, $previewer, $clock);
        $updateOp = new EntityUpdateOperation($decorator, $policyEnforcer, $previewer, $clock, $registry);

        // 1. Seed two live entities through the decorator and confirm findEntityIdByUniqueValue() on the contract.
        $first = $decorator->create(
            'content',
            'article',
            ['title' => 'First', 'slug' => 'alpha-slug'],
            'usr_decorator',
            ActorType::Human,
            id: 'art_1',
        );
        $second = $decorator->create(
            'content',
            'article',
            ['title' => 'Second', 'slug' => 'beta-slug'],
            'usr_decorator',
            ActorType::Human,
            id: 'art_2',
        );
        self::assertSame($first->id, $decorator->findEntityIdByUniqueValue('content', 'article', 'slug', 'alpha-slug'));
        self::assertSame($second->id, $decorator->findEntityIdByUniqueValue('content', 'article', 'slug', 'beta-slug'));
        self::assertNull($decorator->findEntityIdByUniqueValue('content', 'article', 'slug', 'unused-slug'));
        self::assertCount(0, $decorator->assertUniqueCalls);

        // 2. Dry-run create with unused slug invokes decorator::assertUniqueConstraints() with excludeEntityId = null.
        $dryCreateOk = $createOp->execute(
            [
                'entity_type' => 'content',
                'bundle' => 'article',
                'fields' => ['title' => 'Draft Three', 'slug' => 'gamma-slug'],
            ],
            new ExecutionContext($actor, 'corr-1', dryRun: true),
        );
        self::assertTrue($dryCreateOk->dryRun);
        self::assertCount(1, $decorator->assertUniqueCalls);
        self::assertSame([
            'entityType' => 'content',
            'bundle' => 'article',
            'normalizedFields' => ['title' => 'Draft Three', 'slug' => 'gamma-slug', 'priority' => 1],
            'excludeEntityId' => null,
        ], $decorator->assertUniqueCalls[0]);

        // 3. Dry-run create with duplicate slug invokes decorator::assertUniqueConstraints() and fails with ValidationException.
        try {
            $createOp->execute(
                [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'fields' => ['title' => 'Duplicate', 'slug' => 'alpha-slug'],
                ],
                new ExecutionContext($actor, 'corr-2', dryRun: true),
            );
            self::fail('Expected ValidationException for duplicate slug during dry-run create.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->errors());
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        self::assertCount(2, $decorator->assertUniqueCalls);
        self::assertNull($decorator->assertUniqueCalls[1]['excludeEntityId']);

        // 4. Dry-run update keeping own slug passes excludeEntityId = 'art_1' and succeeds.
        $drySelfUpdateOk = $updateOp->execute(
            [
                'id' => 'art_1',
                'fields' => ['title' => 'First Renamed', 'slug' => 'alpha-slug'],
            ],
            new ExecutionContext($actor, 'corr-3', dryRun: true),
        );
        self::assertTrue($drySelfUpdateOk->dryRun);
        self::assertCount(3, $decorator->assertUniqueCalls);
        self::assertSame([
            'entityType' => 'content',
            'bundle' => 'article',
            'normalizedFields' => ['title' => 'First Renamed', 'slug' => 'alpha-slug', 'priority' => 1],
            'excludeEntityId' => 'art_1',
        ], $decorator->assertUniqueCalls[2]);

        // 5. Dry-run update colliding with art_2's slug invokes decorator::assertUniqueConstraints() with excludeEntityId = 'art_1' and fails.
        try {
            $updateOp->execute(
                [
                    'id' => 'art_1',
                    'fields' => ['slug' => 'beta-slug'],
                ],
                new ExecutionContext($actor, 'corr-4', dryRun: true),
            );
            self::fail('Expected ValidationException for duplicate slug during dry-run update.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->errors());
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        self::assertCount(4, $decorator->assertUniqueCalls);
        self::assertSame('art_1', $decorator->assertUniqueCalls[3]['excludeEntityId']);

        // Confirm dry-run calls never mutated persisted state.
        self::assertSame('First', $decorator->findById('art_1')?->fields['title']);
        self::assertNull($decorator->findEntityIdByUniqueValue('content', 'article', 'slug', 'gamma-slug'));
    }

    public function testStandaloneCustomRepositoryStubReceivesAssertUniqueConstraintsCallsDirectly(): void
    {
        $registry = $this->createUniqueSchemaRegistry();
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $compiler = new BundleSchemaCompiler($registry, $fieldTypes);
        $validator = new JsonSchemaValidator();

        $stub = new class implements EntityRepositoryInterface {
            /**
             * @var array<string, string>
             */
            public array $slugOwners = ['taken-slug' => 'ent_existing'];

            /**
             * @var list<array{entityType: string, bundle: string, normalizedFields: array<string, mixed>, excludeEntityId: ?string}>
             */
            public array $calls = [];

            public function findById(string $id): ?EntityRecord
            {
                return null;
            }

            public function list(EntityQuery $query): EntityPage
            {
                return new EntityPage([], 0, 1, 50);
            }

            public function revisions(string $entityId): array
            {
                return [];
            }

            public function create(
                string $entityType,
                string $bundle,
                array $fields,
                string $actorId,
                ActorType $actorType,
                ?WorkflowState $state = null,
                string $logMessage = '',
                ?string $id = null,
            ): EntityRecord {
                throw new LogicException('Not used in previewer unit test.');
            }

            public function update(
                string $entityId,
                array $fields,
                string $actorId,
                ActorType $actorType,
                string $logMessage = '',
            ): EntityRecord {
                throw new LogicException('Not used in previewer unit test.');
            }

            public function transition(
                string $entityId,
                WorkflowState $target,
                string $actorId,
                ActorType $actorType,
                string $logMessage = '',
            ): EntityRecord {
                throw new LogicException('Not used in previewer unit test.');
            }

            public function delete(string $entityId): void
            {
                throw new LogicException('Not used in previewer unit test.');
            }

            public function findEntityIdByUniqueValue(
                string $entityType,
                string $bundle,
                string $fieldName,
                mixed $normalizedValue,
            ): ?string {
                if ($fieldName !== 'slug' || !is_string($normalizedValue)) {
                    return null;
                }

                return $this->slugOwners[$normalizedValue] ?? null;
            }

            public function assertUniqueConstraints(
                string $entityType,
                string $bundle,
                array $normalizedFields,
                ?string $excludeEntityId = null,
            ): void {
                $this->calls[] = [
                    'entityType' => $entityType,
                    'bundle' => $bundle,
                    'normalizedFields' => $normalizedFields,
                    'excludeEntityId' => $excludeEntityId,
                ];

                $slug = $normalizedFields['slug'] ?? null;
                if (!is_string($slug)) {
                    return;
                }

                $owner = $this->findEntityIdByUniqueValue($entityType, $bundle, 'slug', $slug);
                if ($owner !== null && $owner !== $excludeEntityId) {
                    throw ValidationException::fromResult(ValidationResult::invalid([
                        new ValidationError(
                            path: '/slug',
                            message: sprintf('Field "slug" value must be unique within "%s.%s".', $entityType, $bundle),
                            keyword: 'unique',
                        ),
                    ]));
                }
            }
        };

        $previewer = new EntityFieldPreviewer(
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            schemaCompiler: $compiler,
            schemaValidator: $validator,
            repository: $stub,
        );

        // 1. previewCreateFields succeeds for unused slug and calls assertUniqueConstraints.
        $createdPreview = $previewer->previewCreateFields('content', 'article', ['title' => 'Fresh', 'slug' => 'fresh-slug']);
        self::assertSame(['title' => 'Fresh', 'slug' => 'fresh-slug', 'priority' => 1], $createdPreview);
        self::assertCount(1, $stub->calls);
        self::assertNull($stub->calls[0]['excludeEntityId']);

        // 2. previewCreateFields rejects taken slug via custom stub's assertUniqueConstraints.
        try {
            $previewer->previewCreateFields('content', 'article', ['title' => 'Conflict', 'slug' => 'taken-slug']);
            self::fail('Expected ValidationException on previewCreateFields with duplicate slug.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->errors());
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        self::assertCount(2, $stub->calls);

        // 3. previewUpdateFields passes excludeEntityId so owner can keep its own slug.
        $selfUpdatePreview = $previewer->previewUpdateFields(
            'content',
            'article',
            ['title' => 'Existing', 'slug' => 'taken-slug', 'priority' => 1],
            ['title' => 'Updated'],
            entityId: 'ent_existing',
        );
        self::assertSame(['title' => 'Updated', 'slug' => 'taken-slug', 'priority' => 1], $selfUpdatePreview);
        self::assertCount(3, $stub->calls);
        self::assertSame('ent_existing', $stub->calls[2]['excludeEntityId']);

        // 4. previewUpdateFields rejects taken slug for a different entityId.
        try {
            $previewer->previewUpdateFields(
                'content',
                'article',
                ['title' => 'Other', 'slug' => 'other-slug', 'priority' => 1],
                ['slug' => 'taken-slug'],
                entityId: 'ent_other',
            );
            self::fail('Expected ValidationException on previewUpdateFields with conflicting slug.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->errors());
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        self::assertCount(4, $stub->calls);
        self::assertSame('ent_other', $stub->calls[3]['excludeEntityId']);

        // 5. previewUpdateFields with omitted entityId passes null to assertUniqueConstraints.
        try {
            $previewer->previewUpdateFields(
                'content',
                'article',
                ['title' => 'Existing', 'slug' => 'taken-slug', 'priority' => 1],
                ['title' => 'Without ID'],
            );
            self::fail('Expected ValidationException when entityId is omitted and slug is already owned.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->errors());
            self::assertSame('/slug', $e->errors()[0]->path);
            self::assertSame('unique', $e->errors()[0]->keyword);
        }
        self::assertCount(5, $stub->calls);
        self::assertNull($stub->calls[4]['excludeEntityId']);
    }

    private function createUniqueSchemaRegistry(): InMemoryEntitySchemaRegistry
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));

        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'priority', 'integer'));

        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'slug', 'Slug', constraints: ['unique' => true]));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'priority', 'Priority', defaultValue: 1));

        return $registry;
    }

    private function createActor(string $id): ActorInterface
    {
        return new class ($id) implements ActorInterface {
            public function __construct(private readonly string $actorId) {}

            public function id(): string
            {
                return $this->actorId;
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
    }
}
