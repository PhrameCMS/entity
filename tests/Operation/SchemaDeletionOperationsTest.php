<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Operation;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Throwable;

final class SchemaDeletionOperationsTest extends TestCase
{
    public function testFieldInstanceDetachPreservesRevisionsRecompilesSchemaSupportsDryRunAndSnapshotRollback(): void
    {
        $kernel = $this->bootKernel(new InMemoryConnection());
        $container = $kernel->container();
        $bus = $this->getService($container, OperationBus::class);
        $config = $this->getService($container, ConfigManager::class);
        $repository = $this->getService($container, EntityRepositoryInterface::class);
        $schemaRegistry = $this->getService($container, EntitySchemaRegistryInterface::class);
        $admin = $this->actor('usr-admin', [
            'schema.modify',
            'schema.read',
            'entity.node.article.create',
            'entity.node.article.read',
            'entity.node.article.update',
        ]);

        $this->seedNodeArticleSchema($bus, $admin);

        // Create an existing entity with title + subtitle
        $created = $bus->execute(new OperationRequest(
            'entity.create',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'fields' => ['title' => 'Hello World', 'subtitle' => 'Keep me in history'],
            ],
            new ExecutionContext($admin, 'c-create-1'),
        ));
        $entityId = (string) $created->target;

        $snapshotsBeforeDryRun = count($config->snapshots());

        // 1. Dry-run detach reports diff & impact (entity_count = 1, preserves_revisions = true) and creates ZERO snapshots
        $dryDetach = $bus->execute(new OperationRequest(
            'field_instance.detach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'subtitle'],
            new ExecutionContext($admin, 'c-detach-dry', dryRun: true),
        ));

        self::assertTrue($dryDetach->dryRun);
        self::assertFalse($dryDetach->data['detached']);
        self::assertSame('field.instance.node.article.subtitle', $dryDetach->target);
        self::assertNotNull($dryDetach->beforeHash);
        self::assertNull($dryDetach->afterHash);
        self::assertSame(['entity_count' => 1, 'preserves_revisions' => true], $dryDetach->data['impact']);
        self::assertIsArray($dryDetach->diff);
        self::assertIsArray($dryDetach->diff['before']);
        self::assertNull($dryDetach->diff['after']);
        self::assertNotNull($schemaRegistry->getFieldInstance('node', 'article', 'subtitle'));
        self::assertCount($snapshotsBeforeDryRun, $config->snapshots());

        // 2. Live detach removes field from compiled bundle schema, creates config snapshot, and preserves revision payload untouched
        $liveDetach = $bus->execute(new OperationRequest(
            'field_instance.detach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'subtitle'],
            new ExecutionContext($admin, 'c-detach-live'),
        ));

        self::assertFalse($liveDetach->dryRun);
        self::assertTrue($liveDetach->data['detached']);
        self::assertSame(['entity_count' => 1, 'preserves_revisions' => true], $liveDetach->data['impact']);
        self::assertNull($schemaRegistry->getFieldInstance('node', 'article', 'subtitle'));

        // Compiled bundle schema immediately reflects removal of subtitle
        $schemaRes = $bus->execute(new OperationRequest(
            'entity.schema',
            ['entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($admin, 'c-schema-after-detach'),
        ));
        /** @var array{properties: array<string, mixed>, required?: list<string>} $compiled */
        $compiled = $schemaRes->data['schema'];
        self::assertArrayHasKey('title', $compiled['properties']);
        self::assertArrayNotHasKey('subtitle', $compiled['properties']);
        self::assertSame(['title'], $compiled['required'] ?? []);

        // Historical revision payload is preserved untouched
        $revisions = $repository->revisions($entityId);
        self::assertCount(1, $revisions);
        $originalRevisionId = $revisions[0]->revisionId;
        self::assertSame('Keep me in history', $revisions[0]->fields['subtitle'] ?? null);
        self::assertSame('Hello World', $revisions[0]->fields['title'] ?? null);

        // Existing entity with stored detached field can still be updated via entity.update (dry-run & live) and entity.upsert
        $dryUpdate = $bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $entityId, 'fields' => ['title' => 'Updated Title']],
            new ExecutionContext($admin, 'c-upd-after-detach-dry', dryRun: true),
        ));
        self::assertTrue($dryUpdate->dryRun);
        /** @var array{fields: array<string, mixed>} $dryUpdatedEntity */
        $dryUpdatedEntity = $dryUpdate->data['entity'];
        self::assertSame(['title' => 'Updated Title'], $dryUpdatedEntity['fields']);

        $liveUpdate = $bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $entityId, 'fields' => ['title' => 'Updated Title']],
            new ExecutionContext($admin, 'c-upd-after-detach-live'),
        ));
        self::assertFalse($liveUpdate->dryRun);
        /** @var array{fields: array<string, mixed>} $liveUpdatedEntity */
        $liveUpdatedEntity = $liveUpdate->data['entity'];
        self::assertSame(['title' => 'Updated Title'], $liveUpdatedEntity['fields']);

        // Explicitly patching the detached field (non-null or null) MUST still fail validation
        $this->assertThrows(EntityException::class, static function () use ($bus, $admin, $entityId): void {
            $bus->execute(new OperationRequest(
                'entity.update',
                ['id' => $entityId, 'fields' => ['subtitle' => 'Rejected']],
                new ExecutionContext($admin, 'c-upd-detached-rejected'),
            ));
        });
        $this->assertThrows(EntityException::class, static function () use ($bus, $admin, $entityId): void {
            $bus->execute(new OperationRequest(
                'entity.update',
                ['id' => $entityId, 'fields' => ['subtitle' => null]],
                new ExecutionContext($admin, 'c-upd-detached-null-rejected'),
            ));
        });

        // entity.upsert on the existing entity also succeeds cleanly after detach
        $upserted = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => $entityId,
                'fields' => ['title' => 'Upserted Title'],
            ],
            new ExecutionContext($admin, 'c-upsert-after-detach'),
        ));
        self::assertSame('update', $upserted->data['action']);

        // Immutable historical revision #1 STILL preserves the original detached field value untouched
        $revisionsAfterUpdates = $repository->revisions($entityId);
        self::assertCount(3, $revisionsAfterUpdates);
        $preservedOriginal = null;
        foreach ($revisionsAfterUpdates as $rev) {
            if ($rev->revisionId === $originalRevisionId) {
                $preservedOriginal = $rev;
            } else {
                self::assertArrayNotHasKey('subtitle', $rev->fields);
            }
        }
        self::assertNotNull($preservedOriginal);
        self::assertSame('Keep me in history', $preservedOriginal->fields['subtitle'] ?? null);

        // Snapshot was created before live mutation and rollback restores the detached field instance
        $snapshotsAfterLive = $config->snapshots();
        self::assertCount($snapshotsBeforeDryRun + 1, $snapshotsAfterLive);
        $latestSnapshot = $snapshotsAfterLive[0];

        $config->rollback($latestSnapshot->id, 'usr-admin');
        self::assertNotNull($schemaRegistry->getFieldInstance('node', 'article', 'subtitle'));

        $restoredSchemaRes = $bus->execute(new OperationRequest(
            'entity.schema',
            ['entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($admin, 'c-schema-restored'),
        ));
        /** @var array{properties: array<string, mixed>} $restoredCompiled */
        $restoredCompiled = $restoredSchemaRes->data['schema'];
        self::assertArrayHasKey('subtitle', $restoredCompiled['properties']);

        // 3. Detaching a non-existent field instance throws EntityNotFoundException
        $this->assertThrows(EntityNotFoundException::class, static function () use ($bus, $admin): void {
            $bus->execute(new OperationRequest(
                'field_instance.detach',
                ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'nonexistent'],
                new ExecutionContext($admin, 'c-detach-missing'),
            ));
        });
    }

    public function testFieldStorageDeleteBlocksWhenAttachedAndDeletesSafelyWhenDetached(): void
    {
        $kernel = $this->bootKernel(new InMemoryConnection());
        $container = $kernel->container();
        $bus = $this->getService($container, OperationBus::class);
        $config = $this->getService($container, ConfigManager::class);
        $schemaRegistry = $this->getService($container, EntitySchemaRegistryInterface::class);
        $admin = $this->actor('usr-admin', ['schema.modify', 'schema.read']);

        $this->seedNodeArticleSchema($bus, $admin);
        $bus->execute(new OperationRequest(
            'bundle.create',
            ['entity_type' => 'node', 'id' => 'alpha_page', 'label' => 'Alpha Page'],
            new ExecutionContext($admin, 'fs-b2'),
        ));
        $bus->execute(new OperationRequest(
            'field_instance.attach',
            ['entity_type' => 'node', 'bundle' => 'alpha_page', 'field_name' => 'subtitle', 'label' => 'Alpha Page Subtitle'],
            new ExecutionContext($admin, 'fs-a2'),
        ));

        // 1. Refuses deletion while attached to 2 bundles (sorted: alpha_page, article) — both live and dry_run
        try {
            $bus->execute(new OperationRequest(
                'field_storage.delete',
                ['entity_type' => 'node', 'name' => 'subtitle'],
                new ExecutionContext($admin, 'fs-block-dry', dryRun: true),
            ));
            self::fail('Expected SchemaConflictException when deleting attached field storage.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('2 bundle(s)', $e->getMessage());
            self::assertStringContainsString('alpha_page, article', $e->getMessage());
            self::assertSame(['alpha_page', 'article'], $e->details['attached_bundles'] ?? null);
            self::assertSame(2, $e->details['attached_bundle_count'] ?? null);
        }

        // Detach from both bundles
        $bus->execute(new OperationRequest(
            'field_instance.detach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'subtitle'],
            new ExecutionContext($admin, 'fs-det-1'),
        ));
        $bus->execute(new OperationRequest(
            'field_instance.detach',
            ['entity_type' => 'node', 'bundle' => 'alpha_page', 'field_name' => 'subtitle'],
            new ExecutionContext($admin, 'fs-det-2'),
        ));

        // 2. Dry-run delete succeeds without deleting or creating snapshot
        $snapshotsBefore = count($config->snapshots());
        $dryDel = $bus->execute(new OperationRequest(
            'field_storage.delete',
            ['entity_type' => 'node', 'name' => 'subtitle'],
            new ExecutionContext($admin, 'fs-dry-ok', dryRun: true),
        ));
        self::assertTrue($dryDel->dryRun);
        self::assertFalse($dryDel->data['deleted']);
        self::assertSame('field.storage.node.subtitle', $dryDel->target);
        self::assertSame(['attached_bundles' => [], 'attached_bundle_count' => 0], $dryDel->data['impact']);
        self::assertNotNull($schemaRegistry->getFieldStorage('node', 'subtitle'));
        self::assertCount($snapshotsBefore, $config->snapshots());

        // 3. Live delete removes storage and creates snapshot for rollback
        $liveDel = $bus->execute(new OperationRequest(
            'field_storage.delete',
            ['entity_type' => 'node', 'name' => 'subtitle'],
            new ExecutionContext($admin, 'fs-live-ok'),
        ));
        self::assertFalse($liveDel->dryRun);
        self::assertTrue($liveDel->data['deleted']);
        self::assertNull($schemaRegistry->getFieldStorage('node', 'subtitle'));

        $snapshotsAfter = $config->snapshots();
        self::assertCount($snapshotsBefore + 1, $snapshotsAfter);
        $config->rollback($snapshotsAfter[0]->id, 'usr-admin');
        self::assertNotNull($schemaRegistry->getFieldStorage('node', 'subtitle'));

        // 4. Missing storage throws EntityNotFoundException
        $this->assertThrows(EntityNotFoundException::class, static function () use ($bus, $admin): void {
            $bus->execute(new OperationRequest(
                'field_storage.delete',
                ['entity_type' => 'node', 'name' => 'missing_field'],
                new ExecutionContext($admin, 'fs-missing'),
            ));
        });
    }

    public function testBundleDeleteBlocksOnEntitiesAttachedFieldsAndIncomingReferences(): void
    {
        $kernel = $this->bootKernel(new InMemoryConnection());
        $container = $kernel->container();
        $bus = $this->getService($container, OperationBus::class);
        $config = $this->getService($container, ConfigManager::class);
        $schemaRegistry = $this->getService($container, EntitySchemaRegistryInterface::class);
        $admin = $this->actor('usr-admin', [
            'schema.modify',
            'schema.read',
            'entity.taxonomy.tag.create',
            'entity.taxonomy.tag.delete',
        ]);

        // Set up taxonomy.tag and node.article referencing taxonomy.tag (both storage-level and instance-level constraints)
        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], new ExecutionContext($admin, 'b-1')));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'], new ExecutionContext($admin, 'b-2')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'taxonomy', 'name' => 'name', 'type' => 'string'], new ExecutionContext($admin, 'b-3')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'field_name' => 'name', 'label' => 'Name', 'required' => true], new ExecutionContext($admin, 'b-4')));

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($admin, 'b-5')));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($admin, 'b-6')));
        $bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'node',
                'name' => 'tags',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['tag']],
            ],
            new ExecutionContext($admin, 'b-7'),
        ));
        $bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'node',
                'name' => 'primary_term',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'taxonomy'],
            ],
            new ExecutionContext($admin, 'b-8'),
        ));
        $bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'primary_term',
                'label' => 'Primary Term',
                'constraints' => ['target_bundles' => ['tag']],
            ],
            new ExecutionContext($admin, 'b-9'),
        ));
        // Also test instance overriding target_entity_type while inheriting storage target_bundles
        $bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'node',
                'name' => 'retargeted_ref',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'node', 'target_bundles' => ['tag']],
            ],
            new ExecutionContext($admin, 'b-9b'),
        ));
        $bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'retargeted_ref',
                'label' => 'Retargeted Ref',
                'constraints' => ['target_entity_type' => 'taxonomy'],
            ],
            new ExecutionContext($admin, 'b-9c'),
        ));

        $tagEntity = $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'fields' => ['name' => 'PHP']],
            new ExecutionContext($admin, 'b-10'),
        ));
        $tagEntityId = (string) $tagEntity->target;

        // 1. All 3 blockers reported together (1 entity, 1 attached field, 3 incoming references)
        try {
            $bus->execute(new OperationRequest(
                'bundle.delete',
                ['entity_type' => 'taxonomy', 'id' => 'tag'],
                new ExecutionContext($admin, 'b-block-all', dryRun: true),
            ));
            self::fail('Expected SchemaConflictException when bundle has entities, fields, and incoming refs.');
        } catch (SchemaConflictException $e) {
            self::assertSame(1, $e->details['entity_count'] ?? null);
            self::assertSame(['name'], $e->details['attached_fields'] ?? null);
            self::assertSame(
                [
                    'field.instance.node.article.primary_term',
                    'field.instance.node.article.retargeted_ref',
                    'field.storage.node.tags',
                ],
                $e->details['incoming_references'] ?? null,
            );
            self::assertStringContainsString('1 existing entity(ies)', $e->getMessage());
            self::assertStringContainsString('name', $e->getMessage());
            self::assertStringContainsString('field.storage.node.tags', $e->getMessage());
            self::assertStringContainsString('field.instance.node.article.primary_term', $e->getMessage());
            self::assertStringContainsString('field.instance.node.article.retargeted_ref', $e->getMessage());
        }

        // Remove blockers step by step and verify each individual blocker still refuses deletion
        $bus->execute(new OperationRequest('entity.delete', ['id' => $tagEntityId], new ExecutionContext($admin, 'b-rm-ent')));
        try {
            $bus->execute(new OperationRequest('bundle.delete', ['entity_type' => 'taxonomy', 'id' => 'tag'], new ExecutionContext($admin, 'b-block-fields-refs')));
            self::fail('Expected SchemaConflictException while attached fields and incoming refs remain.');
        } catch (SchemaConflictException $e) {
            self::assertSame(0, $e->details['entity_count'] ?? null);
            self::assertSame(['name'], $e->details['attached_fields'] ?? null);
            self::assertStringNotContainsString('existing entity', $e->getMessage());
        }

        $bus->execute(new OperationRequest('field_instance.detach', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'field_name' => 'name'], new ExecutionContext($admin, 'b-rm-fi')));
        try {
            $bus->execute(new OperationRequest('bundle.delete', ['entity_type' => 'taxonomy', 'id' => 'tag'], new ExecutionContext($admin, 'b-block-refs-only')));
            self::fail('Expected SchemaConflictException while incoming entity_reference constraints remain.');
        } catch (SchemaConflictException $e) {
            self::assertSame([], $e->details['attached_fields'] ?? null);
            self::assertSame(3, $e->details['incoming_reference_count'] ?? null);
        }

        $bus->execute(new OperationRequest('field_instance.detach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'primary_term'], new ExecutionContext($admin, 'b-rm-ref-i')));
        $bus->execute(new OperationRequest('field_instance.detach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'retargeted_ref'], new ExecutionContext($admin, 'b-rm-ref-i2')));
        $bus->execute(new OperationRequest('field_storage.delete', ['entity_type' => 'node', 'name' => 'tags'], new ExecutionContext($admin, 'b-rm-ref-s')));

        // 2. Dry-run delete now succeeds without mutating or creating snapshots
        $snapshotsBefore = count($config->snapshots());
        $dryDel = $bus->execute(new OperationRequest(
            'bundle.delete',
            ['entity_type' => 'taxonomy', 'id' => 'tag'],
            new ExecutionContext($admin, 'b-dry-ok', dryRun: true),
        ));
        self::assertTrue($dryDel->dryRun);
        self::assertFalse($dryDel->data['deleted']);
        self::assertSame('entity.bundle.taxonomy.tag', $dryDel->target);
        self::assertSame(['entity_count' => 0, 'attached_fields' => [], 'incoming_references' => []], $dryDel->data['impact']);
        self::assertNotNull($schemaRegistry->getBundle('taxonomy', 'tag'));
        self::assertCount($snapshotsBefore, $config->snapshots());

        // 3. Live delete removes bundle, updates entity.schema immediately, and creates snapshot
        $liveDel = $bus->execute(new OperationRequest(
            'bundle.delete',
            ['entity_type' => 'taxonomy', 'id' => 'tag'],
            new ExecutionContext($admin, 'b-live-ok'),
        ));
        self::assertFalse($liveDel->dryRun);
        self::assertTrue($liveDel->data['deleted']);
        self::assertNull($schemaRegistry->getBundle('taxonomy', 'tag'));

        $schemaAfter = $bus->execute(new OperationRequest(
            'entity.schema',
            ['entity_type' => 'taxonomy'],
            new ExecutionContext($admin, 'b-schema-after'),
        ));
        self::assertSame(['taxonomy' => []], $schemaAfter->data['schemas']);

        $snapshotsAfter = $config->snapshots();
        self::assertCount($snapshotsBefore + 1, $snapshotsAfter);
        $config->rollback($snapshotsAfter[0]->id, 'usr-admin');
        self::assertNotNull($schemaRegistry->getBundle('taxonomy', 'tag'));

        // 4. Missing bundle throws EntityNotFoundException
        $this->assertThrows(EntityNotFoundException::class, static function () use ($bus, $admin): void {
            $bus->execute(new OperationRequest(
                'bundle.delete',
                ['entity_type' => 'taxonomy', 'id' => 'missing_bundle'],
                new ExecutionContext($admin, 'b-missing'),
            ));
        });
    }

    public function testEntityTypeDeleteBlocksOnBundlesStoragesAndIncomingReferences(): void
    {
        $kernel = $this->bootKernel(new InMemoryConnection());
        $container = $kernel->container();
        $bus = $this->getService($container, OperationBus::class);
        $config = $this->getService($container, ConfigManager::class);
        $schemaRegistry = $this->getService($container, EntitySchemaRegistryInterface::class);
        $admin = $this->actor('usr-admin', ['schema.modify', 'schema.read']);

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], new ExecutionContext($admin, 'et-1')));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'], new ExecutionContext($admin, 'et-2')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'taxonomy', 'name' => 'name', 'type' => 'string'], new ExecutionContext($admin, 'et-3')));

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($admin, 'et-4')));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($admin, 'et-4b')));
        $bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'node',
                'name' => 'category',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'taxonomy'],
            ],
            new ExecutionContext($admin, 'et-5'),
        ));
        $bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'node',
                'name' => 'override_ref',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'node'],
            ],
            new ExecutionContext($admin, 'et-5b'),
        ));
        $bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'override_ref',
                'label' => 'Override Ref',
                'constraints' => ['target_entity_type' => 'taxonomy'],
            ],
            new ExecutionContext($admin, 'et-5c'),
        ));

        // 1. Refuses deletion while bundles, field storages, and both storage/instance incoming references remain
        try {
            $bus->execute(new OperationRequest(
                'entity_type.delete',
                ['id' => 'taxonomy'],
                new ExecutionContext($admin, 'et-block-all', dryRun: true),
            ));
            self::fail('Expected SchemaConflictException when entity type has remaining bundles, storages, and incoming refs.');
        } catch (SchemaConflictException $e) {
            self::assertSame(['tag'], $e->details['bundles'] ?? null);
            self::assertSame(['name'], $e->details['field_storages'] ?? null);
            self::assertSame(
                ['field.instance.node.article.override_ref', 'field.storage.node.category'],
                $e->details['incoming_references'] ?? null,
            );
            self::assertStringContainsString('1 remaining bundle(s)', $e->getMessage());
            self::assertStringContainsString('1 remaining field storage(s)', $e->getMessage());
            self::assertStringContainsString('field.storage.node.category', $e->getMessage());
            self::assertStringContainsString('field.instance.node.article.override_ref', $e->getMessage());
        }

        // Clean up dependencies step by step and verify each individual blocker still refuses deletion
        $bus->execute(new OperationRequest('bundle.delete', ['entity_type' => 'taxonomy', 'id' => 'tag'], new ExecutionContext($admin, 'et-rm-b')));
        try {
            $bus->execute(new OperationRequest('entity_type.delete', ['id' => 'taxonomy'], new ExecutionContext($admin, 'et-block-storages-refs')));
            self::fail('Expected SchemaConflictException while field storages and incoming refs remain.');
        } catch (SchemaConflictException $e) {
            self::assertSame([], $e->details['bundles'] ?? null);
            self::assertSame(['name'], $e->details['field_storages'] ?? null);
            self::assertStringNotContainsString('remaining bundle', $e->getMessage());
        }

        $bus->execute(new OperationRequest('field_storage.delete', ['entity_type' => 'taxonomy', 'name' => 'name'], new ExecutionContext($admin, 'et-rm-s')));
        try {
            $bus->execute(new OperationRequest('entity_type.delete', ['id' => 'taxonomy'], new ExecutionContext($admin, 'et-block-refs-only')));
            self::fail('Expected SchemaConflictException while incoming entity_reference targets remain.');
        } catch (SchemaConflictException $e) {
            self::assertSame([], $e->details['field_storages'] ?? null);
            self::assertSame(
                ['field.instance.node.article.override_ref', 'field.storage.node.category'],
                $e->details['incoming_references'] ?? null,
            );
        }

        $bus->execute(new OperationRequest('field_instance.detach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'override_ref'], new ExecutionContext($admin, 'et-rm-ref-inst')));
        $bus->execute(new OperationRequest('field_storage.delete', ['entity_type' => 'node', 'name' => 'category'], new ExecutionContext($admin, 'et-rm-ref')));

        // 2. Dry-run delete succeeds without mutating or creating snapshot
        $snapshotsBefore = count($config->snapshots());
        $dryDel = $bus->execute(new OperationRequest(
            'entity_type.delete',
            ['id' => 'taxonomy'],
            new ExecutionContext($admin, 'et-dry-ok', dryRun: true),
        ));
        self::assertTrue($dryDel->dryRun);
        self::assertFalse($dryDel->data['deleted']);
        self::assertSame('entity.type.taxonomy', $dryDel->target);
        self::assertSame(['bundles' => [], 'field_storages' => [], 'incoming_references' => []], $dryDel->data['impact']);
        self::assertNotNull($schemaRegistry->getEntityType('taxonomy'));
        self::assertCount($snapshotsBefore, $config->snapshots());

        // 3. Live delete removes entity type, creates snapshot, and rollback restores it
        $liveDel = $bus->execute(new OperationRequest(
            'entity_type.delete',
            ['id' => 'taxonomy'],
            new ExecutionContext($admin, 'et-live-ok'),
        ));
        self::assertFalse($liveDel->dryRun);
        self::assertTrue($liveDel->data['deleted']);
        self::assertNull($schemaRegistry->getEntityType('taxonomy'));

        $snapshotsAfter = $config->snapshots();
        self::assertCount($snapshotsBefore + 1, $snapshotsAfter);
        $config->rollback($snapshotsAfter[0]->id, 'usr-admin');
        self::assertNotNull($schemaRegistry->getEntityType('taxonomy'));

        // 4. Missing entity type throws EntityNotFoundException
        $this->assertThrows(EntityNotFoundException::class, static function () use ($bus, $admin): void {
            $bus->execute(new OperationRequest(
                'entity_type.delete',
                ['id' => 'missing_type'],
                new ExecutionContext($admin, 'et-missing'),
            ));
        });
    }

    public function testRbacEnforcesSchemaModifyPermissionOnAllFourDeletionOperations(): void
    {
        $kernel = $this->bootKernel(new InMemoryConnection());
        $container = $kernel->container();
        $bus = $this->getService($container, OperationBus::class);

        $admin = $this->actor('usr-admin', ['schema.modify']);
        $reader = $this->actor('usr-reader', ['schema.read']);

        $this->seedNodeArticleSchema($bus, $admin);

        $deniedCalls = [
            ['field_instance.detach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'subtitle']],
            ['field_storage.delete', ['entity_type' => 'node', 'name' => 'subtitle']],
            ['bundle.delete', ['entity_type' => 'node', 'id' => 'article']],
            ['entity_type.delete', ['id' => 'node']],
        ];

        foreach ($deniedCalls as $idx => [$opName, $input]) {
            $this->assertThrows(AuthorizationException::class, static function () use ($bus, $reader, $opName, $input, $idx): void {
                $bus->execute(new OperationRequest($opName, $input, new ExecutionContext($reader, 'rbac-' . $idx)));
            });
        }
    }

    public function testOutputSchemasStrictlyValidateTopLevelAndImpactSubSchemas(): void
    {
        $kernel = $this->bootKernel(new InMemoryConnection());
        $registry = $this->getService($kernel->container(), OperationRegistry::class);
        $validator = new JsonSchemaValidator();

        $cases = [
            'field_instance.detach' => [
                'valid' => [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'field_name' => 'subtitle',
                    'detached' => true,
                    'field_instance' => ['field_name' => 'subtitle'],
                    'diff' => ['before' => ['field_name' => 'subtitle'], 'after' => null],
                    'impact' => ['entity_count' => 0, 'preserves_revisions' => true],
                ],
                'invalid' => [
                    ['entity_type' => 123],
                    ['bundle' => 123],
                    ['field_name' => 123],
                    ['detached' => 'yes'],
                    ['field_instance' => 'not-obj'],
                    ['impact' => 'not-obj'],
                    ['impact' => ['entity_count' => -1, 'preserves_revisions' => true]],
                    ['impact' => ['entity_count' => '0', 'preserves_revisions' => true]],
                    ['impact' => ['entity_count' => 0, 'preserves_revisions' => 'yes']],
                    ['impact' => ['entity_count' => 0]],
                    ['impact' => ['preserves_revisions' => true]],
                    ['impact' => ['entity_count' => 0, 'preserves_revisions' => true, 'extra' => 1]],
                ],
            ],
            'field_storage.delete' => [
                'valid' => [
                    'entity_type' => 'node',
                    'name' => 'subtitle',
                    'deleted' => true,
                    'field_storage' => ['name' => 'subtitle'],
                    'diff' => ['before' => ['name' => 'subtitle'], 'after' => null],
                    'impact' => ['attached_bundles' => [], 'attached_bundle_count' => 0],
                ],
                'invalid' => [
                    ['entity_type' => 123],
                    ['name' => 123],
                    ['deleted' => 'yes'],
                    ['field_storage' => 'not-obj'],
                    ['impact' => 'not-obj'],
                    ['impact' => ['attached_bundles' => 'bad', 'attached_bundle_count' => 0]],
                    ['impact' => ['attached_bundles' => [123], 'attached_bundle_count' => 0]],
                    ['impact' => ['attached_bundles' => [], 'attached_bundle_count' => -1]],
                    ['impact' => ['attached_bundles' => [], 'attached_bundle_count' => '0']],
                    ['impact' => ['attached_bundles' => []]],
                    ['impact' => ['attached_bundle_count' => 0]],
                    ['impact' => ['attached_bundles' => [], 'attached_bundle_count' => 0, 'extra' => 1]],
                ],
            ],
            'bundle.delete' => [
                'valid' => [
                    'entity_type' => 'node',
                    'id' => 'article',
                    'deleted' => true,
                    'bundle' => ['id' => 'article'],
                    'diff' => ['before' => ['id' => 'article'], 'after' => null],
                    'impact' => ['entity_count' => 0, 'attached_fields' => [], 'incoming_references' => []],
                ],
                'invalid' => [
                    ['entity_type' => 123],
                    ['id' => 123],
                    ['deleted' => 'yes'],
                    ['bundle' => 'not-obj'],
                    ['impact' => 'not-obj'],
                    ['impact' => ['entity_count' => -1, 'attached_fields' => [], 'incoming_references' => []]],
                    ['impact' => ['entity_count' => '0', 'attached_fields' => [], 'incoming_references' => []]],
                    ['impact' => ['entity_count' => 0, 'attached_fields' => 'bad', 'incoming_references' => []]],
                    ['impact' => ['entity_count' => 0, 'attached_fields' => [1], 'incoming_references' => []]],
                    ['impact' => ['entity_count' => 0, 'attached_fields' => [], 'incoming_references' => 'bad']],
                    ['impact' => ['entity_count' => 0, 'attached_fields' => [], 'incoming_references' => [1]]],
                    ['impact' => ['attached_fields' => [], 'incoming_references' => []]],
                    ['impact' => ['entity_count' => 0, 'incoming_references' => []]],
                    ['impact' => ['entity_count' => 0, 'attached_fields' => []]],
                    ['impact' => ['entity_count' => 0, 'attached_fields' => [], 'incoming_references' => [], 'extra' => 1]],
                ],
            ],
            'entity_type.delete' => [
                'valid' => [
                    'id' => 'node',
                    'deleted' => true,
                    'entity_type' => ['id' => 'node'],
                    'diff' => ['before' => ['id' => 'node'], 'after' => null],
                    'impact' => ['bundles' => [], 'field_storages' => [], 'incoming_references' => []],
                ],
                'invalid' => [
                    ['id' => 123],
                    ['deleted' => 'yes'],
                    ['entity_type' => 'not-obj'],
                    ['impact' => 'not-obj'],
                    ['impact' => ['bundles' => 'bad', 'field_storages' => [], 'incoming_references' => []]],
                    ['impact' => ['bundles' => [1], 'field_storages' => [], 'incoming_references' => []]],
                    ['impact' => ['bundles' => [], 'field_storages' => 'bad', 'incoming_references' => []]],
                    ['impact' => ['bundles' => [], 'field_storages' => [1], 'incoming_references' => []]],
                    ['impact' => ['bundles' => [], 'field_storages' => [], 'incoming_references' => 'bad']],
                    ['impact' => ['bundles' => [], 'field_storages' => [], 'incoming_references' => [1]]],
                    ['impact' => ['field_storages' => [], 'incoming_references' => []]],
                    ['impact' => ['bundles' => [], 'incoming_references' => []]],
                    ['impact' => ['bundles' => [], 'field_storages' => []]],
                    ['impact' => ['bundles' => [], 'field_storages' => [], 'incoming_references' => [], 'extra' => 1]],
                ],
            ],
        ];

        foreach ($cases as $opName => $spec) {
            $schema = $registry->get($opName)->metadata()->outputSchema;
            self::assertTrue($validator->validate($spec['valid'], $schema)->isValid(), $opName . ' valid sample must pass.');

            foreach ($spec['invalid'] as $idx => $override) {
                $mutated = array_merge($spec['valid'], $override);
                self::assertFalse(
                    $validator->validate($mutated, $schema)->isValid(),
                    sprintf('%s invalid output case #%d must fail outputSchema validation.', $opName, $idx),
                );
            }
        }
    }

    public function testEndToEndSchemaDeletionLifecycleOnSqlite(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $kernel = $this->bootKernel(DbalConnection::fromDsn('sqlite::memory:'));
        $container = $kernel->container();
        $bus = $this->getService($container, OperationBus::class);
        $schemaRegistry = $this->getService($container, EntitySchemaRegistryInterface::class);
        $admin = $this->actor('usr-admin', ['*']);

        $this->seedNodeArticleSchema($bus, $admin);

        $bus->execute(new OperationRequest('field_instance.detach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title'], new ExecutionContext($admin, 'sq-1')));
        $bus->execute(new OperationRequest('field_instance.detach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'subtitle'], new ExecutionContext($admin, 'sq-2')));
        $bus->execute(new OperationRequest('field_storage.delete', ['entity_type' => 'node', 'name' => 'title'], new ExecutionContext($admin, 'sq-3')));
        $bus->execute(new OperationRequest('field_storage.delete', ['entity_type' => 'node', 'name' => 'subtitle'], new ExecutionContext($admin, 'sq-4')));
        $bus->execute(new OperationRequest('bundle.delete', ['entity_type' => 'node', 'id' => 'article'], new ExecutionContext($admin, 'sq-5')));
        $bus->execute(new OperationRequest('entity_type.delete', ['id' => 'node'], new ExecutionContext($admin, 'sq-6')));

        self::assertNull($schemaRegistry->getEntityType('node'));
        self::assertSame([], $schemaRegistry->listBundles());
        self::assertSame([], $schemaRegistry->listFieldStorages());
    }

    private function seedNodeArticleSchema(OperationBus $bus, ActorInterface $actor): void
    {
        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Content'], new ExecutionContext($actor, 'seed-1')));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($actor, 'seed-2')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($actor, 'seed-3')));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'subtitle', 'type' => 'string'], new ExecutionContext($actor, 'seed-4')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($actor, 'seed-5')));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'subtitle', 'label' => 'Subtitle', 'required' => false], new ExecutionContext($actor, 'seed-6')));
    }

    private function bootKernel(ConnectionInterface $connection): Kernel
    {
        $policyModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.strict_policy';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(PolicyEnforcerInterface::class, static fn(): PolicyEnforcerInterface => new class implements PolicyEnforcerInterface {
                    public function assertAllowed(
                        ActorInterface $actor,
                        string $operation,
                        array $requiredPermissions,
                        array $context = [],
                    ): void {
                        $scopes = $actor->scopes();
                        if (in_array('*', $scopes, true)) {
                            return;
                        }

                        foreach ($requiredPermissions as $required) {
                            if (!in_array($required, $scopes, true)) {
                                throw AuthorizationException::denied(
                                    actorId: $actor->id(),
                                    operation: $operation,
                                    requiredPermissions: $requiredPermissions,
                                    reason: sprintf('Missing required permission "%s".', $required),
                                );
                            }
                        }
                    }
                });
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule($connection),
            new ConfigModule(),
            new EntityModule(),
            $policyModule,
        ]);
        $kernel->boot();

        return $kernel;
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
                private readonly string $id,
                private readonly array $scopes,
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
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function getService(ContainerInterface $container, string $type): object
    {
        $service = $container->get($type);
        self::assertInstanceOf($type, $service);

        return $service;
    }

    /**
     * @param class-string<Throwable> $exceptionClass
     * @param callable(): void $callback
     */
    private function assertThrows(string $exceptionClass, callable $callback): void
    {
        try {
            $callback();
            self::fail(sprintf('Expected %s to be thrown.', $exceptionClass));
        } catch (Throwable $e) {
            self::assertInstanceOf($exceptionClass, $e);
        }
    }
}
