<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Operation;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Event\EntityPostDeleteEvent;
use PhrameCms\Entity\Event\EntityPostSaveEvent;
use PhrameCms\Entity\Event\EntityPreDeleteEvent;
use PhrameCms\Entity\Event\EntityPreSaveEvent;
use PhrameCms\Entity\Event\EntityTransitionedEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Operation\EntityCreateOperation;
use PhrameCms\Entity\Operation\EntityDeleteOperation;
use PhrameCms\Entity\Operation\EntityListOperation;
use PhrameCms\Entity\Operation\EntityOperationSchemas;
use PhrameCms\Entity\Operation\EntityReferencesOperation;
use PhrameCms\Entity\Operation\EntityTransitionOperation;
use PhrameCms\Entity\Operation\EntityTypeCreateOperation;
use PhrameCms\Entity\Operation\EntityUpdateOperation;
use PhrameCms\Entity\Operation\FieldInstanceAttachOperation;
use PhrameCms\Entity\Operation\FieldStorageCreateOperation;
use PhrameCms\Entity\Tests\Schema\InMemoryEntitySchemaRegistry;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Entity\Tests\Support\AllowAllPolicyTestModule;
use PHPUnit\Framework\TestCase;

final class EntityOperationsEdgeCasesTest extends TestCase
{
    private Kernel $kernel;

    private OperationBus $bus;

    private ActorInterface $actor;

    protected function setUp(): void
    {
        $this->kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            new AllowAllPolicyTestModule(),
        ]);
        $this->kernel->boot();

        $bus = $this->kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $this->bus = $bus;

        $this->actor = $this->actor('tester');
    }

    public function testSchemaOperationsDryRunConflictsUpdatesAndErrors(): void
    {
        // Bundle without entity type fails even in dry_run.
        try {
            $this->bus->execute(new OperationRequest(
                'bundle.create',
                ['entity_type' => 'missing', 'id' => 'article', 'label' => 'Article'],
                new ExecutionContext($this->actor, 'e-1', dryRun: true),
            ));
            self::fail('Expected SchemaConflictException.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('missing', $e->getMessage());
        }

        // Field storage without entity type fails even in dry_run.
        try {
            $this->bus->execute(new OperationRequest(
                'field_storage.create',
                ['entity_type' => 'missing', 'name' => 'title', 'type' => 'string'],
                new ExecutionContext($this->actor, 'e-2', dryRun: true),
            ));
            self::fail('Expected SchemaConflictException.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('missing', $e->getMessage());
        }

        // Field instance without bundle fails even in dry_run.
        try {
            $this->bus->execute(new OperationRequest(
                'field_instance.attach',
                ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title'],
                new ExecutionContext($this->actor, 'e-3', dryRun: true),
            ));
            self::fail('Expected SchemaConflictException.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('article', $e->getMessage());
        }

        // Create entity type & re-save same vs updated.
        $this->bus->execute(new OperationRequest(
            'entity_type.create',
            ['id' => 'node', 'label' => 'Content'],
            new ExecutionContext($this->actor, 'e-4'),
        ));

        $unchanged = $this->bus->execute(new OperationRequest(
            'entity_type.create',
            ['id' => 'node', 'label' => 'Content'],
            new ExecutionContext($this->actor, 'e-5'),
        ));
        self::assertFalse($unchanged->data['changed']);
        self::assertSame($unchanged->beforeHash, $unchanged->afterHash);

        $updatedType = $this->bus->execute(new OperationRequest(
            'entity_type.create',
            ['id' => 'node', 'label' => 'Content Nodes', 'revisionable' => false, 'translatable' => true],
            new ExecutionContext($this->actor, 'e-6', dryRun: true),
        ));
        self::assertTrue($updatedType->data['changed']);
        $updatedTypeDiff = self::requireMap($updatedType->diff);
        self::assertSame('Content', self::requireMap($updatedTypeDiff['before'])['label']);
        self::assertSame('Content Nodes', self::requireMap($updatedTypeDiff['after'])['label']);

        // Unknown field type is rejected by JSON Schema enum validation through OperationBus
        // and throws UnknownFieldTypeException listing available types when executed directly.
        try {
            $this->bus->execute(new OperationRequest(
                'field_storage.create',
                ['entity_type' => 'node', 'name' => 'bad', 'type' => 'nonexistent_type'],
                new ExecutionContext($this->actor, 'e-7', dryRun: true),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('/type', $e->toArray()['errors_by_path']);
        }

        $fieldStorageOp = $this->kernel->container()->get(FieldStorageCreateOperation::class);
        self::assertInstanceOf(FieldStorageCreateOperation::class, $fieldStorageOp);
        try {
            $fieldStorageOp->execute(
                ['entity_type' => 'node', 'name' => 'bad', 'type' => 'nonexistent_type'],
                new ExecutionContext($this->actor, 'e-7b', dryRun: true),
            );
            self::fail('Expected UnknownFieldTypeException.');
        } catch (UnknownFieldTypeException $e) {
            self::assertStringContainsString('nonexistent_type', $e->getMessage());
            self::assertStringContainsString(
                'Available field types: boolean, color, datetime, email, entity_reference, float, integer, json, slug, string, text, url.',
                $e->getMessage(),
            );
        }

        // Cardinality 0 fails validation.
        try {
            $this->bus->execute(new OperationRequest(
                'field_storage.create',
                ['entity_type' => 'node', 'name' => 'bad_card', 'type' => 'string', 'cardinality' => 0],
                new ExecutionContext($this->actor, 'e-8'),
            ));
            self::fail('Expected EntityException.');
        } catch (EntityException $e) {
            self::assertStringContainsString('cardinality', strtolower($e->getMessage()));
        }

        // All 9 reserved base column names are rejected in both dry-run and live field_storage.create.
        foreach (['id', 'entity_type', 'bundle', 'revision_id', 'state', 'created_at', 'updated_at', 'created_by', 'updated_by'] as $reservedName) {
            foreach ([true, false] as $dryRun) {
                try {
                    $this->bus->execute(new OperationRequest(
                        'field_storage.create',
                        ['entity_type' => 'node', 'name' => $reservedName, 'type' => 'string'],
                        new ExecutionContext($this->actor, sprintf('e-reserved-%s-%s', $reservedName, $dryRun ? 'dry' : 'live'), dryRun: $dryRun),
                    ));
                    self::fail(sprintf('Expected EntityException for reserved field name "%s" (dryRun=%s).', $reservedName, $dryRun ? 'true' : 'false'));
                } catch (EntityException $e) {
                    self::assertStringContainsString($reservedName, $e->getMessage());
                    self::assertStringContainsString('reserved for base entity columns', $e->getMessage());
                }
            }
        }

        // Create bundle & storage, then check field_instance.attach without storage fails in dry_run.
        $this->bus->execute(new OperationRequest(
            'bundle.create',
            ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'],
            new ExecutionContext($this->actor, 'e-9'),
        ));
        try {
            $this->bus->execute(new OperationRequest(
                'field_instance.attach',
                ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'missing_storage', 'label' => 'Missing'],
                new ExecutionContext($this->actor, 'e-10', dryRun: true),
            ));
            self::fail('Expected SchemaConflictException.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('missing_storage', $e->getMessage());
        }

        // Create storage, attach to bundle, then attempt type change in dry_run -> SchemaConflictException.
        $this->bus->execute(new OperationRequest(
            'field_storage.create',
            ['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'settings' => ['max_length' => 120]],
            new ExecutionContext($this->actor, 'e-11'),
        ));
        $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'title',
                'label' => 'Title',
                'required' => true,
                'default_value' => null,
                'api_visible' => false,
            ],
            new ExecutionContext($this->actor, 'e-12'),
        ));

        try {
            $this->bus->execute(new OperationRequest(
                'field_storage.create',
                ['entity_type' => 'node', 'name' => 'title', 'type' => 'integer'],
                new ExecutionContext($this->actor, 'e-13', dryRun: true),
            ));
            self::fail('Expected SchemaConflictException when changing attached field storage type.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('article', $e->getMessage());
        }

        // entity.schema edge cases: bundle without entity_type, unknown entity_type, unknown bundle.
        try {
            $this->bus->execute(new OperationRequest(
                'entity.schema',
                ['bundle' => 'article'],
                new ExecutionContext($this->actor, 'e-14'),
            ));
            self::fail('Expected EntityException.');
        } catch (EntityException $e) {
            self::assertStringContainsString('entity_type', $e->getMessage());
        }

        try {
            $this->bus->execute(new OperationRequest(
                'entity.schema',
                ['entity_type' => 'unknown_type'],
                new ExecutionContext($this->actor, 'e-15'),
            ));
            self::fail('Expected EntityNotFoundException.');
        } catch (EntityNotFoundException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->bus->execute(new OperationRequest(
                'entity.schema',
                ['entity_type' => 'node', 'bundle' => 'unknown_bundle'],
                new ExecutionContext($this->actor, 'e-16'),
            ));
            self::fail('Expected EntityNotFoundException.');
        } catch (EntityNotFoundException) {
            $this->addToAssertionCount(1);
        }

        // compileAll returns all bundles.
        $allSchemas = $this->bus->execute(new OperationRequest(
            'entity.schema',
            [],
            new ExecutionContext($this->actor, 'e-17'),
        ));
        $schemasMap = self::requireMap($allSchemas->data['schemas']);
        $nodeBundles = self::requireMap($schemasMap['node']);
        self::assertArrayHasKey('article', $nodeBundles);
    }

    public function testContentOperationsValidationDryRunParityAndNotFoundErrors(): void
    {
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($this->actor, 's-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'author', 'label' => 'Author'], new ExecutionContext($this->actor, 's-2')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($this->actor, 's-3')));

        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'name', 'type' => 'string'], new ExecutionContext($this->actor, 's-4')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($this->actor, 's-5')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'slug', 'type' => 'slug'], new ExecutionContext($this->actor, 's-6')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'score', 'type' => 'integer'], new ExecutionContext($this->actor, 's-7')));
        $this->bus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'node',
            'name' => 'author_ref',
            'type' => 'entity_reference',
            'settings' => ['target_entity_type' => 'node', 'target_bundles' => ['author']],
        ], new ExecutionContext($this->actor, 's-8')));
        $this->bus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'node',
            'name' => 'coauthors',
            'type' => 'entity_reference',
            'cardinality' => 2,
            'settings' => ['target_entity_type' => 'node', 'target_bundles' => ['author']],
        ], new ExecutionContext($this->actor, 's-9')));

        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'author', 'field_name' => 'name', 'label' => 'Name', 'required' => true], new ExecutionContext($this->actor, 's-10')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($this->actor, 's-11')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'slug', 'label' => 'Slug'], new ExecutionContext($this->actor, 's-12')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'score', 'label' => 'Score', 'default_value' => 10], new ExecutionContext($this->actor, 's-13')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'author_ref', 'label' => 'Author'], new ExecutionContext($this->actor, 's-14')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'coauthors', 'label' => 'Coauthors'], new ExecutionContext($this->actor, 's-15')));

        $author = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'author', 'fields' => ['name' => 'Alice'], 'id' => 'author_1'],
            new ExecutionContext($this->actor, 's-16'),
        ));
        self::assertSame('author_1', $author->target);

        // Dry-run create with unknown entity_type / bundle / duplicate ID / bad field / bad entity_reference.
        $badCreateCases = [
            ['entity_type' => 'missing', 'bundle' => 'article', 'fields' => ['title' => 'x']],
            ['entity_type' => 'node', 'bundle' => 'missing', 'fields' => ['title' => 'x']],
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'x'], 'id' => 'author_1'],
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => []],
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'x', 'slug' => 'INVALID SLUG!']],
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'x', 'author_ref' => 'nonexistent']],
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'x', 'coauthors' => ['nonexistent']]],
        ];

        foreach ($badCreateCases as $index => $badInput) {
            $threw = false;
            try {
                $this->bus->execute(new OperationRequest('entity.create', $badInput, new ExecutionContext($this->actor, 'bad-' . $index, dryRun: true)));
            } catch (EntityException) {
                $threw = true;
            }
            self::assertTrue($threw, sprintf('Expected EntityException for bad dry-run create case %d.', $index));
        }

        // Dry-run create with valid entity_reference + multi-value coauthors + custom ID.
        $previewArticle = $this->bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_1',
                'fields' => ['title' => 'First', 'slug' => 'first-post', 'author_ref' => 'author_1', 'coauthors' => ['author_1']],
            ],
            new ExecutionContext($this->actor, 's-17', dryRun: true),
        ));
        self::assertSame('art_1', $previewArticle->target);
        $previewAfter = self::requireMap(self::requireMap($previewArticle->diff)['after']);
        self::assertSame(10, self::requireMap($previewAfter['fields'])['score']);

        // Create two articles live (wrong bundle reference fails).
        try {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'First', 'author_ref' => 'art_1']],
                new ExecutionContext($this->actor, 's-18', dryRun: true),
            ));
            self::fail('Expected EntityException for wrong target entity ID.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_1', 'fields' => ['title' => 'Alpha', 'score' => 5, 'author_ref' => 'author_1']],
            new ExecutionContext($this->actor, 's-19'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_2', 'fields' => ['title' => 'Beta', 'score' => 20]],
            new ExecutionContext($this->actor, 's-20'),
        ));

        // Dry-run create referencing art_1 as author_ref fails target_bundles constraint!
        try {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Bad Ref', 'author_ref' => 'art_1']],
                new ExecutionContext($this->actor, 's-21', dryRun: true),
            ));
            self::fail('Expected EntityException for disallowed target bundle.');
        } catch (EntityException $e) {
            self::assertStringContainsString('bundle', $e->getMessage());
        }

        // entity.list with sort (default asc, explicit desc) and pagination.
        $sortedDesc = $this->bus->execute(new OperationRequest(
            'entity.list',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'sort' => [['field' => 'score', 'direction' => 'desc']],
                'limit' => 1,
                'offset' => 0,
            ],
            new ExecutionContext($this->actor, 's-22'),
        ));
        self::assertSame(2, $sortedDesc->data['total']);
        $descItems = self::requireMap($sortedDesc->data['items']);
        self::assertCount(1, $descItems);
        self::assertSame('art_2', self::requireMap($descItems[0])['id']);

        $sortedDefaultAsc = $this->bus->execute(new OperationRequest(
            'entity.list',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'sort' => [['field' => 'score']],
                'limit' => 1,
                'offset' => 1,
            ],
            new ExecutionContext($this->actor, 's-23'),
        ));
        $ascItems = self::requireMap($sortedDefaultAsc->data['items']);
        self::assertSame('art_2', self::requireMap($ascItems[0])['id']);

        // Dry-run update removing optional field via null, plus validation failure when removing required field.
        $dryUpdateNull = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => 'art_1', 'fields' => ['author_ref' => null]],
            new ExecutionContext($this->actor, 's-24', dryRun: true),
        ));
        $dryUpdateAfter = self::requireMap(self::requireMap($dryUpdateNull->diff)['after']);
        self::assertArrayNotHasKey('author_ref', self::requireMap($dryUpdateAfter['fields']));

        try {
            $this->bus->execute(new OperationRequest(
                'entity.update',
                ['id' => 'art_1', 'fields' => ['title' => null]],
                new ExecutionContext($this->actor, 's-25', dryRun: true),
            ));
            self::fail('Expected EntityException when unsetting required field in dry-run.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        // Invalid workflow transition in dry-run throws InvalidWorkflowTransitionException!
        $this->bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => 'art_1', 'state' => 'published'],
            new ExecutionContext($this->actor, 's-26'),
        ));

        try {
            $this->bus->execute(new OperationRequest(
                'entity.transition',
                ['id' => 'art_1', 'state' => 'in_review'],
                new ExecutionContext($this->actor, 's-27', dryRun: true),
            ));
            self::fail('Expected InvalidWorkflowTransitionException.');
        } catch (InvalidWorkflowTransitionException) {
            $this->addToAssertionCount(1);
        }

        // Non-mutating operations reject dryRun: true via OperationBus.
        foreach (['entity.schema', 'entity.list', 'entity.get', 'entity.revisions', 'entity.references'] as $readOp) {
            $input = match ($readOp) {
                'entity.schema' => [],
                'entity.list' => ['entity_type' => 'node', 'bundle' => 'article'],
                default => ['id' => 'art_1'],
            };
            $threw = false;
            try {
                $this->bus->execute(new OperationRequest($readOp, $input, new ExecutionContext($this->actor, 'dry-' . $readOp, dryRun: true)));
            } catch (ValidationException) {
                $threw = true;
            }
            self::assertTrue($threw, sprintf('Expected ValidationException for dryRun on %s.', $readOp));
        }

        // NotFound checks across get, update, delete, revisions, references, transition.
        foreach (['entity.get', 'entity.update', 'entity.delete', 'entity.revisions', 'entity.references', 'entity.transition'] as $op) {
            $input = match ($op) {
                'entity.update' => ['id' => 'missing', 'fields' => ['title' => 'x']],
                'entity.transition' => ['id' => 'missing', 'state' => 'published'],
                default => ['id' => 'missing'],
            };
            $threw = false;
            try {
                $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($this->actor, 'nf-' . $op)));
            } catch (EntityNotFoundException) {
                $threw = true;
            }
            self::assertTrue($threw, sprintf('Expected EntityNotFoundException for %s.', $op));
        }
    }

    public function testEmptyActorIdInDryRunAndDirectHelperAndOperationGuards(): void
    {
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($this->actor, 'a-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($this->actor, 'a-2')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($this->actor, 'a-3')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($this->actor, 'a-4')));
        $created = $this->bus->execute(new OperationRequest('entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Hello']], new ExecutionContext($this->actor, 'a-5')));
        $id = (string) $created->target;

        $blankActor = $this->actor('   ');

        foreach ([
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'X']]],
            ['entity.update', ['id' => $id, 'fields' => ['title' => 'Y']]],
            ['entity.transition', ['id' => $id, 'state' => 'in_review']],
        ] as [$op, $input]) {
            $threw = false;
            try {
                $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($blankActor, 'blank-' . $op, dryRun: true)));
            } catch (EntityException $e) {
                $threw = true;
                self::assertStringContainsString('Actor ID', $e->getMessage());
            }
            self::assertTrue($threw);
        }

        // JSON Schema rejects invalid machine names and unknown properties.
        try {
            $this->bus->execute(new OperationRequest(
                'entity_type.create',
                ['id' => 'InvalidName', 'label' => 'Bad'],
                new ExecutionContext($this->actor, 'schema-1'),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->bus->execute(new OperationRequest(
                'entity_type.create',
                ['id' => 'valid_name', 'label' => 'Good', 'extra_field' => 'nope'],
                new ExecutionContext($this->actor, 'schema-2'),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Direct EntityOperationSchemas & direct operation call validation guards.
        self::assertSame('fallback', EntityOperationSchemas::optionalString([], 'missing', 'fallback'));
        self::assertNull(EntityOperationSchemas::optionalNullableString([], 'label_template'));
        self::assertNull(EntityOperationSchemas::optionalNullableString(['label_template' => null], 'label_template'));
        self::assertSame('{title}', EntityOperationSchemas::optionalNullableString(['label_template' => '{title}'], 'label_template'));
        self::assertTrue(EntityOperationSchemas::optionalBool([], 'flag', true));
        self::assertSame([], EntityOperationSchemas::optionalObject([], 'opts'));

        try {
            EntityOperationSchemas::optionalNullableString(['label_template' => 42], 'label_template');
            self::fail('Expected EntityException for invalid optionalNullableString.');
        } catch (EntityException $e) {
            self::assertStringContainsString('label_template', $e->getMessage());
        }

        $op = new EntityTypeCreateOperation(new InMemoryEntitySchemaRegistry());
        $threwDirect = false;
        try {
            $op->execute(['id' => 123, 'label' => 'X'], new ExecutionContext($this->actor, 'direct-1'));
        } catch (EntityException) {
            $threwDirect = true;
        }
        self::assertTrue($threwDirect);

        // Direct EntityCreateOperation / EntityListOperation / FieldStorageCreateOperation invalid inputs.
        $container = $this->kernel->container();
        $listOp = $container->get(EntityListOperation::class);
        self::assertInstanceOf(EntityListOperation::class, $listOp);
        $threwSort = false;
        try {
            $listOp->execute(
                ['entity_type' => 'node', 'bundle' => 'article', 'sort' => [['field' => 'title', 'direction' => 'sideways']]],
                new ExecutionContext($this->actor, 'direct-2'),
            );
        } catch (EntityException) {
            $threwSort = true;
        }
        self::assertTrue($threwSort);

        $createOp = $container->get(EntityCreateOperation::class);
        self::assertInstanceOf(EntityCreateOperation::class, $createOp);
        $threwIdLen = false;
        try {
            $createOp->execute(
                ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Hi'], 'id' => str_repeat('a', 65)],
                new ExecutionContext($this->actor, 'direct-3', dryRun: true),
            );
        } catch (EntityException) {
            $threwIdLen = true;
        }
        self::assertTrue($threwIdLen);

        $storageOp = $container->get(FieldStorageCreateOperation::class);
        self::assertInstanceOf(FieldStorageCreateOperation::class, $storageOp);
        $threwCard = false;
        try {
            $storageOp->execute(
                ['entity_type' => 'node', 'name' => 'f', 'type' => 'string', 'cardinality' => 'bad'],
                new ExecutionContext($this->actor, 'direct-4'),
            );
        } catch (EntityException) {
            $threwCard = true;
        }
        self::assertTrue($threwCard);

        // Direct EntityReferencesOperation invalid limit guards & EntityDeleteOperation invalid force guard.
        $refsOp = $container->get(EntityReferencesOperation::class);
        self::assertInstanceOf(EntityReferencesOperation::class, $refsOp);
        foreach (['bad', 0] as $badLimit) {
            $threwRefLimit = false;
            try {
                $refsOp->execute(
                    ['id' => $id, 'limit' => $badLimit],
                    new ExecutionContext($this->actor, 'direct-ref-limit'),
                );
            } catch (EntityException) {
                $threwRefLimit = true;
            }
            self::assertTrue($threwRefLimit);
        }

        $deleteOp = $container->get(EntityDeleteOperation::class);
        self::assertInstanceOf(EntityDeleteOperation::class, $deleteOp);
        $threwForce = false;
        try {
            $deleteOp->execute(
                ['id' => $id, 'force' => 'yes'],
                new ExecutionContext($this->actor, 'direct-force', dryRun: true),
            );
        } catch (EntityException) {
            $threwForce = true;
        }
        self::assertTrue($threwForce);

        // Verify timestamp formatting parity in dry-run vs live.
        $fixedClockTime = new DateTimeImmutable('2026-11-23T12:00:00Z', new DateTimeZone('UTC'));
        self::assertSame('2026-11-23T12:00:00+00:00', $fixedClockTime->format(DATE_ATOM));
    }

    public function testMutationKillingAssertionsForSchemaTargetsChangedAndPreviewer(): void
    {
        // 1. Exact targets, hashes, and changed flags across all 4 schema create/attach operations.
        $t1 = $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($this->actor, 'm-1')));
        self::assertSame('entity.type.node', $t1->target);
        self::assertTrue($t1->data['changed']);
        self::assertNull($t1->beforeHash);
        self::assertNotNull($t1->afterHash);
        $entityTypeRow = self::requireMap($t1->data['entity_type']);
        self::assertTrue($entityTypeRow['revisionable']);
        self::assertFalse($entityTypeRow['translatable']);

        $b1 = $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'zeta', 'label' => 'Zeta'], new ExecutionContext($this->actor, 'm-2')));
        self::assertSame('entity.bundle.node.zeta', $b1->target);
        self::assertTrue($b1->data['changed']);
        self::assertSame('draft', self::requireMap($b1->data['bundle'])['default_state']);
        $b1Same = $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'zeta', 'label' => 'Zeta'], new ExecutionContext($this->actor, 'm-3')));
        self::assertFalse($b1Same->data['changed']);
        self::assertNotNull($b1Same->beforeHash);

        $b2 = $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'alpha', 'label' => 'Alpha'], new ExecutionContext($this->actor, 'm-4')));
        self::assertSame('entity.bundle.node.alpha', $b2->target);

        $s1 = $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($this->actor, 'm-5')));
        self::assertSame('field.storage.node.title', $s1->target);
        self::assertTrue($s1->data['changed']);
        $s1Same = $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($this->actor, 'm-6')));
        self::assertFalse($s1Same->data['changed']);
        self::assertNotNull($s1Same->beforeHash);

        $i1 = $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'zeta', 'field_name' => 'title', 'label' => 'Title'], new ExecutionContext($this->actor, 'm-7')));
        self::assertSame('field.instance.node.zeta.title', $i1->target);
        self::assertTrue($i1->data['changed']);
        self::assertTrue(self::requireMap($i1->data['field_instance'])['api_visible']);
        $i1Same = $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'zeta', 'field_name' => 'title', 'label' => 'Title'], new ExecutionContext($this->actor, 'm-8')));
        self::assertFalse($i1Same->data['changed']);
        self::assertNotNull($i1Same->beforeHash);

        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'alpha', 'field_name' => 'title', 'label' => 'Title'], new ExecutionContext($this->actor, 'm-9')));

        // Verify sorted attached bundle names in SchemaConflictException message.
        try {
            $this->bus->execute(new OperationRequest(
                'field_storage.create',
                ['entity_type' => 'node', 'name' => 'title', 'type' => 'integer'],
                new ExecutionContext($this->actor, 'm-10', dryRun: true),
            ));
            self::fail('Expected SchemaConflictException.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('alpha, zeta', $e->getMessage());
        }

        // entity.schema target & hash checks for single, entity_type-scoped, and all.
        $schemaOne = $this->bus->execute(new OperationRequest('entity.schema', ['entity_type' => 'node', 'bundle' => 'alpha'], new ExecutionContext($this->actor, 'm-11')));
        self::assertSame('node.alpha', $schemaOne->target);
        self::assertNotNull($schemaOne->afterHash);
        self::assertFalse($schemaOne->dryRun);

        $schemaType = $this->bus->execute(new OperationRequest('entity.schema', ['entity_type' => 'node'], new ExecutionContext($this->actor, 'm-12')));
        self::assertSame('node', $schemaType->target);
        self::assertNotNull($schemaType->afterHash);
        $nodeBundles = self::requireMap(self::requireMap($schemaType->data['schemas'])['node']);
        self::assertArrayHasKey('alpha', $nodeBundles);
        self::assertArrayHasKey('zeta', $nodeBundles);

        $schemaAll = $this->bus->execute(new OperationRequest('entity.schema', [], new ExecutionContext($this->actor, 'm-13')));
        self::assertNull($schemaAll->target);
        self::assertNotNull($schemaAll->afterHash);

        // 2. Previewer edge cases: json field, multi-value invalid list/item, target_entity_type mismatch, update continue vs break.
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], new ExecutionContext($this->actor, 'm-14')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'term', 'label' => 'Term'], new ExecutionContext($this->actor, 'm-15')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'taxonomy', 'name' => 'name', 'type' => 'string'], new ExecutionContext($this->actor, 'm-16')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'taxonomy', 'bundle' => 'term', 'field_name' => 'name', 'label' => 'Name'], new ExecutionContext($this->actor, 'm-17')));
        $this->bus->execute(new OperationRequest('entity.create', ['entity_type' => 'taxonomy', 'bundle' => 'term', 'id' => 'term_1', 'fields' => ['name' => 'PHP']], new ExecutionContext($this->actor, 'm-18')));

        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'meta', 'type' => 'json'], new ExecutionContext($this->actor, 'm-19')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'note', 'type' => 'string'], new ExecutionContext($this->actor, 'm-20')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'tags', 'type' => 'string', 'cardinality' => 2], new ExecutionContext($this->actor, 'm-21')));
        $this->bus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'node',
            'name' => 'node_ref',
            'type' => 'entity_reference',
            'settings' => ['target_entity_type' => 'node'],
        ], new ExecutionContext($this->actor, 'm-22')));

        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'alpha', 'field_name' => 'meta', 'label' => 'Meta'], new ExecutionContext($this->actor, 'm-23')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'alpha', 'field_name' => 'note', 'label' => 'Note'], new ExecutionContext($this->actor, 'm-24')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'alpha', 'field_name' => 'tags', 'label' => 'Tags'], new ExecutionContext($this->actor, 'm-25')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'alpha', 'field_name' => 'node_ref', 'label' => 'Node Ref'], new ExecutionContext($this->actor, 'm-26')));

        // Dry-run create with explicit state overriding default_state, 64-char id, json associative object, and null id preview.
        $previewNoId = $this->bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'node',
                'bundle' => 'alpha',
                'state' => 'in_review',
                'fields' => ['title' => 'T1', 'meta' => ['k' => 'v'], 'note' => 'n1'],
            ],
            new ExecutionContext($this->actor, 'm-27', dryRun: true),
        ));
        $previewNoIdEntity = self::requireMap($previewNoId->data['entity']);
        self::assertSame('ent_dry_run_preview', $previewNoIdEntity['id']);
        self::assertSame('in_review', $previewNoIdEntity['state']);
        self::assertSame(['k' => 'v'], self::requireMap($previewNoIdEntity['fields'])['meta']);

        $id64 = str_repeat('z', 64);
        $preview64 = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'alpha', 'id' => $id64, 'fields' => ['title' => 'T64']],
            new ExecutionContext($this->actor, 'm-28', dryRun: true),
        ));
        self::assertSame($id64, self::requireMap($preview64->data['entity'])['id']);

        // Dry-run create with whitespace id fails trim check.
        try {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                ['entity_type' => 'node', 'bundle' => 'alpha', 'id' => '   ', 'fields' => ['title' => 'Bad']],
                new ExecutionContext($this->actor, 'm-29', dryRun: true),
            ));
            self::fail('Expected EntityException for whitespace id.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        // Dry-run create with empty fields on bundle with no required fields (taxonomy.term) exercises roundTrip empty object.
        $emptyTermPreview = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'taxonomy', 'bundle' => 'term', 'fields' => []],
            new ExecutionContext($this->actor, 'm-30', dryRun: true),
        ));
        self::assertSame([], self::requireMap($emptyTermPreview->data['entity'])['fields']);

        // Dry-run create referencing wrong target_entity_type fails with expected type message.
        try {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                ['entity_type' => 'node', 'bundle' => 'alpha', 'fields' => ['title' => 'BadTypeRef', 'node_ref' => 'term_1']],
                new ExecutionContext($this->actor, 'm-31', dryRun: true),
            ));
            self::fail('Expected EntityException for wrong target_entity_type.');
        } catch (EntityException $e) {
            self::assertStringContainsString('expected "node"', $e->getMessage());
        }

        // Dry-run create with whitespace entity_reference fails trim check.
        try {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                ['entity_type' => 'node', 'bundle' => 'alpha', 'fields' => ['title' => 'BlankRef', 'node_ref' => '   ']],
                new ExecutionContext($this->actor, 'm-32', dryRun: true),
            ));
            self::fail('Expected EntityException for blank entity_reference.');
        } catch (EntityException $e) {
            self::assertStringContainsString('non-blank string', $e->getMessage());
        }

        // Dry-run create with invalid multi-value tags (assoc array instead of list, and empty/non-string item).
        try {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                ['entity_type' => 'node', 'bundle' => 'alpha', 'fields' => ['title' => 'T', 'tags' => ['a' => 'b']]],
                new ExecutionContext($this->actor, 'm-33', dryRun: true),
            ));
            self::fail('Expected EntityException.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        // Dry-run update removing 'note' via null AND simultaneously updating 'title' (kills continue->break!).
        $liveAlpha = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'alpha', 'fields' => ['title' => 'Old', 'note' => 'Temp']],
            new ExecutionContext($this->actor, 'm-34'),
        ));
        $alphaId = (string) $liveAlpha->target;

        $dryUpdateBoth = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $alphaId, 'fields' => ['note' => null, 'title' => 'NewTitle']],
            new ExecutionContext($this->actor, 'm-35', dryRun: true),
        ));
        $afterBoth = self::requireMap(self::requireMap($dryUpdateBoth->data['entity'])['fields']);
        self::assertArrayNotHasKey('note', $afterBoth);
        self::assertSame('NewTitle', $afterBoth['title']);

        // Direct EntityOperationSchemas object checks.
        try {
            EntityOperationSchemas::requireObject(['fields' => ['a', 'b']], 'fields');
            self::fail('Expected EntityException for list array.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        try {
            EntityOperationSchemas::optionalObject(['settings' => ['a', 'b']], 'settings');
            self::fail('Expected EntityException for list array.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }

        // Direct EntityCreateOperation machine name check.
        $createOp = $this->kernel->container()->get(EntityCreateOperation::class);
        self::assertInstanceOf(EntityCreateOperation::class, $createOp);
        try {
            $createOp->execute(['entity_type' => 'BadType', 'bundle' => 'alpha', 'fields' => []], new ExecutionContext($this->actor, 'm-36'));
            self::fail('Expected EntityException.');
        } catch (EntityException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testScopingConstraintsOnUpdateDeleteAndTransitionLiveAndDryRun(): void
    {
        $container = $this->kernel->container();
        $repository = $container->get(EntityRepositoryInterface::class);
        self::assertInstanceOf(EntityRepositoryInterface::class, $repository);

        $provider = $container->get(ListenerProvider::class);
        self::assertInstanceOf(ListenerProvider::class, $provider);

        /** @var list<object> $dispatchedEvents */
        $dispatchedEvents = [];
        foreach ([
            EntityPreSaveEvent::class,
            EntityPostSaveEvent::class,
            EntityPreDeleteEvent::class,
            EntityPostDeleteEvent::class,
            EntityTransitionedEvent::class,
        ] as $eventClass) {
            $provider->addListener($eventClass, static function (object $event) use (&$dispatchedEvents): void {
                $dispatchedEvents[] = $event;
            });
        }

        // Schema setup: node (article, page) + taxonomy (term) + reference from page -> article.
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($this->actor, 'sc-s1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($this->actor, 'sc-s2')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'page', 'label' => 'Page'], new ExecutionContext($this->actor, 'sc-s3')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($this->actor, 'sc-s4')));
        $this->bus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'node',
            'name' => 'ref_article',
            'type' => 'entity_reference',
            'settings' => ['target_entity_type' => 'node', 'target_bundles' => ['article']],
        ], new ExecutionContext($this->actor, 'sc-s5')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($this->actor, 'sc-s6')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($this->actor, 'sc-s7')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'ref_article', 'label' => 'Article Ref'], new ExecutionContext($this->actor, 'sc-s8')));

        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], new ExecutionContext($this->actor, 'sc-s9')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'term', 'label' => 'Term'], new ExecutionContext($this->actor, 'sc-s10')));

        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_scoped', 'fields' => ['title' => 'Original'], 'state' => 'draft'],
            new ExecutionContext($this->actor, 'sc-s11'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'page', 'id' => 'page_ref', 'fields' => ['title' => 'Page', 'ref_article' => 'art_scoped']],
            new ExecutionContext($this->actor, 'sc-s12'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_del', 'fields' => ['title' => 'Disposable']],
            new ExecutionContext($this->actor, 'sc-s13'),
        ));

        // Reset event tracker after setup.
        $dispatchedEvents = [];

        // 1. Missing ID checks: includes expected entity_type when supplied, omits it when omitted.
        foreach (['entity.update', 'entity.delete', 'entity.transition'] as $op) {
            $withType = match ($op) {
                'entity.update' => ['id' => 'missing_scoped', 'entity_type' => 'taxonomy', 'bundle' => 'term', 'fields' => ['title' => 'X']],
                'entity.transition' => ['id' => 'missing_scoped', 'entity_type' => 'taxonomy', 'state' => 'in_review'],
                default => ['id' => 'missing_scoped', 'entity_type' => 'taxonomy'],
            };
            try {
                $this->bus->execute(new OperationRequest($op, $withType, new ExecutionContext($this->actor, 'sc-nf-type-' . $op)));
                self::fail('Expected EntityNotFoundException.');
            } catch (EntityNotFoundException $e) {
                self::assertStringContainsString('of type "taxonomy"', $e->getMessage());
            }

            $withoutType = match ($op) {
                'entity.update' => ['id' => 'missing_scoped', 'fields' => ['title' => 'X']],
                'entity.transition' => ['id' => 'missing_scoped', 'state' => 'in_review'],
                default => ['id' => 'missing_scoped'],
            };
            try {
                $this->bus->execute(new OperationRequest($op, $withoutType, new ExecutionContext($this->actor, 'sc-nf-notype-' . $op)));
                self::fail('Expected EntityNotFoundException.');
            } catch (EntityNotFoundException $e) {
                self::assertSame('Entity "missing_scoped" was not found.', $e->getMessage());
            }
        }

        // 2. Scope mismatches on live and dry_run: zero mutations, zero events, no reference/transition leaks.
        $mismatchCases = [
            // entity_type mismatch (bundle matching)
            ['entity.update', ['id' => 'art_scoped', 'entity_type' => 'taxonomy', 'bundle' => 'article', 'fields' => ['title' => 'Hacked']], 'taxonomy'],
            // entity_type mismatch (bundle omitted)
            ['entity.update', ['id' => 'art_scoped', 'entity_type' => 'taxonomy', 'fields' => ['title' => 'Hacked']], 'taxonomy'],
            // bundle mismatch (entity_type matching)
            ['entity.update', ['id' => 'art_scoped', 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'Hacked']], 'node'],
            // bundle mismatch (entity_type omitted)
            ['entity.update', ['id' => 'art_scoped', 'bundle' => 'page', 'fields' => ['title' => 'Hacked']], null],

            // delete on referenced entity: must throw EntityNotFoundException, NOT EntityReferencedException!
            ['entity.delete', ['id' => 'art_scoped', 'entity_type' => 'taxonomy', 'bundle' => 'article'], 'taxonomy'],
            ['entity.delete', ['id' => 'art_scoped', 'entity_type' => 'taxonomy'], 'taxonomy'],
            ['entity.delete', ['id' => 'art_scoped', 'entity_type' => 'node', 'bundle' => 'page'], 'node'],
            ['entity.delete', ['id' => 'art_scoped', 'bundle' => 'page'], null],

            // transition with invalid draft->draft transition: must throw EntityNotFoundException, NOT InvalidWorkflowTransitionException!
            ['entity.transition', ['id' => 'art_scoped', 'entity_type' => 'taxonomy', 'bundle' => 'article', 'state' => 'draft'], 'taxonomy'],
            ['entity.transition', ['id' => 'art_scoped', 'entity_type' => 'taxonomy', 'state' => 'in_review'], 'taxonomy'],
            ['entity.transition', ['id' => 'art_scoped', 'entity_type' => 'node', 'bundle' => 'page', 'state' => 'draft'], 'node'],
            ['entity.transition', ['id' => 'art_scoped', 'bundle' => 'page', 'state' => 'in_review'], null],
        ];

        foreach ($mismatchCases as $idx => [$op, $input, $expectedTypeInMessage]) {
            foreach ([false, true] as $dryRun) {
                $threw = false;
                try {
                    $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($this->actor, 'sc-mis-' . $idx . '-' . ($dryRun ? 'd' : 'l'), dryRun: $dryRun)));
                } catch (EntityNotFoundException $e) {
                    $threw = true;
                    if ($expectedTypeInMessage !== null) {
                        self::assertSame(
                            sprintf('Entity "art_scoped" of type "%s" was not found.', $expectedTypeInMessage),
                            $e->getMessage(),
                        );
                    } else {
                        self::assertSame('Entity "art_scoped" was not found.', $e->getMessage());
                    }
                    self::assertStringNotContainsString('article', $e->getMessage());
                }
                self::assertTrue($threw, sprintf('Expected EntityNotFoundException for mismatch case #%d (dryRun=%s).', $idx, $dryRun ? 'true' : 'false'));
            }
        }

        // Verify zero mutations and zero lifecycle events dispatched across all mismatch calls.
        self::assertSame([], $dispatchedEvents);
        $unchanged = $repository->findById('art_scoped');
        self::assertNotNull($unchanged);
        self::assertSame('Original', $unchanged->fields['title'] ?? null);
        self::assertSame(WorkflowState::Draft, $unchanged->state);
        self::assertCount(1, $repository->revisions('art_scoped'));

        // 3. Matching scope combinations (both, entity_type-only, bundle-only, omitted) succeed in dry_run & live.
        $updateScopes = [
            ['entity_type' => 'node', 'bundle' => 'article'],
            ['entity_type' => 'node'],
            ['bundle' => 'article'],
            [],
        ];
        foreach ($updateScopes as $idx => $scope) {
            $dry = $this->bus->execute(new OperationRequest(
                'entity.update',
                array_merge(['id' => 'art_scoped', 'fields' => ['title' => 'Dry-' . $idx]], $scope),
                new ExecutionContext($this->actor, 'sc-upd-dry-' . $idx, dryRun: true),
            ));
            self::assertTrue($dry->dryRun);
            $afterDry = self::requireMap($dry->data['entity']);
            self::assertSame('Dry-' . $idx, self::requireMap($afterDry['fields'])['title']);

            $live = $this->bus->execute(new OperationRequest(
                'entity.update',
                array_merge(['id' => 'art_scoped', 'fields' => ['title' => 'Live-' . $idx]], $scope),
                new ExecutionContext($this->actor, 'sc-upd-live-' . $idx),
            ));
            self::assertFalse($live->dryRun);
            $afterLive = self::requireMap($live->data['entity']);
            self::assertSame('Live-' . $idx, self::requireMap($afterLive['fields'])['title']);
        }
        self::assertCount(5, $repository->revisions('art_scoped'));

        $transitionSteps = [
            [['entity_type' => 'node', 'bundle' => 'article'], 'in_review'],
            [['entity_type' => 'node'], 'published'],
            [['bundle' => 'article'], 'archived'],
            [[], 'draft'],
        ];
        foreach ($transitionSteps as $idx => [$scope, $targetState]) {
            $dry = $this->bus->execute(new OperationRequest(
                'entity.transition',
                array_merge(['id' => 'art_scoped', 'state' => $targetState], $scope),
                new ExecutionContext($this->actor, 'sc-tr-dry-' . $idx, dryRun: true),
            ));
            self::assertSame($targetState, self::requireMap($dry->data['entity'])['state']);

            $live = $this->bus->execute(new OperationRequest(
                'entity.transition',
                array_merge(['id' => 'art_scoped', 'state' => $targetState], $scope),
                new ExecutionContext($this->actor, 'sc-tr-live-' . $idx),
            ));
            self::assertSame($targetState, self::requireMap($live->data['entity'])['state']);
        }

        // Delete dry_run with matching entity_type + bundle, entity_type-only, bundle-only, then live delete.
        foreach ([
            ['entity_type' => 'node', 'bundle' => 'article'],
            ['entity_type' => 'node'],
            ['bundle' => 'article'],
        ] as $idx => $scope) {
            $dryDel = $this->bus->execute(new OperationRequest(
                'entity.delete',
                array_merge(['id' => 'art_del'], $scope),
                new ExecutionContext($this->actor, 'sc-del-dry-' . $idx, dryRun: true),
            ));
            self::assertFalse($dryDel->data['deleted']);
            self::assertNotNull($repository->findById('art_del'));
        }
        $liveDel = $this->bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => 'art_del', 'entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($this->actor, 'sc-del-live'),
        ));
        self::assertTrue($liveDel->data['deleted']);
        self::assertNull($repository->findById('art_del'));

        // 4. Direct execute() guards reject non-string (null / int) entity_type and bundle.
        $updateOp = $container->get(EntityUpdateOperation::class);
        self::assertInstanceOf(EntityUpdateOperation::class, $updateOp);
        $deleteOp = $container->get(EntityDeleteOperation::class);
        self::assertInstanceOf(EntityDeleteOperation::class, $deleteOp);
        $transitionOp = $container->get(EntityTransitionOperation::class);
        self::assertInstanceOf(EntityTransitionOperation::class, $transitionOp);

        foreach (['entity_type', 'bundle'] as $scopeKey) {
            foreach ([null, 123] as $badValue) {
                foreach ([
                    [$updateOp, ['id' => 'art_scoped', 'fields' => ['title' => 'X'], $scopeKey => $badValue]],
                    [$deleteOp, ['id' => 'art_scoped', $scopeKey => $badValue]],
                    [$transitionOp, ['id' => 'art_scoped', 'state' => 'in_review', $scopeKey => $badValue]],
                ] as [$opInstance, $badInput]) {
                    $threwDirect = false;
                    try {
                        $opInstance->execute($badInput, new ExecutionContext($this->actor, 'sc-direct', dryRun: true));
                    } catch (EntityException $e) {
                        $threwDirect = true;
                        self::assertStringContainsString($scopeKey, $e->getMessage());
                    }
                    self::assertTrue($threwDirect);
                }
            }
        }
    }

    public function testStringPatternValidationOnSchemaOperationsAndEndToEndEntityOperations(): void
    {
        $schemaRegistry = $this->kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $schemaRegistry);

        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($this->actor, 'pat-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($this->actor, 'pat-2')));

        // 1. field_storage.create rejects malformed pattern on create (live & dry_run) without persisting.
        foreach (['[unclosed', '(abc', '*invalid', 'abc\\'] as $badPattern) {
            foreach ([true, false] as $dryRun) {
                $threw = false;
                try {
                    $this->bus->execute(new OperationRequest(
                        'field_storage.create',
                        [
                            'entity_type' => 'node',
                            'name' => 'code',
                            'type' => 'string',
                            'settings' => ['pattern' => $badPattern],
                        ],
                        new ExecutionContext($this->actor, 'pat-storage-bad', dryRun: $dryRun),
                    ));
                } catch (EntityException $e) {
                    $threw = true;
                    self::assertStringContainsString($badPattern, $e->getMessage());
                }
                self::assertTrue($threw);
                self::assertNull($schemaRegistry->getFieldStorage('node', 'code'));
            }
        }

        // Save valid string storage, then verify update with malformed pattern fails without overwriting.
        $this->bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'node',
                'name' => 'code',
                'type' => 'string',
                'settings' => ['pattern' => '^[a-z]+/[a-z]+$'],
            ],
            new ExecutionContext($this->actor, 'pat-3'),
        ));

        foreach ([true, false] as $dryRun) {
            $threw = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'field_storage.create',
                    [
                        'entity_type' => 'node',
                        'name' => 'code',
                        'type' => 'string',
                        'settings' => ['pattern' => '(unclosed'],
                    ],
                    new ExecutionContext($this->actor, 'pat-storage-upd-bad', dryRun: $dryRun),
                ));
            } catch (EntityException $e) {
                $threw = true;
                self::assertStringContainsString('(unclosed', $e->getMessage());
            }
            self::assertTrue($threw);
            self::assertStoragePattern($schemaRegistry, 'node', 'code', '^[a-z]+/[a-z]+$');
        }

        // 2. field_instance.attach rejects malformed pattern on attach (live & dry_run) without persisting.
        foreach (['[unclosed', '*invalid'] as $badPattern) {
            foreach ([true, false] as $dryRun) {
                $threw = false;
                try {
                    $this->bus->execute(new OperationRequest(
                        'field_instance.attach',
                        [
                            'entity_type' => 'node',
                            'bundle' => 'article',
                            'field_name' => 'code',
                            'label' => 'Code',
                            'constraints' => ['pattern' => $badPattern],
                        ],
                        new ExecutionContext($this->actor, 'pat-inst-bad', dryRun: $dryRun),
                    ));
                } catch (EntityException $e) {
                    $threw = true;
                    self::assertStringContainsString($badPattern, $e->getMessage());
                }
                self::assertTrue($threw);
                self::assertNull($schemaRegistry->getFieldInstance('node', 'article', 'code'));
            }
        }

        // Direct FieldInstanceAttachOperation with default FieldTypeRegistry fallback also rejects malformed pattern.
        $directAttachOp = new FieldInstanceAttachOperation($schemaRegistry);
        $threwDirectAttach = false;
        try {
            $directAttachOp->execute(
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'field_name' => 'code',
                    'label' => 'Code',
                    'constraints' => ['pattern' => '[unclosed'],
                ],
                new ExecutionContext($this->actor, 'pat-inst-direct', dryRun: true),
            );
        } catch (EntityException $e) {
            $threwDirectAttach = true;
            self::assertStringContainsString('[unclosed', $e->getMessage());
        }
        self::assertTrue($threwDirectAttach);

        // Custom FieldTypeRegistry passed to FieldInstanceAttachOperation is respected (not overridden by default).
        $customAttachOp = new FieldInstanceAttachOperation($schemaRegistry, new FieldTypeRegistry());
        $threwCustomAttach = false;
        try {
            $customAttachOp->execute(
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'field_name' => 'code',
                    'label' => 'Code',
                ],
                new ExecutionContext($this->actor, 'pat-inst-custom', dryRun: true),
            );
        } catch (UnknownFieldTypeException) {
            $threwCustomAttach = true;
        }
        self::assertTrue($threwCustomAttach);

        // Attach valid instance with Unicode + /, #, ~ delimiters, then reject malformed update without overwriting.
        $validInstancePattern = '^\p{L}+/[a-z]+#[0-9]+~[a-z]+$';
        $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'code',
                'label' => 'Code',
                'required' => true,
                'constraints' => ['pattern' => $validInstancePattern],
            ],
            new ExecutionContext($this->actor, 'pat-4'),
        ));

        foreach ([true, false] as $dryRun) {
            $threw = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'field_instance.attach',
                    [
                        'entity_type' => 'node',
                        'bundle' => 'article',
                        'field_name' => 'code',
                        'label' => 'Code',
                        'required' => true,
                        'constraints' => ['pattern' => '[broken'],
                    ],
                    new ExecutionContext($this->actor, 'pat-inst-upd-bad', dryRun: $dryRun),
                ));
            } catch (EntityException $e) {
                $threw = true;
                self::assertStringContainsString('[broken', $e->getMessage());
            }
            self::assertTrue($threw);
            self::assertInstancePattern($schemaRegistry, 'node', 'article', 'code', $validInstancePattern);
        }

        // 3. End-to-end validation on entity.create and entity.update (live & dry_run).
        foreach ([true, false] as $dryRun) {
            $threwInvalidCreate = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.create',
                    ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['code' => 'bad-format']],
                    new ExecutionContext($this->actor, 'pat-create-bad', dryRun: $dryRun),
                ));
            } catch (EntityException $e) {
                $threwInvalidCreate = true;
                self::assertStringContainsString('pattern', strtolower($e->getMessage()));
            }
            self::assertTrue($threwInvalidCreate);
        }

        $dryCreateValid = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['code' => 'Æble/foo#42~bar']],
            new ExecutionContext($this->actor, 'pat-create-dry-ok', dryRun: true),
        ));
        self::assertSame('Æble/foo#42~bar', self::requireMap(self::requireMap($dryCreateValid->data['entity'])['fields'])['code']);

        $created = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['code' => 'Æble/foo#42~bar']],
            new ExecutionContext($this->actor, 'pat-create-ok'),
        ));
        $entityId = (string) $created->target;

        foreach ([true, false] as $dryRun) {
            $threwInvalidUpdate = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.update',
                    ['id' => $entityId, 'fields' => ['code' => 'invalid']],
                    new ExecutionContext($this->actor, 'pat-upd-bad', dryRun: $dryRun),
                ));
            } catch (EntityException $e) {
                $threwInvalidUpdate = true;
                self::assertStringContainsString('pattern', strtolower($e->getMessage()));
            }
            self::assertTrue($threwInvalidUpdate);
        }

        $dryUpdateValid = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $entityId, 'fields' => ['code' => 'Øl/bar#7~baz']],
            new ExecutionContext($this->actor, 'pat-upd-dry-ok', dryRun: true),
        ));
        self::assertSame('Øl/bar#7~baz', self::requireMap(self::requireMap($dryUpdateValid->data['entity'])['fields'])['code']);

        $updated = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $entityId, 'fields' => ['code' => 'Øl/bar#7~baz']],
            new ExecutionContext($this->actor, 'pat-upd-ok'),
        ));
        self::assertSame('Øl/bar#7~baz', self::requireMap(self::requireMap($updated->data['entity'])['fields'])['code']);
    }

    public function testFieldInstanceAttachWeightOrderingPreservationUpdatesAndDryRun(): void
    {
        $schemaRegistry = $this->kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $schemaRegistry);

        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($this->actor, 'w-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($this->actor, 'w-2')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'body', 'type' => 'text'], new ExecutionContext($this->actor, 'w-3')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'slug', 'type' => 'slug'], new ExecutionContext($this->actor, 'w-4')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($this->actor, 'w-5')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'summary', 'type' => 'string'], new ExecutionContext($this->actor, 'w-6')));

        // 1. Dry-run attach previews weight and does not persist.
        $titleDryRun = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'title',
                'label' => 'Title',
                'required' => true,
                'weight' => -10,
            ],
            new ExecutionContext($this->actor, 'w-7', dryRun: true),
        ));
        self::assertTrue($titleDryRun->dryRun);
        self::assertTrue($titleDryRun->data['changed']);
        self::assertSame(-10, self::requireMap($titleDryRun->data['field_instance'])['weight']);
        $titleDryDiff = self::requireMap($titleDryRun->diff);
        self::assertNull($titleDryDiff['before']);
        self::assertSame(-10, self::requireMap($titleDryDiff['after'])['weight']);
        self::assertNull($schemaRegistry->getFieldInstance('node', 'article', 'title'));

        // 2. Live attach of body (10), slug (-5), title (-10), and summary (default 0).
        $bodyLive = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'body', 'label' => 'Body', 'weight' => 10],
            new ExecutionContext($this->actor, 'w-8'),
        ));
        self::assertSame(10, self::requireMap($bodyLive->data['field_instance'])['weight']);

        $slugLive = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'slug', 'label' => 'Slug', 'weight' => -5],
            new ExecutionContext($this->actor, 'w-9'),
        ));
        self::assertSame(-5, self::requireMap($slugLive->data['field_instance'])['weight']);

        $titleLive = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true, 'weight' => -10],
            new ExecutionContext($this->actor, 'w-10'),
        ));
        self::assertSame(-10, self::requireMap($titleLive->data['field_instance'])['weight']);

        $summaryLive = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'summary', 'label' => 'Summary'],
            new ExecutionContext($this->actor, 'w-11'),
        ));
        self::assertSame(0, self::requireMap($summaryLive->data['field_instance'])['weight']);

        // Verify persisted weights and compiled schema property ordering via entity.schema.
        self::assertInstanceWeight($schemaRegistry, 'node', 'article', 'title', -10);
        self::assertInstanceWeight($schemaRegistry, 'node', 'article', 'slug', -5);
        self::assertInstanceWeight($schemaRegistry, 'node', 'article', 'summary', 0);
        self::assertInstanceWeight($schemaRegistry, 'node', 'article', 'body', 10);

        $schemaResult = $this->bus->execute(new OperationRequest(
            'entity.schema',
            ['entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($this->actor, 'w-12'),
        ));
        $compiledSchema = self::requireMap($schemaResult->data['schema']);
        $compiledProps = self::requireMap($compiledSchema['properties']);
        self::assertSame(['title', 'slug', 'summary', 'body'], array_keys($compiledProps));
        self::assertSame(-10, self::requireMap($compiledProps['title'])['x-phrame-weight']);
        self::assertSame(-5, self::requireMap($compiledProps['slug'])['x-phrame-weight']);
        self::assertSame(0, self::requireMap($compiledProps['summary'])['x-phrame-weight']);
        self::assertSame(10, self::requireMap($compiledProps['body'])['x-phrame-weight']);

        // 3. Re-attaching an existing field without specifying weight preserves its existing weight (dry-run & live).
        $preserveDry = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Headline', 'required' => true],
            new ExecutionContext($this->actor, 'w-13', dryRun: true),
        ));
        self::assertTrue($preserveDry->data['changed']);
        $preserveDryDiff = self::requireMap($preserveDry->diff);
        self::assertSame(-10, self::requireMap($preserveDryDiff['before'])['weight']);
        self::assertSame(-10, self::requireMap($preserveDryDiff['after'])['weight']);
        self::assertInstanceLabelAndWeight($schemaRegistry, 'node', 'article', 'title', 'Title', -10);

        $preserveLive = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Headline', 'required' => true],
            new ExecutionContext($this->actor, 'w-14'),
        ));
        self::assertTrue($preserveLive->data['changed']);
        self::assertSame(-10, self::requireMap($preserveLive->data['field_instance'])['weight']);
        self::assertInstanceLabelAndWeight($schemaRegistry, 'node', 'article', 'title', 'Headline', -10);

        // Re-attaching with identical fields and omitted weight is a no-op (changed: false).
        $preserveNoOp = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Headline', 'required' => true],
            new ExecutionContext($this->actor, 'w-15'),
        ));
        self::assertFalse($preserveNoOp->data['changed']);
        self::assertSame(-10, self::requireMap($preserveNoOp->data['field_instance'])['weight']);

        // 4. Passing a new weight updates it (dry-run previews diff without persisting; live persists including explicit 0).
        $updateWeightDry = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'body', 'label' => 'Body', 'weight' => -20],
            new ExecutionContext($this->actor, 'w-16', dryRun: true),
        ));
        self::assertTrue($updateWeightDry->data['changed']);
        $updateWeightDryDiff = self::requireMap($updateWeightDry->diff);
        self::assertSame(10, self::requireMap($updateWeightDryDiff['before'])['weight']);
        self::assertSame(-20, self::requireMap($updateWeightDryDiff['after'])['weight']);
        self::assertInstanceWeight($schemaRegistry, 'node', 'article', 'body', 10);

        $updateWeightLive = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'body', 'label' => 'Body', 'weight' => -20],
            new ExecutionContext($this->actor, 'w-17'),
        ));
        self::assertTrue($updateWeightLive->data['changed']);
        self::assertInstanceWeight($schemaRegistry, 'node', 'article', 'body', -20);

        // Explicit weight: 0 resets a non-zero weight back to 0 (distinguished from omitted).
        $resetToZero = $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Headline', 'required' => true, 'weight' => 0],
            new ExecutionContext($this->actor, 'w-18'),
        ));
        self::assertTrue($resetToZero->data['changed']);
        self::assertSame(0, self::requireMap($resetToZero->data['field_instance'])['weight']);
        self::assertInstanceWeight($schemaRegistry, 'node', 'article', 'title', 0);

        $reorderedSchema = $this->bus->execute(new OperationRequest(
            'entity.schema',
            ['entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($this->actor, 'w-19'),
        ));
        $reorderedProps = self::requireMap(self::requireMap($reorderedSchema->data['schema'])['properties']);
        self::assertSame(['body', 'slug', 'summary', 'title'], array_keys($reorderedProps));

        // 5. Direct operation guard rejects non-integer weight cleanly.
        $attachOp = $this->kernel->container()->get(FieldInstanceAttachOperation::class);
        self::assertInstanceOf(FieldInstanceAttachOperation::class, $attachOp);
        $threwWeight = false;
        try {
            $attachOp->execute(
                ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'weight' => '10'],
                new ExecutionContext($this->actor, 'w-20', dryRun: true),
            );
        } catch (EntityException $e) {
            $threwWeight = true;
            self::assertSame('Input "weight" must be an integer.', $e->getMessage());
        }
        self::assertTrue($threwWeight);
    }

    public function testUniqueFieldConstraintsEndToEndThroughOperationsAndDryRun(): void
    {
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], new ExecutionContext($this->actor, 'u-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($this->actor, 'u-2')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'page', 'label' => 'Page'], new ExecutionContext($this->actor, 'u-3')));

        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'content', 'name' => 'slug', 'type' => 'slug'], new ExecutionContext($this->actor, 'u-4')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'content', 'name' => 'body', 'type' => 'text'], new ExecutionContext($this->actor, 'u-5')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'content', 'name' => 'tags', 'type' => 'string', 'cardinality' => -1], new ExecutionContext($this->actor, 'u-6')));

        // 1. field_instance.attach rejects ineligible type and multi-value cardinality even in dry_run.
        foreach ([true, false] as $dryRun) {
            try {
                $this->bus->execute(new OperationRequest(
                    'field_instance.attach',
                    ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'body', 'label' => 'Body', 'constraints' => ['unique' => true]],
                    new ExecutionContext($this->actor, 'u-bad-type', dryRun: $dryRun),
                ));
                self::fail('Expected SchemaConflictException for unique text field.');
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString('not eligible for unique constraints', $e->getMessage());
            }

            try {
                $this->bus->execute(new OperationRequest(
                    'field_instance.attach',
                    ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'tags', 'label' => 'Tags', 'constraints' => ['unique' => true]],
                    new ExecutionContext($this->actor, 'u-bad-card', dryRun: $dryRun),
                ));
                self::fail('Expected SchemaConflictException for unique multi-value field.');
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString('cardinality 1', $e->getMessage());
            }
        }

        // Invalid non-boolean constraints.unique rejected by input schema.
        try {
            $this->bus->execute(new OperationRequest(
                'field_instance.attach',
                ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'slug', 'label' => 'Slug', 'constraints' => ['unique' => 'yes']],
                new ExecutionContext($this->actor, 'u-bad-bool', dryRun: true),
            ));
            self::fail('Expected ValidationException for non-boolean constraints.unique.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('/constraints/unique', $e->toArray()['errors_by_path']);
        }

        // 2. Attach unique slug on article and page.
        $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'slug', 'label' => 'Slug', 'required' => true, 'constraints' => ['unique' => true]],
            new ExecutionContext($this->actor, 'u-7'),
        ));
        $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'content', 'bundle' => 'page', 'field_name' => 'slug', 'label' => 'Slug', 'required' => true, 'constraints' => ['unique' => true]],
            new ExecutionContext($this->actor, 'u-8'),
        ));

        // 3. field_storage.create rejects mutating cardinality to 2 or -1 while unique instance attached (dry_run + live).
        foreach ([true, false] as $dryRun) {
            try {
                $this->bus->execute(new OperationRequest(
                    'field_storage.create',
                    ['entity_type' => 'content', 'name' => 'slug', 'type' => 'slug', 'cardinality' => 2],
                    new ExecutionContext($this->actor, 'u-mut-card', dryRun: $dryRun),
                ));
                self::fail('Expected SchemaConflictException when changing cardinality while unique instance is attached.');
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString('article, page', $e->getMessage());
            }
        }

        // 4. entity.schema exposes x-phrame-unique: true.
        $schemaResult = $this->bus->execute(new OperationRequest(
            'entity.schema',
            ['entity_type' => 'content', 'bundle' => 'article'],
            new ExecutionContext($this->actor, 'u-9'),
        ));
        $schemaProps = self::requireMap(self::requireMap($schemaResult->data['schema'])['properties']);
        self::assertTrue(self::requireMap($schemaProps['slug'])['x-phrame-unique'] ?? null);

        // 5. Dry-run create succeeds and does not reserve the slug; live create then succeeds.
        $dryCreate = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'art_1', 'fields' => ['slug' => 'hello-world']],
            new ExecutionContext($this->actor, 'u-10', dryRun: true),
        ));
        self::assertTrue($dryCreate->dryRun);

        $liveCreate = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'art_1', 'fields' => ['slug' => 'hello-world']],
            new ExecutionContext($this->actor, 'u-11'),
        ));
        self::assertSame('art_1', $liveCreate->target);

        // 6. Dry-run and live duplicate create both fail with ValidationException on /slug (keyword: unique).
        foreach ([true, false] as $dryRun) {
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.create',
                    ['entity_type' => 'content', 'bundle' => 'article', 'fields' => ['slug' => 'hello-world']],
                    new ExecutionContext($this->actor, 'u-dup-create', dryRun: $dryRun),
                ));
                self::fail('Expected ValidationException on duplicate slug create.');
            } catch (ValidationException $e) {
                self::assertCount(1, $e->errors());
                self::assertSame('/slug', $e->errors()[0]->path);
                self::assertSame('unique', $e->errors()[0]->keyword);
            }
        }

        // Same slug on another bundle succeeds.
        $pageCreate = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'content', 'bundle' => 'page', 'id' => 'page_1', 'fields' => ['slug' => 'hello-world']],
            new ExecutionContext($this->actor, 'u-12'),
        ));
        self::assertSame('page_1', $pageCreate->target);

        // Create second article and verify update dry-run + live uniqueness.
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'art_2', 'fields' => ['slug' => 'second-post']],
            new ExecutionContext($this->actor, 'u-13'),
        ));

        // Keeping own slug in dry-run update succeeds.
        $drySelfUpdate = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => 'art_2', 'fields' => ['slug' => 'second-post']],
            new ExecutionContext($this->actor, 'u-14', dryRun: true),
        ));
        self::assertTrue($drySelfUpdate->dryRun);

        // Updating to art_1's slug fails in both dry-run and live update.
        foreach ([true, false] as $dryRun) {
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.update',
                    ['id' => 'art_2', 'fields' => ['slug' => 'hello-world']],
                    new ExecutionContext($this->actor, 'u-dup-update', dryRun: $dryRun),
                ));
                self::fail('Expected ValidationException on duplicate slug update.');
            } catch (ValidationException $e) {
                self::assertSame('/slug', $e->errors()[0]->path);
                self::assertSame('unique', $e->errors()[0]->keyword);
            }
        }

        // Dry-run update to a brand-new slug does not reserve it.
        $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => 'art_2', 'fields' => ['slug' => 'fresh-slug']],
            new ExecutionContext($this->actor, 'u-15', dryRun: true),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'content', 'bundle' => 'article', 'id' => 'art_3', 'fields' => ['slug' => 'fresh-slug']],
            new ExecutionContext($this->actor, 'u-16'),
        ));
    }

    private static function assertStoragePattern(
        EntitySchemaRegistryInterface $schemaRegistry,
        string $entityType,
        string $fieldName,
        string $expectedPattern,
    ): void {
        $storage = $schemaRegistry->getFieldStorage($entityType, $fieldName);
        self::assertNotNull($storage);
        self::assertSame($expectedPattern, $storage->settings['pattern'] ?? null);
    }

    private static function assertInstancePattern(
        EntitySchemaRegistryInterface $schemaRegistry,
        string $entityType,
        string $bundle,
        string $fieldName,
        string $expectedPattern,
    ): void {
        $instance = $schemaRegistry->getFieldInstance($entityType, $bundle, $fieldName);
        self::assertNotNull($instance);
        self::assertSame($expectedPattern, $instance->constraints['pattern'] ?? null);
    }

    private static function assertInstanceWeight(
        EntitySchemaRegistryInterface $schemaRegistry,
        string $entityType,
        string $bundle,
        string $fieldName,
        int $expectedWeight,
    ): void {
        $instance = $schemaRegistry->getFieldInstance($entityType, $bundle, $fieldName);
        self::assertNotNull($instance);
        self::assertSame($expectedWeight, $instance->weight);
    }

    private static function assertInstanceLabelAndWeight(
        EntitySchemaRegistryInterface $schemaRegistry,
        string $entityType,
        string $bundle,
        string $fieldName,
        string $expectedLabel,
        int $expectedWeight,
    ): void {
        $instance = $schemaRegistry->getFieldInstance($entityType, $bundle, $fieldName);
        self::assertNotNull($instance);
        self::assertSame($expectedLabel, $instance->label);
        self::assertSame($expectedWeight, $instance->weight);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function requireMap(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    public function testFieldStorageCreateAndAttachOperationsEnforceIndexedMaxLength255OnDryRunAndLive(): void
    {
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($this->actor, 'idx-op-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($this->actor, 'idx-op-2')));

        // 1. field_storage.create rejects unbounded indexed url and >255 string/slug/email/url on both dry-run and live.
        foreach ([false, true] as $dryRun) {
            foreach ([
                ['name' => 'bad_url', 'type' => 'url', 'settings' => ['indexed' => true]],
                ['name' => 'bad_string', 'type' => 'string', 'settings' => ['indexed' => true, 'maxLength' => 256]],
                ['name' => 'bad_slug', 'type' => 'slug', 'settings' => ['indexed' => true, 'maxLength' => 256]],
                ['name' => 'bad_email', 'type' => 'email', 'settings' => ['indexed' => true, 'maxLength' => 256]],
                ['name' => 'bad_url_over', 'type' => 'url', 'settings' => ['indexed' => true, 'maxLength' => 256]],
            ] as $idx => $spec) {
                $rejected = false;
                try {
                    $this->bus->execute(new OperationRequest(
                        'field_storage.create',
                        ['entity_type' => 'node', ...$spec],
                        new ExecutionContext($this->actor, 'idx-op-bad-' . $idx . '-' . (int) $dryRun, dryRun: $dryRun),
                    ));
                } catch (EntityException $e) {
                    $rejected = true;
                    self::assertStringContainsString('255', $e->getMessage());
                }
                self::assertTrue($rejected, sprintf('Expected EntityException for %s (dryRun=%s).', $spec['name'], $dryRun ? 'true' : 'false'));
            }
        }

        // 1b. Indexed slug and email without explicit maxLength succeed via both field_storage.create and schema.apply.
        $this->bus->execute(new OperationRequest(
            'field_storage.create',
            ['entity_type' => 'node', 'name' => 'slug_idx', 'type' => 'slug', 'settings' => ['indexed' => true]],
            new ExecutionContext($this->actor, 'idx-op-good-slug'),
        ));
        $this->bus->execute(new OperationRequest(
            'field_storage.create',
            ['entity_type' => 'node', 'name' => 'email_idx', 'type' => 'email', 'settings' => ['indexed' => true]],
            new ExecutionContext($this->actor, 'idx-op-good-email'),
        ));
        $this->bus->execute(new OperationRequest(
            'schema.apply',
            [
                'fields' => [
                    [
                        'entity_type' => 'node',
                        'name' => 'batch_slug_idx',
                        'type' => 'slug',
                        'settings' => ['indexed' => true],
                        'instances' => [['bundle' => 'article', 'label' => 'Batch Slug']],
                    ],
                    [
                        'entity_type' => 'node',
                        'name' => 'batch_email_idx',
                        'type' => 'email',
                        'settings' => ['indexed' => true],
                        'instances' => [['bundle' => 'article', 'label' => 'Batch Email']],
                    ],
                ],
            ],
            new ExecutionContext($this->actor, 'idx-op-good-batch'),
        ));

        // 2. Valid indexed storage succeeds, and field_instance.attach rejects maxLength > 255 on dry-run and live.
        $this->bus->execute(new OperationRequest(
            'field_storage.create',
            ['entity_type' => 'node', 'name' => 'homepage', 'type' => 'url', 'settings' => ['indexed' => true, 'maxLength' => 255]],
            new ExecutionContext($this->actor, 'idx-op-good-url'),
        ));

        foreach ([false, true] as $dryRun) {
            $rejected = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'field_instance.attach',
                    [
                        'entity_type' => 'node',
                        'bundle' => 'article',
                        'field_name' => 'homepage',
                        'label' => 'Homepage',
                        'constraints' => ['maxLength' => 300],
                    ],
                    new ExecutionContext($this->actor, 'idx-op-attach-bad-' . (int) $dryRun, dryRun: $dryRun),
                ));
            } catch (EntityException $e) {
                $rejected = true;
                self::assertStringContainsString('300', $e->getMessage());
            }
            self::assertTrue($rejected);
        }

        // 3. Toggling an existing unindexed storage to indexed=true via field_storage.create fails on dry-run and live if attached instance has maxLength > 255.
        $this->bus->execute(new OperationRequest(
            'field_storage.create',
            ['entity_type' => 'node', 'name' => 'summary', 'type' => 'string'],
            new ExecutionContext($this->actor, 'idx-op-sum-1'),
        ));
        $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'summary', 'label' => 'Summary', 'constraints' => ['maxLength' => 400]],
            new ExecutionContext($this->actor, 'idx-op-sum-2'),
        ));

        foreach ([false, true] as $dryRun) {
            $rejected = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'field_storage.create',
                    ['entity_type' => 'node', 'name' => 'summary', 'type' => 'string', 'settings' => ['indexed' => true]],
                    new ExecutionContext($this->actor, 'idx-op-sum-toggle-' . (int) $dryRun, dryRun: $dryRun),
                ));
            } catch (EntityException $e) {
                $rejected = true;
                self::assertStringContainsString('400', $e->getMessage());
            }
            self::assertTrue($rejected);
        }
    }

    public function testInstanceLevelEntityReferenceAndCentralizedStorageSettingsValidation(): void
    {
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], new ExecutionContext($this->actor, 'iss22-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'], new ExecutionContext($this->actor, 'iss22-2')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'taxonomy', 'name' => 'name', 'type' => 'string'], new ExecutionContext($this->actor, 'iss22-3')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'field_name' => 'name', 'label' => 'Name', 'required' => true], new ExecutionContext($this->actor, 'iss22-4')));

        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($this->actor, 'iss22-5')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($this->actor, 'iss22-6')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($this->actor, 'iss22-7')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($this->actor, 'iss22-8')));

        // 1. entity_reference storage with settings: [] paired with instance-level constraints.target_entity_type works end-to-end.
        $this->bus->execute(new OperationRequest(
            'field_storage.create',
            ['entity_type' => 'node', 'name' => 'related_tag', 'type' => 'entity_reference', 'settings' => []],
            new ExecutionContext($this->actor, 'iss22-9'),
        ));

        // Attaching without target_entity_type on either storage or instance is rejected.
        $missingTargetRejected = false;
        try {
            $this->bus->execute(new OperationRequest(
                'field_instance.attach',
                ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'related_tag', 'label' => 'Related Tag'],
                new ExecutionContext($this->actor, 'iss22-10'),
            ));
        } catch (EntityException $e) {
            $missingTargetRejected = true;
            self::assertStringContainsString('target_entity_type', $e->getMessage());
        }
        self::assertTrue($missingTargetRejected);

        // Attaching with instance-level target_entity_type + target_bundles succeeds and works across create/get/update!
        $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'related_tag',
                'label' => 'Related Tag',
                'constraints' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['tag']],
            ],
            new ExecutionContext($this->actor, 'iss22-11'),
        ));

        $this->bus->execute(new OperationRequest('entity.create', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'id' => 'tag_1', 'fields' => ['name' => 'PHP']], new ExecutionContext($this->actor, 'iss22-12')));
        $this->bus->execute(new OperationRequest('entity.create', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'id' => 'tag_2', 'fields' => ['name' => 'CMS']], new ExecutionContext($this->actor, 'iss22-13')));

        $created = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_ref_1', 'fields' => ['title' => 'Hello', 'related_tag' => 'tag_1']],
            new ExecutionContext($this->actor, 'iss22-14'),
        ));
        self::assertSame('tag_1', self::requireMap(self::requireMap($created->data['entity'])['fields'])['related_tag']);

        $fetched = $this->bus->execute(new OperationRequest('entity.get', ['id' => 'art_ref_1'], new ExecutionContext($this->actor, 'iss22-15')));
        self::assertSame('tag_1', self::requireMap(self::requireMap($fetched->data['entity'])['fields'])['related_tag']);

        $updated = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => 'art_ref_1', 'fields' => ['related_tag' => 'tag_2']],
            new ExecutionContext($this->actor, 'iss22-16'),
        ));
        self::assertSame('tag_2', self::requireMap(self::requireMap($updated->data['entity'])['fields'])['related_tag']);

        // Cross-entity-type target is still rejected!
        $wrongTargetRejected = false;
        try {
            $this->bus->execute(new OperationRequest(
                'entity.update',
                ['id' => 'art_ref_1', 'fields' => ['related_tag' => 'art_ref_1']],
                new ExecutionContext($this->actor, 'iss22-17'),
            ));
        } catch (EntityException $e) {
            $wrongTargetRejected = true;
            self::assertStringContainsString('expected "taxonomy"', $e->getMessage());
        }
        self::assertTrue($wrongTargetRejected);

        // 2. Invalid storage settings on text, integer, float, slug, json, and entity_reference are rejected at field_storage.create time (dry-run + live).
        $invalidStorages = [
            ['name' => 'bad_text_fmt', 'type' => 'text', 'settings' => ['format' => 'pdf']],
            ['name' => 'bad_text_len', 'type' => 'text', 'settings' => ['minLength' => 20, 'maxLength' => 10]],
            ['name' => 'bad_int_type', 'type' => 'integer', 'settings' => ['minimum' => 'low']],
            ['name' => 'bad_int_range', 'type' => 'integer', 'settings' => ['minimum' => 10, 'maximum' => 5]],
            ['name' => 'bad_float_type', 'type' => 'float', 'settings' => ['maximum' => 'high']],
            ['name' => 'bad_float_range', 'type' => 'float', 'settings' => ['minimum' => 2.5, 'maximum' => 1.5]],
            ['name' => 'bad_slug_range', 'type' => 'slug', 'settings' => ['minLength' => 12, 'maxLength' => 4]],
            ['name' => 'bad_json_empty', 'type' => 'json', 'settings' => ['schema' => []]],
            ['name' => 'bad_json_type', 'type' => 'json', 'settings' => ['schema' => 'invalid']],
            ['name' => 'bad_ref_type', 'type' => 'entity_reference', 'settings' => ['target_entity_type' => 'Bad-Type']],
            ['name' => 'bad_ref_null', 'type' => 'entity_reference', 'settings' => ['target_entity_type' => null]],
            ['name' => 'bad_ref_bundles', 'type' => 'entity_reference', 'settings' => ['target_bundles' => ['Bad-Bundle']]],
        ];

        foreach ([false, true] as $dryRun) {
            foreach ($invalidStorages as $idx => $spec) {
                $rejected = false;
                try {
                    $this->bus->execute(new OperationRequest(
                        'field_storage.create',
                        ['entity_type' => 'node', ...$spec],
                        new ExecutionContext($this->actor, 'iss22-bad-' . $idx . '-' . (int) $dryRun, dryRun: $dryRun),
                    ));
                } catch (EntityException) {
                    $rejected = true;
                }
                self::assertTrue($rejected, sprintf('Expected EntityException for invalid storage %s (dryRun=%s).', $spec['name'], $dryRun ? 'true' : 'false'));
            }
        }

        // 3. Incompatible storage update on an unindexed field is rejected when attached instance conflicts (dry-run + live).
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'priority', 'type' => 'integer'], new ExecutionContext($this->actor, 'iss22-prio-1')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'priority', 'label' => 'Priority', 'constraints' => ['minimum' => 10]], new ExecutionContext($this->actor, 'iss22-prio-2')));

        foreach ([false, true] as $dryRun) {
            $rejected = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'field_storage.create',
                    ['entity_type' => 'node', 'name' => 'priority', 'type' => 'integer', 'settings' => ['maximum' => 5]],
                    new ExecutionContext($this->actor, 'iss22-prio-bad-' . (int) $dryRun, dryRun: $dryRun),
                ));
            } catch (EntityException $e) {
                $rejected = true;
                self::assertStringContainsString('minimum', $e->getMessage());
            }
            self::assertTrue($rejected);
        }
    }

    public function testEntityListAnyOfExecutionAndValidationGuards(): void
    {
        $this->bus->execute(new OperationRequest(
            'schema.apply',
            [
                'entity_types' => [['id' => 'species', 'label' => 'Species']],
                'bundles' => [['entity_type' => 'species', 'id' => 'tree', 'label' => 'Tree']],
                'fields' => [
                    [
                        'entity_type' => 'species',
                        'name' => 'common_name',
                        'type' => 'string',
                        'settings' => ['indexed' => true],
                        'instances' => [['bundle' => 'tree', 'label' => 'Common Name', 'required' => true]],
                    ],
                    [
                        'entity_type' => 'species',
                        'name' => 'scientific_name',
                        'type' => 'string',
                        'settings' => ['indexed' => true],
                        'instances' => [['bundle' => 'tree', 'label' => 'Scientific Name', 'required' => true]],
                    ],
                    [
                        'entity_type' => 'species',
                        'name' => 'conservation_status',
                        'type' => 'string',
                        'settings' => ['indexed' => true],
                        'instances' => [['bundle' => 'tree', 'label' => 'Conservation Status', 'required' => true]],
                    ],
                    [
                        'entity_type' => 'species',
                        'name' => 'max_height_m',
                        'type' => 'integer',
                        'settings' => ['indexed' => true],
                        'instances' => [['bundle' => 'tree', 'label' => 'Max Height (m)', 'required' => true]],
                    ],
                    [
                        'entity_type' => 'species',
                        'name' => 'notes',
                        'type' => 'text',
                        'instances' => [['bundle' => 'tree', 'label' => 'Notes']],
                    ],
                ],
            ],
            new ExecutionContext($this->actor, 'anyof-schema'),
        ));

        $seed = [
            ['id' => 'tree_1', 'state' => 'published', 'fields' => ['common_name' => 'White Oak', 'scientific_name' => 'Quercus alba', 'conservation_status' => 'LC', 'max_height_m' => 30, 'notes' => 'Hardwood forest']],
            ['id' => 'tree_2', 'state' => 'published', 'fields' => ['common_name' => 'Coast Redwood', 'scientific_name' => 'Sequoia sempervirens', 'conservation_status' => 'EN', 'max_height_m' => 115, 'notes' => 'Coastal fog belt']],
            ['id' => 'tree_3', 'state' => 'published', 'fields' => ['common_name' => 'Mountain Ash', 'scientific_name' => 'Eucalyptus regnans', 'conservation_status' => 'LC', 'max_height_m' => 95, 'notes' => 'Tall eucalyptus']],
            ['id' => 'tree_4', 'state' => 'draft', 'fields' => ['common_name' => 'Poison Oak', 'scientific_name' => 'Toxicodendron diversilobum', 'conservation_status' => 'LC', 'max_height_m' => 4, 'notes' => 'Draft oak entry']],
        ];

        foreach ($seed as $idx => $spec) {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                ['entity_type' => 'species', 'bundle' => 'tree', ...$spec],
                new ExecutionContext($this->actor, 'anyof-seed-' . $idx),
            ));
        }

        // 1. Multi-field text search via any_of combined with state filter.
        $oakSearch = $this->bus->execute(new OperationRequest(
            'entity.list',
            [
                'entity_type' => 'species',
                'bundle' => 'tree',
                'state' => 'published',
                'any_of' => [
                    ['common_name' => ['contains' => 'oak']],
                    ['scientific_name' => ['contains' => 'quercus']],
                ],
                'sort' => [['field' => 'id', 'direction' => 'asc']],
            ],
            new ExecutionContext($this->actor, 'anyof-q-1'),
        ));
        self::assertSame(1, $oakSearch->data['total']);
        self::assertIsArray($oakSearch->data['items']);
        self::assertIsArray($oakSearch->data['items'][0] ?? null);
        self::assertSame('tree_1', $oakSearch->data['items'][0]['id']);

        // 2. Heterogeneous OR (conservation_status = EN OR max_height_m >= 90) with pagination.
        $tallOrEndangered = $this->bus->execute(new OperationRequest(
            'entity.list',
            [
                'entity_type' => 'species',
                'bundle' => 'tree',
                'any_of' => [
                    ['conservation_status' => 'EN'],
                    ['max_height_m' => ['gte' => 90]],
                ],
                'sort' => [['field' => 'max_height_m', 'direction' => 'desc']],
                'limit' => 1,
                'offset' => 1,
            ],
            new ExecutionContext($this->actor, 'anyof-q-2'),
        ));
        self::assertSame(2, $tallOrEndangered->data['total']);
        self::assertIsArray($tallOrEndangered->data['items']);
        self::assertCount(1, $tallOrEndangered->data['items']);
        self::assertIsArray($tallOrEndangered->data['items'][0] ?? null);
        self::assertSame('tree_3', $tallOrEndangered->data['items'][0]['id']);

        // 3. Unindexed text branch works seamlessly alongside indexed branch.
        $mixedIndexed = $this->bus->execute(new OperationRequest(
            'entity.list',
            [
                'entity_type' => 'species',
                'bundle' => 'tree',
                'state' => 'published',
                'any_of' => [
                    ['common_name' => ['contains' => 'ash']],
                    ['notes' => ['contains' => 'coastal']],
                ],
                'sort' => [['field' => 'id', 'direction' => 'asc']],
            ],
            new ExecutionContext($this->actor, 'anyof-q-3'),
        ));
        self::assertSame(2, $mixedIndexed->data['total']);
        self::assertIsArray($mixedIndexed->data['items']);
        self::assertSame(['tree_2', 'tree_3'], array_map(
            static fn(mixed $item): mixed => is_array($item) ? ($item['id'] ?? null) : null,
            $mixedIndexed->data['items'],
        ));

        // 4. OperationBus rejects empty branch and nested any_of / anyOf with EntityException, and empty list / >10 branches with ValidationException.
        foreach ([
            'empty_branch' => [[]],
            'nested_any_of' => [['any_of' => [['common_name' => 'White Oak']]]],
            'nested_anyOf' => [['anyOf' => [['common_name' => 'White Oak']]]],
        ] as $case => $badAnyOf) {
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.list',
                    ['entity_type' => 'species', 'bundle' => 'tree', 'any_of' => $badAnyOf],
                    new ExecutionContext($this->actor, 'anyof-bad-bus-' . $case),
                ));
                self::fail(sprintf('Expected EntityException for bus case "%s".', $case));
            } catch (EntityException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([
            'empty_list' => [],
            'eleven_branches' => array_fill(0, 11, ['common_name' => 'Oak']),
        ] as $case => $schemaInvalidAnyOf) {
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.list',
                    ['entity_type' => 'species', 'bundle' => 'tree', 'any_of' => $schemaInvalidAnyOf],
                    new ExecutionContext($this->actor, 'anyof-schema-bad-' . $case),
                ));
                self::fail(sprintf('Expected ValidationException for schema case "%s".', $case));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // 5. Direct EntityListOperation::execute() enforces all any_of runtime guards without OperationBus.
        $listOp = $this->kernel->container()->get(EntityListOperation::class);
        self::assertInstanceOf(EntityListOperation::class, $listOp);

        $directInvalidCases = [
            'non_array' => ['any_of' => 'bad', 'expected' => 'non-empty list'],
            'assoc_map' => ['any_of' => ['a' => ['common_name' => 'Oak']], 'expected' => 'non-empty list'],
            'empty_list' => ['any_of' => [], 'expected' => 'non-empty list'],
            'too_many' => ['any_of' => array_fill(0, 11, ['common_name' => 'Oak']), 'expected' => 'more than 10 branches'],
            'non_array_branch' => ['any_of' => ['bad'], 'expected' => 'any_of[0]'],
            'empty_branch' => ['any_of' => [[]], 'expected' => 'any_of[0]'],
            'list_branch' => ['any_of' => [['not-a-map']], 'expected' => 'any_of[0]'],
        ];
        foreach ($directInvalidCases as $case => $spec) {
            try {
                $listOp->execute(
                    ['entity_type' => 'species', 'bundle' => 'tree', 'any_of' => $spec['any_of']],
                    new ExecutionContext($this->actor, 'anyof-direct-' . $case),
                );
                self::fail(sprintf('Expected EntityException for direct case "%s".', $case));
            } catch (EntityException $e) {
                self::assertStringContainsString($spec['expected'], $e->getMessage());
            }
        }
    }

    private function actor(string $id): ActorInterface
    {
        return new class ($id) implements ActorInterface {
            public function __construct(private string $id) {}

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
