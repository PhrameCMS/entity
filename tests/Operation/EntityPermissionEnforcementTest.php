<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Operation;

use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class EntityPermissionEnforcementTest extends TestCase
{
    private OperationBus $bus;

    /** @var list<array{actor: string, operation: string, permissions: list<string>, context: array<string, mixed>}> */
    private array $policyChecks = [];

    protected function setUp(): void
    {
        $this->policyChecks = [];

        $enforcer = new class implements PolicyEnforcerInterface {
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

        $this->policyChecks = &$enforcer->checks;

        $policyModule = new class ($enforcer) implements ModuleInterface {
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

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            $policyModule,
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $this->bus = $bus;

        $admin = $this->actor('schema_admin', ['schema.modify', 'schema.read']);
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Content'], new ExecutionContext($admin, 'setup-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article', 'default_state' => 'draft'], new ExecutionContext($admin, 'setup-2')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'auto_pub', 'label' => 'Auto Pub', 'default_state' => 'published'], new ExecutionContext($admin, 'setup-3')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'page', 'label' => 'Page'], new ExecutionContext($admin, 'setup-4')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($admin, 'setup-5')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($admin, 'setup-6')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'auto_pub', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($admin, 'setup-7')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($admin, 'setup-8')));
    }

    public function testDraftOnlyActorCanCreateAndEditDraftsButCannotPublishOrDelete(): void
    {
        $draftAgent = $this->actor('draft_bot', [
            'entity.node.article.create',
            'entity.node.article.read',
            'entity.node.article.update',
            'entity.node.auto_pub.create',
        ]);

        // Can create draft article.
        $created = $this->bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'fields' => ['title' => 'AI Draft'],
                'state' => 'draft',
            ],
            context: new ExecutionContext($draftAgent, 'c-1'),
        ));
        $entityId = $created->target;
        self::assertIsString($entityId);
        $createdEntity = $created->data['entity'];
        self::assertIsArray($createdEntity);
        self::assertSame('draft', $createdEntity['state']);

        // Can read, list, revisions, references, update, and transition to in_review (requires .update).
        $this->bus->execute(new OperationRequest('entity.get', ['id' => $entityId], new ExecutionContext($draftAgent, 'c-2')));
        $this->bus->execute(new OperationRequest('entity.list', ['entity_type' => 'node', 'bundle' => 'article'], new ExecutionContext($draftAgent, 'c-3')));
        $this->bus->execute(new OperationRequest('entity.revisions', ['id' => $entityId], new ExecutionContext($draftAgent, 'c-4')));
        $refsResult = $this->bus->execute(new OperationRequest('entity.references', ['id' => $entityId], new ExecutionContext($draftAgent, 'c-4b')));
        self::assertSame($entityId, $refsResult->data['target_id']);
        self::assertSame(0, $refsResult->data['count']);
        $this->bus->execute(new OperationRequest('entity.update', ['id' => $entityId, 'fields' => ['title' => 'AI Draft v2']], new ExecutionContext($draftAgent, 'c-5')));

        $inReview = $this->bus->execute(new OperationRequest(
            operation: 'entity.transition',
            input: ['id' => $entityId, 'state' => 'in_review'],
            context: new ExecutionContext($draftAgent, 'c-6'),
        ));
        $inReviewEntity = $inReview->data['entity'];
        self::assertIsArray($inReviewEntity);
        self::assertSame('in_review', $inReviewEntity['state']);

        // Rejected when attempting entity.create with state: 'published'.
        $deniedCreatePublish = false;
        try {
            $this->bus->execute(new OperationRequest(
                operation: 'entity.create',
                input: [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'fields' => ['title' => 'Attempt Direct Publish'],
                    'state' => 'published',
                ],
                context: new ExecutionContext($draftAgent, 'c-7'),
            ));
        } catch (AuthorizationException $e) {
            $deniedCreatePublish = true;
            self::assertSame(['entity.node.article.create', 'entity.node.article.publish'], $e->requiredPermissions());
        }
        self::assertTrue($deniedCreatePublish, 'Draft-only actor must be rejected when creating a published entity.');

        // Rejected when omitting state on a bundle whose default_state is 'published'.
        $deniedDefaultPublish = false;
        try {
            $this->bus->execute(new OperationRequest(
                operation: 'entity.create',
                input: [
                    'entity_type' => 'node',
                    'bundle' => 'auto_pub',
                    'fields' => ['title' => 'Implicit Publish'],
                ],
                context: new ExecutionContext($draftAgent, 'c-8'),
            ));
        } catch (AuthorizationException $e) {
            $deniedDefaultPublish = true;
            self::assertSame(['entity.node.auto_pub.create', 'entity.node.auto_pub.publish'], $e->requiredPermissions());
        }
        self::assertTrue($deniedDefaultPublish, 'Draft-only actor must be rejected when bundle default_state is published.');

        // Rejected when attempting entity.transition to state: 'published'.
        $deniedTransitionPublish = false;
        try {
            $this->bus->execute(new OperationRequest(
                operation: 'entity.transition',
                input: ['id' => $entityId, 'state' => 'published'],
                context: new ExecutionContext($draftAgent, 'c-9'),
            ));
        } catch (AuthorizationException $e) {
            $deniedTransitionPublish = true;
            self::assertSame(['entity.node.article.publish'], $e->requiredPermissions());
        }
        self::assertTrue($deniedTransitionPublish, 'Draft-only actor must be rejected when transitioning to published.');

        // Rejected when attempting entity.delete.
        $deniedDelete = false;
        try {
            $this->bus->execute(new OperationRequest(
                operation: 'entity.delete',
                input: ['id' => $entityId],
                context: new ExecutionContext($draftAgent, 'c-10'),
            ));
        } catch (AuthorizationException $e) {
            $deniedDelete = true;
            self::assertSame(['entity.node.article.delete'], $e->requiredPermissions());
        }
        self::assertTrue($deniedDelete, 'Draft-only actor must be rejected when deleting.');

        // Rejected on another bundle ("page") for read/list/create.
        $deniedCrossBundle = false;
        try {
            $this->bus->execute(new OperationRequest(
                operation: 'entity.list',
                input: ['entity_type' => 'node', 'bundle' => 'page'],
                context: new ExecutionContext($draftAgent, 'c-11'),
            ));
        } catch (AuthorizationException $e) {
            $deniedCrossBundle = true;
            self::assertSame(['entity.node.page.read'], $e->requiredPermissions());
        }
        self::assertTrue($deniedCrossBundle);
    }

    public function testPublisherAndSchemaPermissionsAreEnforced(): void
    {
        $publisher = $this->actor('editor', [
            'entity.node.article.create',
            'entity.node.article.read',
            'entity.node.article.update',
            'entity.node.article.publish',
            'entity.node.article.delete',
        ]);

        // Publisher can create directly in published state and delete.
        $published = $this->bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'fields' => ['title' => 'Direct Published'],
                'state' => 'published',
            ],
            context: new ExecutionContext($publisher, 'p-1'),
        ));
        $publishedEntity = $published->data['entity'];
        self::assertIsArray($publishedEntity);
        self::assertSame('published', $publishedEntity['state']);

        $this->bus->execute(new OperationRequest(
            operation: 'entity.delete',
            input: ['id' => (string) $published->target],
            context: new ExecutionContext($publisher, 'p-2'),
        ));

        // Schema reader can read entity.schema but cannot call schema.modify operations.
        $schemaReader = $this->actor('reader', ['schema.read']);
        $schemaResult = $this->bus->execute(new OperationRequest(
            operation: 'entity.schema',
            input: ['entity_type' => 'node', 'bundle' => 'article'],
            context: new ExecutionContext($schemaReader, 's-1'),
        ));
        self::assertIsArray($schemaResult->data['schema']);

        $this->expectException(AuthorizationException::class);
        $this->bus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'taxonomy', 'label' => 'Taxonomy'],
            context: new ExecutionContext($schemaReader, 's-2'),
        ));
    }

    public function testUnauthorizedActorCannotReadUpdateOrRevisionsOfExistingEntity(): void
    {
        $creator = $this->actor('creator', ['entity.node.article.create']);
        $created = $this->bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Secret']],
            context: new ExecutionContext($creator, 'u-1'),
        ));
        $id = (string) $created->target;

        $noPerms = $this->actor('nobody', []);

        foreach (['entity.get', 'entity.update', 'entity.revisions', 'entity.references'] as $op) {
            $input = $op === 'entity.update' ? ['id' => $id, 'fields' => ['title' => 'Hacked']] : ['id' => $id];
            $caught = false;
            try {
                $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($noPerms, 'u-' . $op)));
            } catch (AuthorizationException $e) {
                $caught = true;
                $expectedPerm = $op === 'entity.update' ? 'entity.node.article.update' : 'entity.node.article.read';
                self::assertSame([$expectedPerm], $e->requiredPermissions());
            }
            self::assertTrue($caught, sprintf('Expected AuthorizationException for %s.', $op));
        }

        // Also ensure policy context carries entity_type and bundle for dynamic checks.
        self::assertNotEmpty($this->policyChecks);
        $lastCheck = $this->policyChecks[count($this->policyChecks) - 1];
        self::assertSame('node', $lastCheck['context']['entity_type'] ?? null);
        self::assertSame('article', $lastCheck['context']['bundle'] ?? null);
    }

    public function testUnauthorizedDeleteIsDeniedBeforeCheckingReferences(): void
    {
        $admin = $this->actor('schema_admin', ['schema.modify', 'schema.read']);
        $this->bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'node',
                'name' => 'related_page',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'node', 'target_bundles' => ['page']],
            ],
            new ExecutionContext($admin, 'ref-perm-1'),
        ));
        $this->bus->execute(new OperationRequest(
            'field_instance.attach',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'related_page',
                'label' => 'Related Page',
            ],
            new ExecutionContext($admin, 'ref-perm-2'),
        ));

        $creator = $this->actor('creator', ['entity.node.page.create', 'entity.node.article.create']);
        $page = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'page', 'id' => 'page_secret', 'fields' => ['title' => 'Secret Page']],
            new ExecutionContext($creator, 'ref-perm-3'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Private Draft', 'related_page' => (string) $page->target]],
            new ExecutionContext($creator, 'ref-perm-4'),
        ));

        // Unauthorized actor must receive AuthorizationException — NOT EntityReferencedException!
        $noPerms = $this->actor('intruder', []);
        $this->expectException(AuthorizationException::class);
        $this->bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => 'page_secret'],
            new ExecutionContext($noPerms, 'ref-perm-5', dryRun: true),
        ));
    }

    public function testScopedMutationsSucceedWithoutReadPermissionAndNeverLeakCrossBundleExistence(): void
    {
        $admin = $this->actor('schema_admin', ['schema.modify', 'schema.read']);
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], new ExecutionContext($admin, 'sc-setup-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'term', 'label' => 'Term'], new ExecutionContext($admin, 'sc-setup-2')));

        $creator = $this->actor('creator', ['entity.node.article.create']);
        $created = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Scoped Article'], 'state' => 'draft'],
            new ExecutionContext($creator, 'sc-1'),
        ));
        $articleId = (string) $created->target;

        // Update-only actor (NO .read permission) succeeds with matching scope and gets EntityNotFoundException on mismatch.
        $updateOnly = $this->actor('update_only', ['entity.node.article.update']);
        $dryUpdate = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Dry']],
            new ExecutionContext($updateOnly, 'sc-2', dryRun: true),
        ));
        self::assertTrue($dryUpdate->dryRun);

        $liveUpdate = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Updated']],
            new ExecutionContext($updateOnly, 'sc-3'),
        ));
        $liveUpdateEntity = $liveUpdate->data['entity'];
        self::assertIsArray($liveUpdateEntity);
        $liveUpdateFields = $liveUpdateEntity['fields'];
        self::assertIsArray($liveUpdateFields);
        self::assertSame('Updated', $liveUpdateFields['title'] ?? null);

        $dryTransition = $this->bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'in_review'],
            new ExecutionContext($updateOnly, 'sc-4', dryRun: true),
        ));
        self::assertTrue($dryTransition->dryRun);

        $liveTransition = $this->bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'in_review'],
            new ExecutionContext($updateOnly, 'sc-5'),
        ));
        $liveTransitionEntity = $liveTransition->data['entity'];
        self::assertIsArray($liveTransitionEntity);
        self::assertSame('in_review', $liveTransitionEntity['state']);

        // Mismatches for update-only actor throw EntityNotFoundException (NOT AuthorizationException) and skip entity RBAC.
        $this->policyChecks = [];
        foreach ([
            ['entity.update', ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'X']], false],
            ['entity.update', ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'X']], true],
            ['entity.update', ['id' => $articleId, 'entity_type' => 'taxonomy', 'fields' => ['title' => 'X']], false],
            ['entity.transition', ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page', 'state' => 'in_review'], false],
            ['entity.transition', ['id' => $articleId, 'entity_type' => 'taxonomy', 'state' => 'in_review'], true],
        ] as $idx => [$op, $input, $dryRun]) {
            $notFound = false;
            try {
                $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($updateOnly, 'sc-mis-' . $idx, dryRun: $dryRun)));
            } catch (EntityNotFoundException) {
                $notFound = true;
            }
            self::assertTrue($notFound, sprintf('Expected EntityNotFoundException for mismatch case #%d.', $idx));
        }
        $this->assertNoEntityScopedPolicyChecks();

        // Delete-only actor (NO .read permission): mismatch throws EntityNotFoundException, match succeeds.
        $deleteOnly = $this->actor('delete_only', ['entity.node.article.delete']);
        $this->policyChecks = [];
        foreach ([
            [['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page'], false],
            [['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page'], true],
            [['id' => $articleId, 'entity_type' => 'taxonomy'], false],
        ] as $idx => [$input, $dryRun]) {
            $notFound = false;
            try {
                $this->bus->execute(new OperationRequest('entity.delete', $input, new ExecutionContext($deleteOnly, 'sc-del-mis-' . $idx, dryRun: $dryRun)));
            } catch (EntityNotFoundException) {
                $notFound = true;
            }
            self::assertTrue($notFound, sprintf('Expected EntityNotFoundException for delete mismatch #%d.', $idx));
        }
        $this->assertNoEntityScopedPolicyChecks();

        $dryDelete = $this->bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($deleteOnly, 'sc-del-dry', dryRun: true),
        ));
        self::assertFalse($dryDelete->data['deleted']);

        $liveDelete = $this->bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($deleteOnly, 'sc-del-live'),
        ));
        self::assertTrue($liveDelete->data['deleted']);

        // Cross-bundle existence leak prevention: page_editor cannot discover article existence via AuthorizationException.
        $created2 = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Hidden Article'], 'state' => 'draft'],
            new ExecutionContext($creator, 'sc-2b'),
        ));
        $article2Id = (string) $created2->target;

        $pageEditor = $this->actor('page_editor', [
            'entity.node.page.update',
            'entity.node.page.delete',
            'entity.node.page.publish',
        ]);
        $this->policyChecks = [];
        foreach ([
            ['entity.update', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'Leak']], false],
            ['entity.update', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'Leak']], true],
            ['entity.delete', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page'], false],
            ['entity.delete', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page'], true],
            ['entity.transition', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'state' => 'in_review'], false],
            ['entity.transition', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'state' => 'published'], true],
        ] as $idx => [$op, $input, $dryRun]) {
            $notFound = false;
            try {
                $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($pageEditor, 'sc-leak-' . $idx, dryRun: $dryRun)));
            } catch (EntityNotFoundException) {
                $notFound = true;
            }
            self::assertTrue($notFound, sprintf('Expected EntityNotFoundException for cross-bundle case #%d.', $idx));
        }
        $this->assertNoEntityScopedPolicyChecks();

        // Unprivileged actor ("nobody") also gets EntityNotFoundException on mismatch and AuthorizationException on match.
        $nobody = $this->actor('nobody', []);
        $this->policyChecks = [];
        $notFoundNobody = false;
        try {
            $this->bus->execute(new OperationRequest(
                'entity.update',
                ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'X']],
                new ExecutionContext($nobody, 'sc-nobody-mis'),
            ));
        } catch (EntityNotFoundException) {
            $notFoundNobody = true;
        }
        self::assertTrue($notFoundNobody);
        $this->assertNoEntityScopedPolicyChecks();

        $this->expectException(AuthorizationException::class);
        $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'X']],
            new ExecutionContext($nobody, 'sc-nobody-match'),
        ));
    }

    public function testReadPublishedOnlyActorInEntityListSeesOnlyPublishedAndCannotBypassState(): void
    {
        $editor = $this->actor('editor', [
            'entity.node.article.create',
            'entity.node.article.read',
            'entity.node.article.update',
            'entity.node.article.publish',
        ]);

        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_draft', 'fields' => ['title' => 'Draft Article'], 'state' => 'draft'],
            new ExecutionContext($editor, 'rp-seed-1'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_review', 'fields' => ['title' => 'In Review Article'], 'state' => 'in_review'],
            new ExecutionContext($editor, 'rp-seed-2'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_pub_1', 'fields' => ['title' => 'Published One'], 'state' => 'published'],
            new ExecutionContext($editor, 'rp-seed-3'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_pub_2', 'fields' => ['title' => 'Published Two'], 'state' => 'published'],
            new ExecutionContext($editor, 'rp-seed-4'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'art_archived', 'fields' => ['title' => 'Archived Article'], 'state' => 'archived'],
            new ExecutionContext($editor, 'rp-seed-5'),
        ));

        // Full .read actor retains exact behavior across all workflow states.
        $fullReader = $this->actor('full_reader', ['entity.node.article.read']);
        $allResult = $this->bus->execute(new OperationRequest(
            'entity.list',
            ['entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($fullReader, 'rp-full-1'),
        ));
        self::assertSame(5, $allResult->data['total']);
        $allItems = $allResult->data['items'];
        self::assertIsArray($allItems);
        self::assertCount(5, $allItems);

        $fullDraftResult = $this->bus->execute(new OperationRequest(
            'entity.list',
            ['entity_type' => 'node', 'bundle' => 'article', 'state' => 'draft'],
            new ExecutionContext($fullReader, 'rp-full-2'),
        ));
        self::assertSame(1, $fullDraftResult->data['total']);

        $fullArchivedFilter = $this->bus->execute(new OperationRequest(
            'entity.list',
            ['entity_type' => 'node', 'bundle' => 'article', 'filters' => ['state' => 'archived']],
            new ExecutionContext($fullReader, 'rp-full-3'),
        ));
        self::assertSame(1, $fullArchivedFilter->data['total']);

        // .read_published-only actor: omitted state returns ONLY published entities and excludes drafts from total.
        $pubReader = $this->actor('pub_reader', ['entity.node.article.read_published']);
        $this->policyChecks = [];
        $listInput = ['entity_type' => 'node', 'bundle' => 'article'];
        $pubOmitted = $this->bus->execute(new OperationRequest(
            'entity.list',
            $listInput,
            new ExecutionContext($pubReader, 'rp-list-omitted'),
        ));
        self::assertSame(2, $pubOmitted->data['total']);
        $pubItems = $pubOmitted->data['items'];
        self::assertIsArray($pubItems);
        self::assertCount(2, $pubItems);
        $pubIds = [];
        foreach ($pubItems as $item) {
            self::assertIsArray($item);
            self::assertSame('published', $item['state']);
            self::assertIsString($item['id']);
            $pubIds[] = $item['id'];
        }
        self::assertSame(['art_pub_1', 'art_pub_2'], $pubIds);

        // Verify fallback policy check context for .read_published.
        $entityChecks = $this->entityScopedPolicyChecks();
        self::assertCount(2, $entityChecks);
        self::assertSame(['entity.node.article.read'], $entityChecks[0]['permissions']);
        self::assertSame(['entity.node.article.read_published'], $entityChecks[1]['permissions']);
        self::assertSame('entity.list', $entityChecks[1]['operation']);
        self::assertSame('node', $entityChecks[1]['context']['entity_type'] ?? null);
        self::assertSame('article', $entityChecks[1]['context']['bundle'] ?? null);
        self::assertSame('rp-list-omitted', $entityChecks[1]['context']['correlationId'] ?? null);
        self::assertFalse($entityChecks[1]['context']['dryRun'] ?? null);
        self::assertSame($listInput, $entityChecks[1]['context']['input'] ?? null);

        // Explicit state: 'published' succeeds.
        $pubExplicit = $this->bus->execute(new OperationRequest(
            'entity.list',
            ['entity_type' => 'node', 'bundle' => 'article', 'state' => 'published'],
            new ExecutionContext($pubReader, 'rp-list-explicit'),
        ));
        self::assertSame(2, $pubExplicit->data['total']);

        // Explicit filters['state'] === 'published' succeeds and still returns only published entities.
        $pubFilterPublished = $this->bus->execute(new OperationRequest(
            'entity.list',
            ['entity_type' => 'node', 'bundle' => 'article', 'filters' => ['state' => 'published']],
            new ExecutionContext($pubReader, 'rp-list-filter-pub'),
        ));
        self::assertSame(2, $pubFilterPublished->data['total']);

        // Regular field filters continue to work alongside published-only enforcement.
        $pubFilterTitle = $this->bus->execute(new OperationRequest(
            'entity.list',
            ['entity_type' => 'node', 'bundle' => 'article', 'filters' => ['title' => 'Published One']],
            new ExecutionContext($pubReader, 'rp-list-filter-title'),
        ));
        self::assertSame(1, $pubFilterTitle->data['total']);
        $titleItems = $pubFilterTitle->data['items'];
        self::assertIsArray($titleItems);
        self::assertIsArray($titleItems[0] ?? null);
        self::assertSame('art_pub_1', $titleItems[0]['id']);

        // Non-published explicit states throw AuthorizationException.
        foreach (['draft', 'in_review', 'archived'] as $forbiddenState) {
            $caught = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.list',
                    ['entity_type' => 'node', 'bundle' => 'article', 'state' => $forbiddenState],
                    new ExecutionContext($pubReader, 'rp-list-state-' . $forbiddenState),
                ));
            } catch (AuthorizationException $e) {
                $caught = true;
                self::assertSame('pub_reader', $e->actorId());
                self::assertSame('entity.list', $e->operation());
                self::assertSame(['entity.node.article.read'], $e->requiredPermissions());
                self::assertStringContainsString($forbiddenState, $e->getMessage());
            }
            self::assertTrue($caught, sprintf('Expected AuthorizationException for state "%s".', $forbiddenState));
        }

        // filters['state'] bypass attempts throw AuthorizationException.
        $bypassFilters = [
            'scalar_draft' => ['state' => 'draft'],
            'scalar_in_review' => ['state' => 'in_review'],
            'scalar_archived' => ['state' => 'archived'],
            'op_eq_draft' => ['state' => ['eq' => 'draft']],
            'op_neq_published' => ['state' => ['neq' => 'published']],
            'op_bang_eq_archived' => ['state' => ['!=' => 'archived']],
            'op_in_mixed' => ['state' => ['in' => ['draft', 'published']]],
            'list_shorthand' => ['state' => ['draft', 'published']],
            'op_contains' => ['state' => ['contains' => 'draft']],
            'null_value' => ['state' => null],
        ];
        foreach ($bypassFilters as $case => $filters) {
            $caught = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.list',
                    ['entity_type' => 'node', 'bundle' => 'article', 'filters' => $filters],
                    new ExecutionContext($pubReader, 'rp-list-bypass-' . $case),
                ));
            } catch (AuthorizationException $e) {
                $caught = true;
                self::assertSame('pub_reader', $e->actorId());
                self::assertSame('entity.list', $e->operation());
                self::assertSame(['entity.node.article.read'], $e->requiredPermissions());
                self::assertStringContainsString('non-published', $e->getMessage());
            }
            self::assertTrue($caught, sprintf('Expected AuthorizationException for filters bypass case "%s".', $case));
        }

        // Cross-bundle isolation: article.read_published does not grant page.list.
        $crossBundleDenied = false;
        try {
            $this->bus->execute(new OperationRequest(
                'entity.list',
                ['entity_type' => 'node', 'bundle' => 'page'],
                new ExecutionContext($pubReader, 'rp-list-cross-bundle'),
            ));
        } catch (AuthorizationException $e) {
            $crossBundleDenied = true;
            self::assertSame(['entity.node.page.read'], $e->requiredPermissions());
        }
        self::assertTrue($crossBundleDenied);

        // No-permission actor is rejected for both omitted and explicit published state.
        $nobody = $this->actor('nobody', []);
        foreach (
            [
                ['entity_type' => 'node', 'bundle' => 'article'],
                ['entity_type' => 'node', 'bundle' => 'article', 'state' => 'published'],
            ] as $idx => $input
        ) {
            $denied = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.list',
                    $input,
                    new ExecutionContext($nobody, 'rp-list-nobody-' . $idx),
                ));
            } catch (AuthorizationException $e) {
                $denied = true;
                self::assertSame(['entity.node.article.read'], $e->requiredPermissions());
            }
            self::assertTrue($denied);
        }
    }

    public function testReadPublishedOnlyActorInEntityGetReturnsPublishedAndHidesNonPublishedWithoutOracle(): void
    {
        $editor = $this->actor('editor', [
            'entity.node.article.create',
            'entity.node.article.publish',
            'entity.node.page.create',
            'entity.node.page.publish',
        ]);

        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'get_draft', 'fields' => ['title' => 'Draft'], 'state' => 'draft'],
            new ExecutionContext($editor, 'rp-get-seed-1'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'get_review', 'fields' => ['title' => 'Review'], 'state' => 'in_review'],
            new ExecutionContext($editor, 'rp-get-seed-2'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'get_pub', 'fields' => ['title' => 'Published'], 'state' => 'published'],
            new ExecutionContext($editor, 'rp-get-seed-3'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'get_archived', 'fields' => ['title' => 'Archived'], 'state' => 'archived'],
            new ExecutionContext($editor, 'rp-get-seed-4'),
        ));
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'page', 'id' => 'get_page_pub', 'fields' => ['title' => 'Page Published'], 'state' => 'published'],
            new ExecutionContext($editor, 'rp-get-seed-5'),
        ));

        // Full .read actor gets draft, in_review, published, and archived entities.
        $fullReader = $this->actor('full_reader', ['entity.node.article.read']);
        foreach (['get_draft' => 'draft', 'get_review' => 'in_review', 'get_pub' => 'published', 'get_archived' => 'archived'] as $id => $expectedState) {
            $res = $this->bus->execute(new OperationRequest(
                'entity.get',
                ['id' => $id],
                new ExecutionContext($fullReader, 'rp-get-full-' . $id),
            ));
            $entity = $res->data['entity'];
            self::assertIsArray($entity);
            self::assertSame($id, $entity['id']);
            self::assertSame($expectedState, $entity['state']);
        }

        // .read_published-only actor gets published entity.
        $pubReader = $this->actor('pub_reader', ['entity.node.article.read_published']);
        $this->policyChecks = [];
        $getInput = ['id' => 'get_pub'];
        $pubRes = $this->bus->execute(new OperationRequest(
            'entity.get',
            $getInput,
            new ExecutionContext($pubReader, 'rp-get-pub'),
        ));
        $pubEntity = $pubRes->data['entity'];
        self::assertIsArray($pubEntity);
        self::assertSame('get_pub', $pubEntity['id']);
        self::assertSame('published', $pubEntity['state']);

        // Verify fallback policy check context for .read_published.
        $entityChecks = $this->entityScopedPolicyChecks();
        self::assertCount(2, $entityChecks);
        self::assertSame(['entity.node.article.read'], $entityChecks[0]['permissions']);
        self::assertSame(['entity.node.article.read_published'], $entityChecks[1]['permissions']);
        self::assertSame('entity.get', $entityChecks[1]['operation']);
        self::assertSame('node', $entityChecks[1]['context']['entity_type'] ?? null);
        self::assertSame('article', $entityChecks[1]['context']['bundle'] ?? null);
        self::assertSame('rp-get-pub', $entityChecks[1]['context']['correlationId'] ?? null);
        self::assertFalse($entityChecks[1]['context']['dryRun'] ?? null);
        self::assertSame($getInput, $entityChecks[1]['context']['input'] ?? null);

        // Nonexistent ID baseline error message.
        $missingMessage = null;
        try {
            $this->bus->execute(new OperationRequest(
                'entity.get',
                ['id' => 'get_nonexistent'],
                new ExecutionContext($pubReader, 'rp-get-missing'),
            ));
        } catch (EntityNotFoundException $e) {
            $missingMessage = $e->getMessage();
        }
        self::assertSame('Entity "get_nonexistent" was not found.', $missingMessage);

        // Draft, in_review, and archived IDs throw the exact same EntityNotFoundException shape (no existence oracle).
        foreach (['get_draft', 'get_review', 'get_archived'] as $hiddenId) {
            $caughtNotFound = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.get',
                    ['id' => $hiddenId],
                    new ExecutionContext($pubReader, 'rp-get-hidden-' . $hiddenId),
                ));
            } catch (EntityNotFoundException $e) {
                $caughtNotFound = true;
                self::assertSame(sprintf('Entity "%s" was not found.', $hiddenId), $e->getMessage());
            }
            self::assertTrue($caughtNotFound, sprintf('Expected EntityNotFoundException for hidden entity "%s".', $hiddenId));
        }

        // Cross-bundle isolation: article.read_published does not grant page.get.
        $crossBundleDenied = false;
        try {
            $this->bus->execute(new OperationRequest(
                'entity.get',
                ['id' => 'get_page_pub'],
                new ExecutionContext($pubReader, 'rp-get-cross-bundle'),
            ));
        } catch (AuthorizationException $e) {
            $crossBundleDenied = true;
            self::assertSame(['entity.node.page.read'], $e->requiredPermissions());
        }
        self::assertTrue($crossBundleDenied);

        // No-permission actor receives AuthorizationException on both published and draft entities.
        $nobody = $this->actor('nobody', []);
        foreach (['get_pub', 'get_draft'] as $id) {
            $denied = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.get',
                    ['id' => $id],
                    new ExecutionContext($nobody, 'rp-get-nobody-' . $id),
                ));
            } catch (AuthorizationException $e) {
                $denied = true;
                self::assertSame(['entity.node.article.read'], $e->requiredPermissions());
            }
            self::assertTrue($denied, sprintf('Expected AuthorizationException for nobody on "%s".', $id));
        }
    }

    public function testReadPublishedPermissionIsRejectedByRevisionsReferencesAndAllMutations(): void
    {
        $editor = $this->actor('editor', [
            'entity.node.article.create',
            'entity.node.article.publish',
        ]);
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'pub_only_target', 'fields' => ['title' => 'Published Target'], 'state' => 'published'],
            new ExecutionContext($editor, 'rp-nonleak-seed'),
        ));

        $pubReader = $this->actor('pub_reader', ['entity.node.article.read_published']);

        $rejectedCalls = [
            ['entity.revisions', ['id' => 'pub_only_target'], ['entity.node.article.read']],
            ['entity.references', ['id' => 'pub_only_target'], ['entity.node.article.read']],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Nope'], 'state' => 'draft'], ['entity.node.article.create']],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Nope'], 'state' => 'published'], ['entity.node.article.create', 'entity.node.article.publish']],
            ['entity.update', ['id' => 'pub_only_target', 'fields' => ['title' => 'Mutated']], ['entity.node.article.update']],
            ['entity.delete', ['id' => 'pub_only_target'], ['entity.node.article.delete']],
            ['entity.transition', ['id' => 'pub_only_target', 'state' => 'archived'], ['entity.node.article.update']],
            ['entity.transition', ['id' => 'pub_only_target', 'state' => 'published'], ['entity.node.article.publish']],
        ];

        foreach ($rejectedCalls as $idx => [$operation, $input, $expectedPermissions]) {
            $caught = false;
            try {
                $this->bus->execute(new OperationRequest(
                    $operation,
                    $input,
                    new ExecutionContext($pubReader, 'rp-nonleak-' . $idx),
                ));
            } catch (AuthorizationException $e) {
                $caught = true;
                self::assertSame($expectedPermissions, $e->requiredPermissions(), sprintf('Unexpected required permissions for %s.', $operation));
            }
            self::assertTrue($caught, sprintf('Operation "%s" must reject .read_published-only actors.', $operation));
        }
    }

    private function assertNoEntityScopedPolicyChecks(): void
    {
        foreach ($this->policyChecks as $check) {
            self::assertSame(
                [],
                $check['permissions'],
                'Operation-level entity RBAC must not run on scope mismatch.',
            );
        }
    }

    /**
     * @return list<array{actor: string, operation: string, permissions: list<string>, context: array<string, mixed>}>
     */
    private function entityScopedPolicyChecks(): array
    {
        return array_values(array_filter(
            $this->policyChecks,
            static fn(array $check): bool => $check['permissions'] !== [],
        ));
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
}
