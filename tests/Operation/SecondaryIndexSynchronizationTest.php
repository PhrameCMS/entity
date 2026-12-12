<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Operation;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\EntitySecondaryIndexSynchronizerInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityReferencedException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Operation\FieldInstanceAttachOperation;
use PhrameCms\Entity\Operation\SchemaApplyOperation;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Entity\Tests\Support\AllowAllPolicyTestModule;

final class SecondaryIndexSynchronizationTest extends TestCase
{
    public function testFieldInstanceDetachPurgesAllSecondaryIndexesWhilePreservingRevisionsAndOtherBundles(): void
    {
        $kernel = $this->bootKernel();
        $bus = $this->bus($kernel);
        $connection = $this->connection($kernel);
        $repository = $this->repository($kernel);
        $actor = $this->actor('admin');

        // Verify EntityModule binds EntitySecondaryIndexSynchronizerInterface.
        self::assertInstanceOf(
            EntitySecondaryIndexSynchronizerInterface::class,
            $kernel->container()->get(EntitySecondaryIndexSynchronizerInterface::class),
        );

        // Setup taxonomy.tag + node.article + node.page sharing tag_ref, slug (unique+indexed), and title.
        $bus->execute(new OperationRequest('schema.apply', [
            'entity_types' => [
                ['id' => 'taxonomy', 'label' => 'Taxonomy'],
                ['id' => 'node', 'label' => 'Node'],
            ],
            'bundles' => [
                ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'],
                ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'],
                ['entity_type' => 'node', 'id' => 'page', 'label' => 'Page'],
            ],
            'fields' => [
                [
                    'entity_type' => 'taxonomy',
                    'name' => 'name',
                    'type' => 'string',
                    'instances' => [
                        ['bundle' => 'tag', 'label' => 'Name', 'required' => true],
                    ],
                ],
                [
                    'entity_type' => 'node',
                    'name' => 'title',
                    'type' => 'string',
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Title', 'required' => true],
                        ['bundle' => 'page', 'label' => 'Title', 'required' => true],
                    ],
                ],
                [
                    'entity_type' => 'node',
                    'name' => 'slug',
                    'type' => 'slug',
                    'settings' => ['indexed' => true, 'maxLength' => 255],
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Slug', 'constraints' => ['unique' => true]],
                        ['bundle' => 'page', 'label' => 'Slug', 'constraints' => ['unique' => true]],
                    ],
                ],
                [
                    'entity_type' => 'node',
                    'name' => 'tag_ref',
                    'type' => 'entity_reference',
                    'settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['tag'], 'indexed' => true],
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Tag'],
                        ['bundle' => 'page', 'label' => 'Tag'],
                    ],
                ],
            ],
        ], new ExecutionContext($actor, 'det-setup')));

        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'id' => 'tag_article_only', 'fields' => ['name' => 'Article Tag']],
            new ExecutionContext($actor, 'det-c1'),
        ));
        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'id' => 'tag_page_only', 'fields' => ['name' => 'Page Tag']],
            new ExecutionContext($actor, 'det-c2'),
        ));
        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_1', 'fields' => ['title' => 'Art 1', 'slug' => 'shared-slug', 'tag_ref' => 'tag_article_only']],
            new ExecutionContext($actor, 'det-c3'),
        ));
        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'page', 'id' => 'page_1', 'fields' => ['title' => 'Page 1', 'slug' => 'shared-slug', 'tag_ref' => 'tag_page_only']],
            new ExecutionContext($actor, 'det-c4'),
        ));

        // Before detach: tag_article_only cannot be deleted because art_1 references it.
        $blockedBefore = false;
        try {
            $bus->execute(new OperationRequest('entity.delete', ['id' => 'tag_article_only'], new ExecutionContext($actor, 'det-del-blocked')));
        } catch (EntityReferencedException $e) {
            $blockedBefore = true;
            self::assertSame(1, $e->referenceCount);
        }
        self::assertTrue($blockedBefore);

        // 1. Dry-run detach does NOT purge any secondary index rows.
        $dryDetach = $bus->execute(new OperationRequest(
            'field_instance.detach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'tag_ref'],
            new ExecutionContext($actor, 'det-dry', dryRun: true),
        ));
        self::assertFalse($dryDetach->data['detached']);
        self::assertSame(
            1,
            $connection->query()->table(EntitySchemaInstaller::REFERENCES_TABLE)
                ->where('source_entity_type', '=', 'node')
                ->andWhere('source_bundle', '=', 'article')
                ->andWhere('field_name', '=', 'tag_ref')
                ->count(),
        );
        self::assertSame(
            1,
            $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'tag_ref')
                ->count(),
        );

        // 2. Live detach of tag_ref on node.article purges article's reference + field index rows,
        // immediately unblocking entity.delete on tag_article_only while leaving node.page intact!
        $liveDetachRef = $bus->execute(new OperationRequest(
            'field_instance.detach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'tag_ref'],
            new ExecutionContext($actor, 'det-live-ref'),
        ));
        self::assertTrue($liveDetachRef->data['detached']);

        $refsAfter = $bus->execute(new OperationRequest('entity.references', ['id' => 'tag_article_only'], new ExecutionContext($actor, 'det-refs-after')));
        self::assertSame(0, $refsAfter->data['count']);
        self::assertSame([], $refsAfter->data['references']);

        // Target tag_article_only can now be deleted without force!
        $deletedTag = $bus->execute(new OperationRequest('entity.delete', ['id' => 'tag_article_only'], new ExecutionContext($actor, 'det-del-ok')));
        self::assertTrue($deletedTag->data['deleted']);

        // Field index rows for node.article.tag_ref are purged, while node.page.tag_ref remains intact!
        self::assertSame(
            0,
            $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'tag_ref')
                ->count(),
        );
        self::assertSame(
            1,
            $connection->query()->table(EntitySchemaInstaller::REFERENCES_TABLE)
                ->where('source_entity_type', '=', 'node')
                ->andWhere('source_bundle', '=', 'page')
                ->andWhere('field_name', '=', 'tag_ref')
                ->count(),
        );
        self::assertSame(
            1,
            $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'page')
                ->andWhere('field_name', '=', 'tag_ref')
                ->count(),
        );

        // 3. Live detach of slug on node.article purges article's unique + field index rows while leaving node.page's unique row intact!
        $bus->execute(new OperationRequest(
            'field_instance.detach',
            ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'slug'],
            new ExecutionContext($actor, 'det-live-slug'),
        ));

        self::assertSame(
            0,
            $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'slug')
                ->count(),
        );
        self::assertSame(
            0,
            $connection->query()->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'slug')
                ->count(),
        );
        self::assertSame(
            1,
            $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'page')
                ->andWhere('field_name', '=', 'slug')
                ->count(),
        );

        // 4. Immutable historical revisions and persisted entity fields JSON are preserved untouched.
        $revisions = $repository->revisions('art_1');
        self::assertCount(1, $revisions);
        self::assertSame('shared-slug', $revisions[0]->fields['slug'] ?? null);
        self::assertSame('tag_article_only', $revisions[0]->fields['tag_ref'] ?? null);
    }

    public function testUniqueConstraintToggleViaAttachAndSchemaApplyBackfillsRejectsDuplicatesAndPurges(): void
    {
        $kernel = $this->bootKernel();
        $bus = $this->bus($kernel);
        $connection = $this->connection($kernel);
        $registry = $this->registry($kernel);
        $actor = $this->actor('admin');

        $bus->execute(new OperationRequest('schema.apply', [
            'entity_types' => [['id' => 'node', 'label' => 'Node']],
            'bundles' => [
                ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'],
                ['entity_type' => 'node', 'id' => 'page', 'label' => 'Page'],
            ],
            'fields' => [
                [
                    'entity_type' => 'node',
                    'name' => 'title',
                    'type' => 'string',
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Title', 'required' => true],
                        ['bundle' => 'page', 'label' => 'Title', 'required' => true],
                    ],
                ],
                [
                    'entity_type' => 'node',
                    'name' => 'code',
                    'type' => 'string',
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Code'],
                        ['bundle' => 'page', 'label' => 'Code', 'constraints' => ['unique' => true]],
                    ],
                ],
            ],
        ], new ExecutionContext($actor, 'uniq-setup')));

        // Seed duplicate non-null codes on node.article + a unique code on node.page.
        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_1', 'fields' => ['title' => 'One', 'code' => 'DUP-1']],
            new ExecutionContext($actor, 'uniq-c1'),
        ));
        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_2', 'fields' => ['title' => 'Two', 'code' => 'DUP-1']],
            new ExecutionContext($actor, 'uniq-c2'),
        ));
        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_null_1', 'fields' => ['title' => 'Null 1']],
            new ExecutionContext($actor, 'uniq-c3'),
        ));
        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_null_2', 'fields' => ['title' => 'Null 2']],
            new ExecutionContext($actor, 'uniq-c4'),
        ));
        $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'page', 'id' => 'page_1', 'fields' => ['title' => 'Page 1', 'code' => 'PAGE-1']],
            new ExecutionContext($actor, 'uniq-c5'),
        ));

        // 1. Enabling unique: true via field_instance.attach fails with SchemaConflictException on dry-run AND live when duplicates exist!
        foreach ([true, false] as $dryRun) {
            try {
                $bus->execute(new OperationRequest(
                    'field_instance.attach',
                    [
                        'entity_type' => 'node',
                        'bundle' => 'article',
                        'field_name' => 'code',
                        'label' => 'Code',
                        'constraints' => ['unique' => true],
                    ],
                    new ExecutionContext($actor, 'uniq-attach-dup-' . (int) $dryRun, dryRun: $dryRun),
                ));
                self::fail('Expected SchemaConflictException when enabling unique on duplicate data.');
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString('art_1', $e->getMessage());
                self::assertStringContainsString('art_2', $e->getMessage());
            }
            $codeInst = $registry->getFieldInstance('node', 'article', 'code');
            self::assertNotNull($codeInst);
            self::assertFalse($codeInst->isUnique());
        }

        // 2. Enabling unique: true via schema.apply also fails cleanly on dry-run AND live without mutating config!
        foreach ([true, false] as $dryRun) {
            try {
                $bus->execute(new OperationRequest(
                    'schema.apply',
                    [
                        'fields' => [
                            [
                                'entity_type' => 'node',
                                'name' => 'code',
                                'type' => 'string',
                                'instances' => [
                                    ['bundle' => 'article', 'label' => 'Code', 'constraints' => ['unique' => true]],
                                ],
                            ],
                        ],
                    ],
                    new ExecutionContext($actor, 'uniq-apply-dup-' . (int) $dryRun, dryRun: $dryRun),
                ));
                self::fail('Expected SchemaConflictException in schema.apply when enabling unique on duplicate data.');
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString('art_1', $e->getMessage());
                self::assertStringContainsString('art_2', $e->getMessage());
            }
            $codeInst = $registry->getFieldInstance('node', 'article', 'code');
            self::assertNotNull($codeInst);
            self::assertFalse($codeInst->isUnique());
        }

        // Resolve duplicate on art_2 (leaving art_null_1 and art_null_2 with null code — multiple nulls are valid).
        $bus->execute(new OperationRequest(
            'entity.update',
            ['id' => 'art_2', 'fields' => ['code' => 'UNIQUE-2']],
            new ExecutionContext($actor, 'uniq-fix-dup'),
        ));

        // 3. Dry-run field_instance.attach succeeds without writing unique index rows.
        $bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'code',
                'label' => 'Code',
                'constraints' => ['unique' => true],
            ],
            new ExecutionContext($actor, 'uniq-attach-dry', dryRun: true),
        ));
        $instanceAfterDry = $registry->getFieldInstance('node', 'article', 'code');
        self::assertNotNull($instanceAfterDry);
        self::assertFalse($instanceAfterDry->isUnique());
        self::assertSame(
            0,
            $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'code')
                ->count(),
        );

        // 4. Live field_instance.attach backfills phrame_entity_unique_values for art_1 & art_2 (2 rows, skipping nulls).
        $bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'code',
                'label' => 'Code',
                'constraints' => ['unique' => true],
            ],
            new ExecutionContext($actor, 'uniq-attach-live'),
        ));
        $instanceAfterLive = $registry->getFieldInstance('node', 'article', 'code');
        self::assertNotNull($instanceAfterLive);
        self::assertTrue($instanceAfterLive->isUnique());
        self::assertSame(
            2,
            $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'code')
                ->count(),
        );

        // 5. Subsequent entity.create colliding with pre-existing art_1 fails with ValidationException!
        $collisionRejected = false;
        try {
            $bus->execute(new OperationRequest(
                'entity.create',
                ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Colliding', 'code' => 'DUP-1']],
                new ExecutionContext($actor, 'uniq-create-collide'),
            ));
        } catch (ValidationException) {
            $collisionRejected = true;
        }
        self::assertTrue($collisionRejected);

        // 6. Subsequent entity.upsert(match_by: 'code') matches pre-existing art_1 and updates it instead of creating a duplicate!
        $upserted = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'code',
                'fields' => ['title' => 'One Updated via Upsert', 'code' => 'DUP-1'],
            ],
            new ExecutionContext($actor, 'uniq-upsert-match'),
        ));
        self::assertSame('update', $upserted->data['action']);
        self::assertFalse($upserted->data['created']);
        self::assertSame('art_1', $upserted->target);

        // 7. Dry-run disabling unique: false does NOT purge unique index rows.
        $bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'code',
                'label' => 'Code',
                'constraints' => ['unique' => false],
            ],
            new ExecutionContext($actor, 'uniq-disable-dry', dryRun: true),
        ));
        self::assertSame(
            2,
            $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'code')
                ->count(),
        );

        // 8. Live disabling unique: false via field_instance.attach purges article's unique rows while preserving page's unique row!
        $bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'code',
                'label' => 'Code',
                'constraints' => ['unique' => false],
            ],
            new ExecutionContext($actor, 'uniq-disable-live'),
        ));
        self::assertSame(
            0,
            $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'code')
                ->count(),
        );
        self::assertSame(
            1,
            $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'page')
                ->andWhere('field_name', '=', 'code')
                ->count(),
        );

        // 9. Re-enable and disable unique via schema.apply to verify batch backfill and batch purge!
        $bus->execute(new OperationRequest(
            'schema.apply',
            [
                'fields' => [
                    [
                        'entity_type' => 'node',
                        'name' => 'code',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Code', 'constraints' => ['unique' => true]],
                        ],
                    ],
                ],
            ],
            new ExecutionContext($actor, 'uniq-apply-enable'),
        ));
        self::assertSame(
            2,
            $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'code')
                ->count(),
        );

        // Upsert matches art_2 after schema.apply backfill!
        $upserted2 = $bus->execute(new OperationRequest(
            'entity.upsert',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'match_by' => 'code',
                'fields' => ['title' => 'Two Updated via SchemaApply', 'code' => 'UNIQUE-2'],
            ],
            new ExecutionContext($actor, 'uniq-apply-upsert'),
        ));
        self::assertSame('update', $upserted2->data['action']);
        self::assertSame('art_2', $upserted2->target);

        $bus->execute(new OperationRequest(
            'schema.apply',
            [
                'fields' => [
                    [
                        'entity_type' => 'node',
                        'name' => 'code',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Code', 'constraints' => ['unique' => false]],
                        ],
                    ],
                ],
            ],
            new ExecutionContext($actor, 'uniq-apply-disable'),
        ));
        self::assertSame(
            0,
            $connection->query()->table(EntitySchemaInstaller::UNIQUE_VALUES_TABLE)
                ->where('entity_type', '=', 'node')
                ->andWhere('bundle', '=', 'article')
                ->andWhere('field_name', '=', 'code')
                ->count(),
        );

        // Creating a duplicate value now succeeds since unique was disabled and purged.
        $dupCreated = $bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Allowed Dup', 'code' => 'DUP-1']],
            new ExecutionContext($actor, 'uniq-allowed-dup'),
        ));
        self::assertIsString($dupCreated->target);
    }

    public function testSynchronizerRejectsInvalidMachineNames(): void
    {
        $kernel = $this->bootKernel();
        $sync = $kernel->container()->get(EntitySecondaryIndexSynchronizerInterface::class);
        self::assertInstanceOf(EntitySecondaryIndexSynchronizerInterface::class, $sync);

        $calls = [
            static fn() => $sync->purgeFieldInstance('Bad', 'article', 'slug'),
            static fn() => $sync->purgeFieldInstance('node', 'Bad', 'slug'),
            static fn() => $sync->purgeFieldInstance('node', 'article', 'Bad'),
            static fn() => $sync->assertNoUniqueDuplicates('Bad', 'article', 'slug'),
            static fn() => $sync->assertNoUniqueDuplicates('node', 'Bad', 'slug'),
            static fn() => $sync->assertNoUniqueDuplicates('node', 'article', 'Bad'),
            static fn() => $sync->backfillUniqueFieldInstance('Bad', 'article', 'slug'),
            static fn() => $sync->backfillUniqueFieldInstance('node', 'Bad', 'slug'),
            static fn() => $sync->backfillUniqueFieldInstance('node', 'article', 'Bad'),
            static fn() => $sync->purgeUniqueFieldInstance('Bad', 'article', 'slug'),
            static fn() => $sync->purgeUniqueFieldInstance('node', 'Bad', 'slug'),
            static fn() => $sync->purgeUniqueFieldInstance('node', 'article', 'Bad'),
        ];

        foreach ($calls as $idx => $call) {
            $threw = false;
            try {
                $call();
            } catch (EntityException) {
                $threw = true;
            }
            self::assertTrue($threw, sprintf('Expected EntityException for invalid machine name case #%d.', $idx));
        }
    }

    public function testFieldInstanceAttachAndSchemaApplyRevertConfigOnConcurrentUniqueBackfillFailure(): void
    {
        $kernel = $this->bootKernel();
        $bus = $this->bus($kernel);
        $registry = $kernel->container()->get(ConfigEntitySchemaRegistry::class);
        self::assertInstanceOf(ConfigEntitySchemaRegistry::class, $registry);
        $fieldTypes = $kernel->container()->get(FieldTypeRegistryInterface::class);
        self::assertInstanceOf(FieldTypeRegistryInterface::class, $fieldTypes);
        $actor = $this->actor('admin');

        $bus->execute(new OperationRequest('schema.apply', [
            'entity_types' => [['id' => 'node', 'label' => 'Node']],
            'bundles' => [['entity_type' => 'node', 'id' => 'article', 'label' => 'Article']],
            'fields' => [
                [
                    'entity_type' => 'node',
                    'name' => 'code',
                    'type' => 'string',
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Original Code', 'weight' => 5],
                    ],
                ],
                [
                    'entity_type' => 'node',
                    'name' => 'sku',
                    'type' => 'string',
                ],
            ],
        ], new ExecutionContext($actor, 'revert-setup')));

        $failingSync = new class ($registry) implements EntitySecondaryIndexSynchronizerInterface {
            /** @var list<string> */
            public array $asserted = [];

            /** @var list<string> */
            public array $backfilled = [];

            /** @var list<string> */
            public array $purged = [];

            /** @var array<string, bool> */
            public array $purgedWhileStillUnique = [];

            /** @var array<string, bool> */
            public array $failOnField = [];

            public function __construct(private readonly ConfigEntitySchemaRegistry $registry) {}

            public function purgeFieldInstance(string $entityType, string $bundle, string $fieldName): void {}

            public function assertNoUniqueDuplicates(string $entityType, string $bundle, string $fieldName): void
            {
                $this->asserted[] = $entityType . '.' . $bundle . '.' . $fieldName;
            }

            public function backfillUniqueFieldInstance(string $entityType, string $bundle, string $fieldName): int
            {
                $key = $entityType . '.' . $bundle . '.' . $fieldName;
                if ($this->failOnField[$key] ?? false) {
                    throw new SchemaConflictException(sprintf('Concurrent duplicate detected while backfilling "%s".', $key));
                }

                $this->backfilled[] = $key;

                return 1;
            }

            public function purgeUniqueFieldInstance(string $entityType, string $bundle, string $fieldName): void
            {
                $key = $entityType . '.' . $bundle . '.' . $fieldName;
                $this->purged[] = $key;
                $this->purgedWhileStillUnique[$key] = $this->registry->getFieldInstance($entityType, $bundle, $fieldName)?->isUnique() ?? false;
            }
        };

        $attachOp = new FieldInstanceAttachOperation($registry, $fieldTypes, $failingSync);

        // 1. Updating existing field instance (node.article.code) to unique: true fails backfill -> restores prior instance config.
        $failingSync->failOnField = ['node.article.code' => true];
        try {
            $attachOp->execute([
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'code',
                'label' => 'Updated Unique Code',
                'constraints' => ['unique' => true],
                'weight' => 99,
            ], new ExecutionContext($actor, 'revert-attach-update'));
            self::fail('Expected SchemaConflictException on concurrent backfill failure.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('Concurrent duplicate detected', $e->getMessage());
        }

        self::assertSame(['node.article.code'], $failingSync->asserted);
        $restoredCode = $registry->getFieldInstance('node', 'article', 'code');
        self::assertNotNull($restoredCode);
        self::assertFalse($restoredCode->isUnique());
        self::assertSame('Original Code', $restoredCode->label);
        self::assertSame(5, $restoredCode->weight);

        // 2. Creating brand-new unique field instance (node.article.sku) fails backfill -> deletes newly created instance.
        $failingSync->asserted = [];
        $failingSync->failOnField = ['node.article.sku' => true];
        try {
            $attachOp->execute([
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'sku',
                'label' => 'Unique SKU',
                'constraints' => ['unique' => true],
            ], new ExecutionContext($actor, 'revert-attach-create'));
            self::fail('Expected SchemaConflictException on concurrent backfill failure for new instance.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('Concurrent duplicate detected', $e->getMessage());
        }

        self::assertSame(['node.article.sku'], $failingSync->asserted);
        self::assertNull($registry->getFieldInstance('node', 'article', 'sku'));

        // 3. SchemaApplyOperation: code backfills OK, sku fails -> purges code unique index AND rolls back entire config snapshot.
        $failingSync->asserted = [];
        $failingSync->backfilled = [];
        $failingSync->purged = [];
        $failingSync->failOnField = ['node.article.sku' => true];

        $schemaApplyOp = new SchemaApplyOperation($registry, $failingSync);
        try {
            $schemaApplyOp->execute([
                'bundles' => [
                    ['entity_type' => 'node', 'id' => 'landing', 'label' => 'Landing Page'],
                ],
                'fields' => [
                    [
                        'entity_type' => 'node',
                        'name' => 'code',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Batch Unique Code', 'constraints' => ['unique' => true]],
                        ],
                    ],
                    [
                        'entity_type' => 'node',
                        'name' => 'sku',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Batch Unique SKU', 'constraints' => ['unique' => true]],
                        ],
                    ],
                ],
            ], new ExecutionContext($actor, 'revert-schema-apply'));
            self::fail('Expected SchemaConflictException on concurrent backfill failure in schema.apply.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('Concurrent duplicate detected', $e->getMessage());
        }

        self::assertSame(['node.article.code', 'node.article.sku'], $failingSync->asserted);
        self::assertSame(['node.article.code'], $failingSync->backfilled);
        self::assertSame(['node.article.code'], $failingSync->purged);
        self::assertSame(['node.article.code' => false], $failingSync->purgedWhileStillUnique);

        // Verify entire schema batch was rolled back cleanly:
        self::assertNull($registry->getBundle('node', 'landing'));
        self::assertNull($registry->getFieldInstance('node', 'article', 'sku'));
        $rolledBackCode = $registry->getFieldInstance('node', 'article', 'code');
        self::assertNotNull($rolledBackCode);
        self::assertFalse($rolledBackCode->isUnique());
        self::assertSame('Original Code', $rolledBackCode->label);

        // 4. rollbackSchemaSnapshot wraps unknown snapshot ConfigException into EntityException.
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Failed to roll back schema snapshot');
        $registry->rollbackSchemaSnapshot('snap_nonexistent', 'admin');
    }

    private function bootKernel(): Kernel
    {
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        return $kernel;
    }

    private function bus(Kernel $kernel): OperationBus
    {
        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        return $bus;
    }

    private function connection(Kernel $kernel): ConnectionInterface
    {
        $connection = $kernel->container()->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);

        return $connection;
    }

    private function repository(Kernel $kernel): EntityRepositoryInterface
    {
        $repo = $kernel->container()->get(EntityRepositoryInterface::class);
        self::assertInstanceOf(EntityRepositoryInterface::class, $repo);

        return $repo;
    }

    private function registry(Kernel $kernel): EntitySchemaRegistryInterface
    {
        $registry = $kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);

        return $registry;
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
