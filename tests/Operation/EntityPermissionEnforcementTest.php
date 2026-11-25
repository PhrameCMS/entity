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
