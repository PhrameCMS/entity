<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Operation;

use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\EntityReferenceIndexInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\EntityReferencedException;
use PhrameCms\Entity\Model\EntityReferenceUsage;
use PhrameCms\Entity\Operation\EntityDeleteOperation;
use PhrameCms\Entity\Operation\EntityReferencesOperation;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Entity\Workflow\WorkflowState;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class EntityPermissionEnforcementTest extends TestCase
{
    private OperationBus $bus;

    private ContainerInterface $container;

    private InMemoryAuditLogger $auditLogger;

    /** @var list<array{actor: string, operation: string, permissions: list<string>, context: array<string, mixed>}> */
    private array $policyChecks = [];

    protected function setUp(): void
    {
        $this->policyChecks = [];
        $this->auditLogger = new InMemoryAuditLogger();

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

        $policyModule = new class ($enforcer, $this->auditLogger) implements ModuleInterface {
            public function __construct(
                private PolicyEnforcerInterface $enforcer,
                private AuditLoggerInterface $auditLogger,
            ) {}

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
                $builder->singleton(AuditLoggerInterface::class, fn(): AuditLoggerInterface => $this->auditLogger);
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

        $this->container = $kernel->container();
        $bus = $this->container->get(OperationBus::class);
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
        self::assertSame(0, $refsResult->data['redacted_count']);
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

        // Update-only actor (NO .read permission) succeeds with matching scope and runs entity RBAC exactly once.
        $updateOnly = $this->actor('update_only', ['entity.node.article.update']);
        $this->policyChecks = [];
        $dryUpdate = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Dry']],
            new ExecutionContext($updateOnly, 'sc-2', dryRun: true),
        ));
        self::assertTrue($dryUpdate->dryRun);
        self::assertCount(1, $this->entityScopedPolicyChecks());

        $this->policyChecks = [];
        $liveUpdate = $this->bus->execute(new OperationRequest(
            'entity.update',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Updated']],
            new ExecutionContext($updateOnly, 'sc-3'),
        ));
        self::assertCount(1, $this->entityScopedPolicyChecks());
        $liveUpdateEntity = $liveUpdate->data['entity'];
        self::assertIsArray($liveUpdateEntity);
        $liveUpdateFields = $liveUpdateEntity['fields'];
        self::assertIsArray($liveUpdateFields);
        self::assertSame('Updated', $liveUpdateFields['title'] ?? null);

        $this->policyChecks = [];
        $dryTransition = $this->bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'in_review'],
            new ExecutionContext($updateOnly, 'sc-4', dryRun: true),
        ));
        self::assertTrue($dryTransition->dryRun);
        self::assertCount(1, $this->entityScopedPolicyChecks());

        $this->policyChecks = [];
        $liveTransition = $this->bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'in_review'],
            new ExecutionContext($updateOnly, 'sc-5'),
        ));
        self::assertCount(1, $this->entityScopedPolicyChecks());
        $liveTransitionEntity = $liveTransition->data['entity'];
        self::assertIsArray($liveTransitionEntity);
        self::assertSame('in_review', $liveTransitionEntity['state']);

        // Partial-scope mismatches (only entity_type or only bundle provided) throw EntityNotFoundException and skip entity RBAC.
        $this->policyChecks = [];
        foreach ([
            ['entity.update', ['id' => $articleId, 'entity_type' => 'taxonomy', 'fields' => ['title' => 'X']], false],
            ['entity.update', ['id' => $articleId, 'bundle' => 'page', 'fields' => ['title' => 'X']], true],
            ['entity.transition', ['id' => $articleId, 'entity_type' => 'taxonomy', 'state' => 'in_review'], true],
            ['entity.transition', ['id' => $articleId, 'bundle' => 'page', 'state' => 'in_review'], false],
        ] as $idx => [$op, $input, $dryRun]) {
            $notFound = false;
            try {
                $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($updateOnly, 'sc-partial-mis-' . $idx, dryRun: $dryRun)));
            } catch (EntityNotFoundException) {
                $notFound = true;
            }
            self::assertTrue($notFound, sprintf('Expected EntityNotFoundException for partial-scope mismatch case #%d.', $idx));
        }
        $this->assertNoEntityScopedPolicyChecks();

        // Full-scope calls to a bundle the actor lacks permission for throw AuthorizationException before findById.
        foreach ([
            ['entity.update', ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'X']], false, 'entity.node.page.update'],
            ['entity.update', ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'X']], true, 'entity.node.page.update'],
            ['entity.transition', ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page', 'state' => 'in_review'], false, 'entity.node.page.update'],
        ] as $idx => [$op, $input, $dryRun, $expectedPermission]) {
            $denied = false;
            try {
                $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($updateOnly, 'sc-unauth-' . $idx, dryRun: $dryRun)));
            } catch (AuthorizationException $e) {
                $denied = true;
                self::assertSame([$expectedPermission], $e->requiredPermissions());
            }
            self::assertTrue($denied, sprintf('Expected AuthorizationException for unauthorized full-scope case #%d.', $idx));
        }

        // Delete-only actor (NO .read permission): partial-scope mismatch throws EntityNotFoundException, unauthorized full-scope throws AuthorizationException, match succeeds.
        $deleteOnly = $this->actor('delete_only', ['entity.node.article.delete']);
        $this->policyChecks = [];
        foreach ([
            [['id' => $articleId, 'entity_type' => 'taxonomy'], false],
            [['id' => $articleId, 'bundle' => 'page'], true],
        ] as $idx => [$input, $dryRun]) {
            $notFound = false;
            try {
                $this->bus->execute(new OperationRequest('entity.delete', $input, new ExecutionContext($deleteOnly, 'sc-del-partial-mis-' . $idx, dryRun: $dryRun)));
            } catch (EntityNotFoundException) {
                $notFound = true;
            }
            self::assertTrue($notFound, sprintf('Expected EntityNotFoundException for delete partial-scope mismatch #%d.', $idx));
        }
        $this->assertNoEntityScopedPolicyChecks();

        foreach ([
            [['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page'], false],
            [['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'page'], true],
        ] as $idx => [$input, $dryRun]) {
            $denied = false;
            try {
                $this->bus->execute(new OperationRequest('entity.delete', $input, new ExecutionContext($deleteOnly, 'sc-del-unauth-' . $idx, dryRun: $dryRun)));
            } catch (AuthorizationException $e) {
                $denied = true;
                self::assertSame(['entity.node.page.delete'], $e->requiredPermissions());
            }
            self::assertTrue($denied, sprintf('Expected AuthorizationException for unauthorized scoped delete #%d.', $idx));
        }

        $this->policyChecks = [];
        $dryDelete = $this->bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($deleteOnly, 'sc-del-dry', dryRun: true),
        ));
        self::assertFalse($dryDelete->data['deleted']);
        self::assertCount(1, $this->entityScopedPolicyChecks());

        $this->policyChecks = [];
        $liveDelete = $this->bus->execute(new OperationRequest(
            'entity.delete',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article'],
            new ExecutionContext($deleteOnly, 'sc-del-live'),
        ));
        self::assertTrue($liveDelete->data['deleted']);
        self::assertCount(1, $this->entityScopedPolicyChecks());

        // Cross-bundle existence leak prevention: authorized page_editor probing an article ID under node/page gets EntityNotFoundException and never checks article permissions.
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
            ['entity.update', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'Leak']], false, 'entity.node.page.update'],
            ['entity.update', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'Leak']], true, 'entity.node.page.update'],
            ['entity.delete', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page'], false, 'entity.node.page.delete'],
            ['entity.delete', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page'], true, 'entity.node.page.delete'],
            ['entity.transition', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'state' => 'in_review'], false, 'entity.node.page.update'],
            ['entity.transition', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'state' => 'published'], true, 'entity.node.page.publish'],
        ] as $idx => [$op, $input, $dryRun, $expectedPermission]) {
            $this->policyChecks = [];
            $notFound = false;
            try {
                $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($pageEditor, 'sc-leak-' . $idx, dryRun: $dryRun)));
            } catch (EntityNotFoundException) {
                $notFound = true;
            }
            self::assertTrue($notFound, sprintf('Expected EntityNotFoundException for cross-bundle case #%d.', $idx));
            $scopedChecks = $this->entityScopedPolicyChecks();
            self::assertCount(1, $scopedChecks);
            self::assertSame([$expectedPermission], $scopedChecks[0]['permissions']);
            self::assertSame('node', $scopedChecks[0]['context']['entity_type'] ?? null);
            self::assertSame('page', $scopedChecks[0]['context']['bundle'] ?? null);
        }

        // Unprivileged actor ("nobody") ALWAYS gets AuthorizationException on full-scope mutations regardless of whether ID matches, mismatches, or does not exist.
        $nobody = $this->actor('nobody', []);
        foreach ([
            ['entity.update', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'X']], 'entity.node.page.update'],
            ['entity.update', ['id' => 'nonexistent_id', 'entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'X']], 'entity.node.page.update'],
            ['entity.update', ['id' => $article2Id, 'entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'X']], 'entity.node.article.update'],
        ] as $idx => [$op, $input, $expectedPermission]) {
            $denied = false;
            try {
                $this->bus->execute(new OperationRequest($op, $input, new ExecutionContext($nobody, 'sc-nobody-' . $idx)));
            } catch (AuthorizationException $e) {
                $denied = true;
                self::assertSame([$expectedPermission], $e->requiredPermissions());
            }
            self::assertTrue($denied, sprintf('Expected AuthorizationException for nobody full-scope case #%d.', $idx));
        }
    }

    public function testScopedMutationPreCheckClosesExistenceOraclePreservesAuditAndAllowsPublishOnlyTransition(): void
    {
        $creator = $this->actor('creator', ['entity.node.article.create', 'entity.node.page.create']);
        $articleId = (string) $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Article 1'], 'state' => 'draft'],
            new ExecutionContext($creator, 'oracle-seed-1'),
        ))->target;
        $pageId = (string) $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'page', 'fields' => ['title' => 'Page 1'], 'state' => 'draft'],
            new ExecutionContext($creator, 'oracle-seed-2'),
        ))->target;

        // 1. Unauthorized actor probing node/article with: existing article ID, existing page ID, and missing ID.
        // Every combination must throw AuthorizationException (403) and emit a failed OperationBus AuditRecord.
        $nobody = $this->actor('nobody', []);
        $probeIds = [$articleId, $pageId, 'missing_entity_id'];
        $cases = [
            ['entity.update', static fn(string $id): array => ['id' => $id, 'entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Hacked']], 'entity.node.article.update', null],
            ['entity.delete', static fn(string $id): array => ['id' => $id, 'entity_type' => 'node', 'bundle' => 'article'], 'entity.node.article.delete', null],
            ['entity.transition', static fn(string $id): array => ['id' => $id, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'in_review'], 'entity.node.article.update', 'in_review'],
            ['entity.transition', static fn(string $id): array => ['id' => $id, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'published'], 'entity.node.article.publish', 'published'],
        ];

        foreach ($probeIds as $idIdx => $probeId) {
            foreach ($cases as $caseIdx => [$op, $inputBuilder, $expectedPerm, $expectedTargetState]) {
                foreach ([false, true] as $dryRun) {
                    $this->auditLogger->clear();
                    $this->policyChecks = [];
                    $correlationId = sprintf('oracle-%d-%d-%d', $idIdx, $caseIdx, (int) $dryRun);
                    $denied = false;

                    try {
                        $this->bus->execute(new OperationRequest(
                            $op,
                            $inputBuilder($probeId),
                            new ExecutionContext($nobody, $correlationId, dryRun: $dryRun),
                        ));
                    } catch (AuthorizationException $e) {
                        $denied = true;
                        self::assertSame([$expectedPerm], $e->requiredPermissions());
                    }

                    self::assertTrue($denied, sprintf('Expected 403 for %s probe "%s" (dryRun=%s).', $op, $probeId, $dryRun ? 'true' : 'false'));

                    $scopedChecks = $this->entityScopedPolicyChecks();
                    self::assertCount(1, $scopedChecks);
                    self::assertSame('node', $scopedChecks[0]['context']['entity_type'] ?? null);
                    self::assertSame('article', $scopedChecks[0]['context']['bundle'] ?? null);
                    if ($expectedTargetState !== null) {
                        self::assertSame($expectedTargetState, $scopedChecks[0]['context']['target_state'] ?? null);
                    }

                    $audit = $this->auditLogger->last();
                    self::assertNotNull($audit);
                    self::assertFalse($audit->success);
                    self::assertSame($op, $audit->operation);
                    self::assertSame($correlationId, $audit->correlationId);
                    self::assertSame(AuthorizationException::class, $audit->metadata['exception'] ?? null);
                }
            }
        }

        // 2. Authorized caller probing a missing ID or cross-bundle ID receives EntityNotFoundException (404).
        $articleEditor = $this->actor('article_editor', [
            'entity.node.article.update',
            'entity.node.article.delete',
            'entity.node.article.publish',
        ]);
        foreach ([$pageId, 'missing_entity_id'] as $probeId) {
            foreach ($cases as [$op, $inputBuilder, $expectedPerm]) {
                $this->policyChecks = [];
                $notFound = false;
                try {
                    $this->bus->execute(new OperationRequest(
                        $op,
                        $inputBuilder($probeId),
                        new ExecutionContext($articleEditor, 'auth-404-' . $op . '-' . $probeId),
                    ));
                } catch (EntityNotFoundException) {
                    $notFound = true;
                }
                self::assertTrue($notFound, sprintf('Expected 404 for authorized %s probe "%s".', $op, $probeId));
                $scopedChecks = $this->entityScopedPolicyChecks();
                self::assertCount(1, $scopedChecks);
                self::assertSame([$expectedPerm], $scopedChecks[0]['permissions']);
            }
        }

        // 3. Publish-only actor (entity.node.article.publish WITHOUT .update) succeeds on scoped transition to published,
        // gets 404 for missing/cross-bundle publish probes, and gets 403 for non-publish transitions even on missing IDs.
        $publishOnly = $this->actor('publish_only', ['entity.node.article.publish']);

        $deniedReview = false;
        try {
            $this->bus->execute(new OperationRequest(
                'entity.transition',
                ['id' => 'missing_entity_id', 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'in_review'],
                new ExecutionContext($publishOnly, 'pub-only-review'),
            ));
        } catch (AuthorizationException $e) {
            $deniedReview = true;
            self::assertSame(['entity.node.article.update'], $e->requiredPermissions());
        }
        self::assertTrue($deniedReview);

        $notFoundPublish = false;
        try {
            $this->bus->execute(new OperationRequest(
                'entity.transition',
                ['id' => $pageId, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'published'],
                new ExecutionContext($publishOnly, 'pub-only-cross'),
            ));
        } catch (EntityNotFoundException) {
            $notFoundPublish = true;
        }
        self::assertTrue($notFoundPublish);

        $this->policyChecks = [];
        $dryPublished = $this->bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'published'],
            new ExecutionContext($publishOnly, 'pub-only-dry', dryRun: true),
        ));
        self::assertTrue($dryPublished->dryRun);
        self::assertCount(1, $this->entityScopedPolicyChecks());

        $this->policyChecks = [];
        $livePublished = $this->bus->execute(new OperationRequest(
            'entity.transition',
            ['id' => $articleId, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'published'],
            new ExecutionContext($publishOnly, 'pub-only-live'),
        ));
        $publishedEntity = $livePublished->data['entity'];
        self::assertIsArray($publishedEntity);
        self::assertSame('published', $publishedEntity['state']);
        self::assertCount(1, $this->entityScopedPolicyChecks());

        // 4. Partial scope (only entity_type or only bundle) still enforces RBAC on matching entity once for all three operations.
        foreach ([
            ['entity.update', ['id' => $articleId, 'entity_type' => 'node', 'fields' => ['title' => 'Partial']], 'entity.node.article.update'],
            ['entity.update', ['id' => $articleId, 'bundle' => 'article', 'fields' => ['title' => 'Partial']], 'entity.node.article.update'],
            ['entity.delete', ['id' => $articleId, 'entity_type' => 'node'], 'entity.node.article.delete'],
            ['entity.delete', ['id' => $articleId, 'bundle' => 'article'], 'entity.node.article.delete'],
            ['entity.transition', ['id' => $articleId, 'entity_type' => 'node', 'state' => 'archived'], 'entity.node.article.update'],
            ['entity.transition', ['id' => $articleId, 'bundle' => 'article', 'state' => 'archived'], 'entity.node.article.update'],
        ] as $idx => [$op, $input, $expectedPerm]) {
            $this->policyChecks = [];
            $partialDenied = false;
            try {
                $this->bus->execute(new OperationRequest(
                    $op,
                    $input,
                    new ExecutionContext($publishOnly, 'partial-denied-' . $idx),
                ));
            } catch (AuthorizationException $e) {
                $partialDenied = true;
                self::assertSame([$expectedPerm], $e->requiredPermissions());
            }
            self::assertTrue($partialDenied, sprintf('Expected AuthorizationException for partial-scope case #%d.', $idx));
            self::assertCount(1, $this->entityScopedPolicyChecks());
        }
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

        // any_of filters work alongside published-only enforcement and exclude draft/archived entities.
        $pubAnyOf = $this->bus->execute(new OperationRequest(
            'entity.list',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'any_of' => [
                    ['title' => 'Published One'],
                    ['title' => 'Draft One'],
                ],
            ],
            new ExecutionContext($pubReader, 'rp-list-any-of'),
        ));
        self::assertSame(1, $pubAnyOf->data['total']);
        self::assertIsArray($pubAnyOf->data['items']);
        self::assertIsArray($pubAnyOf->data['items'][0] ?? null);
        self::assertSame('art_pub_1', $pubAnyOf->data['items'][0]['id']);

        // any_of branch with explicit state='published' succeeds and still returns only published entities.
        $pubAnyOfPublished = $this->bus->execute(new OperationRequest(
            'entity.list',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'any_of' => [
                    ['state' => 'published'],
                ],
            ],
            new ExecutionContext($pubReader, 'rp-list-any-of-pub'),
        ));
        self::assertSame(2, $pubAnyOfPublished->data['total']);

        // any_of branches attempting non-published state filters throw AuthorizationException.
        foreach ([
            'branch_draft' => [['title' => 'Published One'], ['state' => 'draft']],
            'branch_neq_published' => [['state' => ['neq' => 'published']]],
            'branch_null_state' => [['state' => null]],
        ] as $case => $anyOfBypass) {
            $caught = false;
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.list',
                    ['entity_type' => 'node', 'bundle' => 'article', 'any_of' => $anyOfBypass],
                    new ExecutionContext($pubReader, 'rp-list-any-of-bypass-' . $case),
                ));
            } catch (AuthorizationException $e) {
                $caught = true;
                self::assertSame('pub_reader', $e->actorId());
                self::assertSame('entity.list', $e->operation());
                self::assertSame(['entity.node.article.read'], $e->requiredPermissions());
                self::assertStringContainsString('non-published', $e->getMessage());
            }
            self::assertTrue($caught, sprintf('Expected AuthorizationException for any_of bypass case "%s".', $case));
        }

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

    public function testEntityReferencesAndDeleteEnforceSourceBundleReadAndReadPublishedPermissions(): void
    {
        $admin = $this->actor('schema_admin', ['schema.modify', 'schema.read']);
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], new ExecutionContext($admin, 'refauth-s1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'], new ExecutionContext($admin, 'refauth-s2')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'taxonomy', 'name' => 'name', 'type' => 'string'], new ExecutionContext($admin, 'refauth-s3')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'field_name' => 'name', 'label' => 'Name', 'required' => true], new ExecutionContext($admin, 'refauth-s4')));
        $this->bus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'node',
            'name' => 'tag_ref',
            'type' => 'entity_reference',
            'settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['tag']],
        ], new ExecutionContext($admin, 'refauth-s5')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'tag_ref', 'label' => 'Tag'], new ExecutionContext($admin, 'refauth-s6')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'tag_ref', 'label' => 'Tag'], new ExecutionContext($admin, 'refauth-s7')));

        $seeder = $this->actor('seeder', [
            'entity.taxonomy.tag.create',
            'entity.node.article.create',
            'entity.node.article.publish',
            'entity.node.page.create',
            'entity.node.page.publish',
        ]);

        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'id' => 'tag_shared', 'fields' => ['name' => 'Shared Tag']],
            new ExecutionContext($seeder, 'refauth-seed-tag'),
        ));

        // Seed 5 referencing entities across node.article and node.page (aaa_* sorts before zzz_*).
        $sources = [
            ['article', 'aaa_secret_draft', 'Secret Draft Memo', 'draft'],
            ['article', 'aaa_secret_pub', 'Public Announcement', 'published'],
            ['article', 'bbb_review', 'Under Review Article', 'in_review'],
            ['page', 'zzz_page_draft', 'Internal Page Draft', 'draft'],
            ['page', 'zzz_page_pub', 'Published Page', 'published'],
        ];
        foreach ($sources as $idx => [$bundle, $id, $title, $state]) {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                [
                    'entity_type' => 'node',
                    'bundle' => $bundle,
                    'id' => $id,
                    'fields' => ['title' => $title, 'tag_ref' => 'tag_shared'],
                    'state' => $state,
                ],
                new ExecutionContext($seeder, 'refauth-seed-' . $idx),
            ));
        }

        // 1. Actor with ONLY entity.taxonomy.tag.read sees 0 visible references, 5 redacted, and zero leaked metadata.
        $tagReaderOnly = $this->actor('tag_reader', ['entity.taxonomy.tag.read']);
        $this->policyChecks = [];
        $noneVisible = $this->bus->execute(new OperationRequest(
            'entity.references',
            ['id' => 'tag_shared'],
            new ExecutionContext($tagReaderOnly, 'refauth-1'),
        ));
        self::assertSame('tag_shared', $noneVisible->data['target_id']);
        self::assertSame(0, $noneVisible->data['count']);
        self::assertSame(5, $noneVisible->data['redacted_count']);
        self::assertSame([], $noneVisible->data['references']);

        // Bundle visibility checks are memoized per source bundle (1 target check + 2 checks per source bundle = 5).
        $scopedChecks = $this->entityScopedPolicyChecks();
        self::assertCount(5, $scopedChecks);
        self::assertSame(['entity.taxonomy.tag.read'], $scopedChecks[0]['permissions']);
        self::assertSame(['entity.node.article.read'], $scopedChecks[1]['permissions']);
        self::assertSame('node', $scopedChecks[1]['context']['entity_type'] ?? null);
        self::assertSame('article', $scopedChecks[1]['context']['bundle'] ?? null);
        self::assertSame('refauth-1', $scopedChecks[1]['context']['correlationId'] ?? null);
        self::assertFalse($scopedChecks[1]['context']['dryRun'] ?? null);
        self::assertSame(['id' => 'tag_shared'], $scopedChecks[1]['context']['input'] ?? null);
        self::assertSame(['entity.node.article.read_published'], $scopedChecks[2]['permissions']);
        self::assertSame(['entity.node.page.read'], $scopedChecks[3]['permissions']);
        self::assertSame(['entity.node.page.read_published'], $scopedChecks[4]['permissions']);

        // 2. Actor with entity.taxonomy.tag.read + entity.node.article.read_published sees ONLY published articles.
        $tagAndPubArticleReader = $this->actor('tag_pub_article_reader', [
            'entity.taxonomy.tag.read',
            'entity.node.article.read_published',
        ]);
        $pubOnlyResult = $this->bus->execute(new OperationRequest(
            'entity.references',
            ['id' => 'tag_shared'],
            new ExecutionContext($tagAndPubArticleReader, 'refauth-2'),
        ));
        self::assertSame(1, $pubOnlyResult->data['count']);
        self::assertSame(4, $pubOnlyResult->data['redacted_count']);
        $pubRefs = $pubOnlyResult->data['references'];
        self::assertIsArray($pubRefs);
        self::assertCount(1, $pubRefs);
        self::assertIsArray($pubRefs[0]);
        self::assertSame('aaa_secret_pub', $pubRefs[0]['source_id']);
        self::assertSame('Public Announcement', $pubRefs[0]['source_display_label']);
        self::assertSame('published', $pubRefs[0]['source_state']);

        // 3. Actor with entity.taxonomy.tag.read + entity.node.page.read: filtering runs BEFORE limit!
        // aaa_* articles sort before zzz_* pages, yet limit=1 must return zzz_page_draft (count=2, redacted_count=3).
        $tagAndPageReader = $this->actor('tag_page_reader', [
            'entity.taxonomy.tag.read',
            'entity.node.page.read',
        ]);
        $pageLimited = $this->bus->execute(new OperationRequest(
            'entity.references',
            ['id' => 'tag_shared', 'limit' => 1],
            new ExecutionContext($tagAndPageReader, 'refauth-3a'),
        ));
        self::assertSame(2, $pageLimited->data['count']);
        self::assertSame(3, $pageLimited->data['redacted_count']);
        $pageLimitedRefs = $pageLimited->data['references'];
        self::assertIsArray($pageLimitedRefs);
        self::assertCount(1, $pageLimitedRefs);
        self::assertIsArray($pageLimitedRefs[0]);
        self::assertSame('zzz_page_draft', $pageLimitedRefs[0]['source_id']);

        $pageAll = $this->bus->execute(new OperationRequest(
            'entity.references',
            ['id' => 'tag_shared', 'limit' => 10],
            new ExecutionContext($tagAndPageReader, 'refauth-3b'),
        ));
        self::assertSame(2, $pageAll->data['count']);
        self::assertSame(3, $pageAll->data['redacted_count']);
        $pageAllRefs = $pageAll->data['references'];
        self::assertIsArray($pageAllRefs);
        self::assertCount(2, $pageAllRefs);

        // 4. Fully authorized reader sees all 5 references with redacted_count=0.
        $fullReader = $this->actor('full_reader', [
            'entity.taxonomy.tag.read',
            'entity.node.article.read',
            'entity.node.page.read',
        ]);
        $fullResult = $this->bus->execute(new OperationRequest(
            'entity.references',
            ['id' => 'tag_shared'],
            new ExecutionContext($fullReader, 'refauth-4'),
        ));
        self::assertSame(5, $fullResult->data['count']);
        self::assertSame(0, $fullResult->data['redacted_count']);
        self::assertIsArray($fullResult->data['references']);
        self::assertCount(5, $fullResult->data['references']);

        // 5. EntityDeleteOperation with ONLY entity.taxonomy.tag.delete blocks deletion (referenceCount=5) with ZERO leaked samples.
        $tagDeleterOnly = $this->actor('tag_deleter', ['entity.taxonomy.tag.delete']);
        foreach ([false, true] as $dryRun) {
            try {
                $this->bus->execute(new OperationRequest(
                    'entity.delete',
                    ['id' => 'tag_shared'],
                    new ExecutionContext($tagDeleterOnly, 'refauth-del-none-' . (int) $dryRun, dryRun: $dryRun),
                ));
                self::fail('Expected EntityReferencedException.');
            } catch (EntityReferencedException $e) {
                self::assertSame('tag_shared', $e->targetId);
                self::assertSame(5, $e->referenceCount);
                self::assertSame([], $e->references);
                self::assertSame('Cannot delete entity "tag_shared": still referenced by 5 entity(ies).', $e->getMessage());
            }
        }

        // 6. EntityDeleteOperation with tag.delete + article.read_published shows ONLY published article sample.
        $tagDelPubArticle = $this->actor('tag_del_pub_article', [
            'entity.taxonomy.tag.delete',
            'entity.node.article.read_published',
        ]);
        try {
            $this->bus->execute(new OperationRequest(
                'entity.delete',
                ['id' => 'tag_shared'],
                new ExecutionContext($tagDelPubArticle, 'refauth-del-pub'),
            ));
            self::fail('Expected EntityReferencedException.');
        } catch (EntityReferencedException $e) {
            self::assertSame(5, $e->referenceCount);
            self::assertCount(1, $e->references);
            self::assertSame('aaa_secret_pub', $e->references[0]->sourceId);
            self::assertStringContainsString('Public Announcement', $e->getMessage());
            self::assertStringNotContainsString('Secret Draft Memo', $e->getMessage());
            self::assertStringNotContainsString('Under Review Article', $e->getMessage());
            self::assertStringNotContainsString('Internal Page Draft', $e->getMessage());
            self::assertStringNotContainsString('Published Page', $e->getMessage());
        }

        // 7. EntityDeleteOperation filters BEFORE applying SAMPLE_REFERENCE_LIMIT (10).
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'id' => 'tag_bulk', 'fields' => ['name' => 'Bulk Tag']],
            new ExecutionContext($seeder, 'refauth-bulk-tag'),
        ));
        for ($i = 1; $i <= 12; $i++) {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => sprintf('aaa_bulk_%02d', $i),
                    'fields' => ['title' => sprintf('Secret Bulk %02d', $i), 'tag_ref' => 'tag_bulk'],
                ],
                new ExecutionContext($seeder, 'refauth-bulk-art-' . $i),
            ));
        }
        for ($i = 1; $i <= 11; $i++) {
            $this->bus->execute(new OperationRequest(
                'entity.create',
                [
                    'entity_type' => 'node',
                    'bundle' => 'page',
                    'id' => sprintf('zzz_bulk_%02d', $i),
                    'fields' => ['title' => sprintf('Visible Page %02d', $i), 'tag_ref' => 'tag_bulk'],
                ],
                new ExecutionContext($seeder, 'refauth-bulk-page-' . $i),
            ));
        }

        $tagDelPageReader = $this->actor('tag_del_page_reader', [
            'entity.taxonomy.tag.delete',
            'entity.node.page.read',
        ]);
        try {
            $this->bus->execute(new OperationRequest(
                'entity.delete',
                ['id' => 'tag_bulk'],
                new ExecutionContext($tagDelPageReader, 'refauth-del-bulk'),
            ));
            self::fail('Expected EntityReferencedException for bulk referenced tag.');
        } catch (EntityReferencedException $e) {
            self::assertSame(23, $e->referenceCount);
            self::assertCount(10, $e->references);
            foreach ($e->references as $sample) {
                self::assertSame('page', $sample->sourceBundle);
            }
            self::assertStringNotContainsString('Secret Bulk', $e->getMessage());
            self::assertStringContainsString('Visible Page 01', $e->getMessage());
            self::assertStringNotContainsString('Visible Page 11', $e->getMessage());
        }
    }

    public function testEntityReferencesAndDeleteOperationsScanHighFanInReferencesInBatches(): void
    {
        $schemaAdmin = $this->actor('schema_admin', ['schema.modify']);
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], new ExecutionContext($schemaAdmin, 'highfan-s1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'], new ExecutionContext($schemaAdmin, 'highfan-s2')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'taxonomy', 'name' => 'name', 'type' => 'string'], new ExecutionContext($schemaAdmin, 'highfan-s3')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'field_name' => 'name', 'label' => 'Name', 'required' => true], new ExecutionContext($schemaAdmin, 'highfan-s4')));
        $this->bus->execute(new OperationRequest(
            'field_storage.create',
            [
                'entity_type' => 'node',
                'name' => 'tag_ref',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['tag']],
            ],
            new ExecutionContext($schemaAdmin, 'highfan-s5'),
        ));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'tag_ref', 'label' => 'Tag'], new ExecutionContext($schemaAdmin, 'highfan-s6')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'tag_ref', 'label' => 'Tag'], new ExecutionContext($schemaAdmin, 'highfan-s7')));

        $seeder = $this->actor('seeder', ['entity.taxonomy.tag.create']);
        $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'id' => 'tag_high_fan_in', 'fields' => ['name' => 'Hot Tag']],
            new ExecutionContext($seeder, 'highfan-tag'),
        ));

        $connection = $this->container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);

        $now = '2026-11-23T12:00:00.000000+00:00';
        $redactedTotal = 520;
        $visibleTotal = 530;
        $totalRefs = $redactedTotal + $visibleTotal;

        $connection->transactional(static function () use ($connection, $now, $redactedTotal, $visibleTotal): void {
            for ($i = 1; $i <= $redactedTotal; $i++) {
                $sourceId = sprintf('aaa_secret_%04d', $i);
                $connection->query()->table(EntitySchemaInstaller::ENTITIES_TABLE)->insert([
                    'id' => $sourceId,
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'revision_id' => sprintf('rev_s_%04d', $i),
                    'state' => WorkflowState::Draft->value,
                    'fields' => json_encode(['title' => sprintf('Secret %04d', $i), 'tag_ref' => 'tag_high_fan_in'], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                    'created_by' => 'seeder',
                    'updated_by' => 'seeder',
                ]);
                $connection->query()->table(EntitySchemaInstaller::REFERENCES_TABLE)->insert([
                    'source_id' => $sourceId,
                    'source_entity_type' => 'node',
                    'source_bundle' => 'article',
                    'field_name' => 'tag_ref',
                    'delta' => 0,
                    'target_id' => 'tag_high_fan_in',
                ]);
            }

            for ($i = 1; $i <= $visibleTotal; $i++) {
                $sourceId = sprintf('zzz_page_%04d', $i);
                $connection->query()->table(EntitySchemaInstaller::ENTITIES_TABLE)->insert([
                    'id' => $sourceId,
                    'entity_type' => 'node',
                    'bundle' => 'page',
                    'revision_id' => sprintf('rev_p_%04d', $i),
                    'state' => WorkflowState::Published->value,
                    'fields' => json_encode(['title' => sprintf('Public Page %04d', $i), 'tag_ref' => 'tag_high_fan_in'], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                    'created_by' => 'seeder',
                    'updated_by' => 'seeder',
                ]);
                $connection->query()->table(EntitySchemaInstaller::REFERENCES_TABLE)->insert([
                    'source_id' => $sourceId,
                    'source_entity_type' => 'node',
                    'source_bundle' => 'page',
                    'field_name' => 'tag_ref',
                    'delta' => 0,
                    'target_id' => 'tag_high_fan_in',
                ]);
            }
        });

        // 1. EntityReferencesOperation scans all 3 batches (>1,000 refs) and computes exact visible/redacted counts + limited slice.
        $tagAndPageReader = $this->actor('highfan_reader', [
            'entity.taxonomy.tag.read',
            'entity.node.page.read',
        ]);
        $refsResult = $this->bus->execute(new OperationRequest(
            'entity.references',
            ['id' => 'tag_high_fan_in', 'limit' => 15],
            new ExecutionContext($tagAndPageReader, 'highfan-refs'),
        ));
        self::assertSame($visibleTotal, $refsResult->data['count']);
        self::assertSame($redactedTotal, $refsResult->data['redacted_count']);
        $refs = $refsResult->data['references'];
        self::assertIsArray($refs);
        self::assertCount(15, $refs);
        self::assertIsArray($refs[0]);
        self::assertIsArray($refs[14]);
        self::assertSame('zzz_page_0001', $refs[0]['source_id']);
        self::assertSame('zzz_page_0015', $refs[14]['source_id']);

        // 2. EntityDeleteOperation scans past completely redacted batch 1 (500 rows) into batch 2 and stops once 10 samples are found.
        $tagDelPageReader = $this->actor('highfan_deleter', [
            'entity.taxonomy.tag.delete',
            'entity.node.page.read',
        ]);
        try {
            $this->bus->execute(new OperationRequest(
                'entity.delete',
                ['id' => 'tag_high_fan_in'],
                new ExecutionContext($tagDelPageReader, 'highfan-del'),
            ));
            self::fail('Expected EntityReferencedException for high fan-in tag.');
        } catch (EntityReferencedException $e) {
            self::assertSame($totalRefs, $e->referenceCount);
            self::assertCount(10, $e->references);
            self::assertSame('zzz_page_0001', $e->references[0]->sourceId);
            self::assertSame('zzz_page_0010', $e->references[9]->sourceId);
        }

        // 3. Fallback path for custom EntityReferenceIndexInterface implementations (non-DatabaseEntityRepository).
        $customIndex = new class implements EntityReferenceIndexInterface {
            public function findReferencing(string $targetId, int $limit = 50): array
            {
                return [
                    new EntityReferenceUsage('custom_secret', 'node', 'article', 'Custom Secret', WorkflowState::Draft, 'tag_ref'),
                    new EntityReferenceUsage('custom_page', 'node', 'page', 'Custom Page', WorkflowState::Published, 'tag_ref'),
                ];
            }

            public function countReferencing(string $targetId): int
            {
                return 2;
            }

            public function rebuild(): int
            {
                return 0;
            }
        };

        $repository = $this->container->get(EntityRepositoryInterface::class);
        self::assertInstanceOf(EntityRepositoryInterface::class, $repository);
        $policyEnforcer = $this->container->get(PolicyEnforcerInterface::class);
        self::assertInstanceOf(PolicyEnforcerInterface::class, $policyEnforcer);

        $customRefsOp = new EntityReferencesOperation($repository, $customIndex, $policyEnforcer);
        $customRefsResult = $customRefsOp->execute(
            ['id' => 'tag_high_fan_in', 'limit' => 5],
            new ExecutionContext($tagAndPageReader, 'highfan-custom-refs'),
        );
        self::assertSame(1, $customRefsResult->data['count']);
        self::assertSame(1, $customRefsResult->data['redacted_count']);
        self::assertIsArray($customRefsResult->data['references']);
        self::assertCount(1, $customRefsResult->data['references']);

        $customDeleteOp = new EntityDeleteOperation($repository, $policyEnforcer, $customIndex);
        try {
            $customDeleteOp->execute(
                ['id' => 'tag_high_fan_in'],
                new ExecutionContext($tagDelPageReader, 'highfan-custom-del'),
            );
            self::fail('Expected EntityReferencedException for custom reference index.');
        } catch (EntityReferencedException $e) {
            self::assertSame(2, $e->referenceCount);
            self::assertCount(1, $e->references);
            self::assertSame('custom_page', $e->references[0]->sourceId);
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
