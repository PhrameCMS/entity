<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Url;

use Closure;
use DateTimeImmutable;
use Generator;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\EntityUrlProviderInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Url\EntityUrlResolver;
use PhrameCms\Entity\Workflow\WorkflowState;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use stdClass;

final class EntityUrlResolverTest extends TestCase
{
    public function testServiceTagConstantMatchesContract(): void
    {
        self::assertSame('phrame.entity_url_provider', EntityUrlProviderInterface::SERVICE_TAG);
    }

    public function testEmptyProvidersReturnsNull(): void
    {
        $resolver = new EntityUrlResolver();

        self::assertNull($resolver->resolve('node', 'article', 'ent_1', ['slug' => 'hello'], 'published'));

        $explicitEmpty = new EntityUrlResolver([]);
        self::assertNull($explicitEmpty->resolve('node', 'article', 'ent_1', ['slug' => 'hello'], 'published'));
    }

    public function testFirstNonEmptyProviderWinsAndShortCircuits(): void
    {
        $secondCalled = false;

        $first = $this->createProvider(
            static fn(string $entityType, string $bundle, string $id, array $fields, string $state): string => '/articles/first',
        );
        $second = $this->createProvider(
            static function () use (&$secondCalled): string {
                $secondCalled = true;

                return '/articles/second';
            },
        );

        $resolver = new EntityUrlResolver([$first, $second]);

        self::assertSame(
            '/articles/first',
            $resolver->resolve('node', 'article', 'ent_1', ['slug' => 'first'], 'published'),
        );
        self::assertFalse($secondCalled);
    }

    public function testSkipsNullEmptyAndWhitespaceOnlyStringsAndTrimsResolvedUrl(): void
    {
        $nullProvider = $this->createProvider(static fn(): ?string => null);
        $emptyProvider = $this->createProvider(static fn(): string => '');
        $whitespaceProvider = $this->createProvider(static fn(): string => "   \t\n  ");
        $matchingProvider = $this->createProvider(static fn(): string => "  /articles/hello-world \n");
        $fallbackProvider = $this->createProvider(static fn(): string => '/articles/fallback');

        $resolver = new EntityUrlResolver([
            $nullProvider,
            $emptyProvider,
            $whitespaceProvider,
            $matchingProvider,
            $fallbackProvider,
        ]);

        self::assertSame(
            '/articles/hello-world',
            $resolver->resolve('node', 'article', 'ent_1', ['slug' => 'hello-world'], 'published'),
        );
    }

    public function testReturnsNullWhenAllProvidersReturnNullOrWhitespace(): void
    {
        $resolver = new EntityUrlResolver([
            $this->createProvider(static fn(): ?string => null),
            $this->createProvider(static fn(): string => ''),
            $this->createProvider(static fn(): string => " \t\r\n "),
        ]);

        self::assertNull($resolver->resolve('node', 'article', 'ent_1', [], 'draft'));
    }

    public function testIterableGeneratorProvidersCanBeResolvedRepeatedly(): void
    {
        $generatorFactory = function (): Generator {
            yield $this->createProvider(
                static fn(string $entityType, string $bundle, string $id, array $fields): ?string => isset($fields['slug']) && is_string($fields['slug'])
                    ? '/' . $bundle . '/' . $fields['slug']
                    : null,
            );
        };

        $resolver = new EntityUrlResolver($generatorFactory());

        self::assertSame(
            '/article/first',
            $resolver->resolve('node', 'article', 'ent_1', ['slug' => 'first'], 'published'),
        );
        self::assertSame(
            '/article/second',
            $resolver->resolve('node', 'article', 'ent_2', ['slug' => 'second'], 'published'),
        );
    }

    public function testResolveForRecordPassesAllEntityRecordPropertiesAccurately(): void
    {
        $captured = null;
        $provider = $this->createProvider(
            static function (string $entityType, string $bundle, string $id, array $fields, string $state) use (&$captured): string {
                $captured = [
                    'entityType' => $entityType,
                    'bundle' => $bundle,
                    'id' => $id,
                    'fields' => $fields,
                    'state' => $state,
                ];

                $slug = is_string($fields['slug'] ?? null) ? $fields['slug'] : $id;

                return '/' . $entityType . '/' . $bundle . '/' . $slug;
            },
        );

        $now = new DateTimeImmutable('2026-12-08T12:00:00+00:00');
        $record = new EntityRecord(
            id: 'ent_42',
            entityType: 'content',
            bundle: 'blog_post',
            revisionId: 'rev_7',
            state: WorkflowState::InReview,
            fields: ['slug' => 'hello-phrame', 'title' => 'Hello Phrame'],
            createdAt: $now,
            updatedAt: $now,
            createdBy: 'usr_1',
            updatedBy: 'usr_2',
        );

        $resolver = new EntityUrlResolver([$provider]);

        self::assertSame('/content/blog_post/hello-phrame', $resolver->resolveForRecord($record));
        self::assertSame([
            'entityType' => 'content',
            'bundle' => 'blog_post',
            'id' => 'ent_42',
            'fields' => ['slug' => 'hello-phrame', 'title' => 'Hello Phrame'],
            'state' => 'in_review',
        ], $captured);

        $emptyResolver = new EntityUrlResolver();
        self::assertNull($emptyResolver->resolveForRecord($record));
    }

    public function testEntityModuleRegistersSingletonAndDiscoversTaggedProvidersInPriorityOrder(): void
    {
        $lowPriorityProvider = $this->createProvider(
            static fn(string $entityType, string $bundle, string $id): string => '/low/' . $id,
        );
        $highPriorityNullProvider = $this->createProvider(
            static fn(string $entityType, string $bundle): ?string => $bundle === 'landing' ? '/landing-override' : null,
        );
        $highPriorityProvider = $this->createProvider(
            static fn(string $entityType, string $bundle, string $id): string => '/high/' . $bundle . '/' . $id,
        );

        $themeModule = new class ($lowPriorityProvider, $highPriorityNullProvider, $highPriorityProvider) implements ModuleInterface {
            public function __construct(
                private EntityUrlProviderInterface $low,
                private EntityUrlProviderInterface $highNull,
                private EntityUrlProviderInterface $high,
            ) {}

            public function name(): string
            {
                return 'test.url_providers';
            }

            public function dependencies(): array
            {
                return [EntityModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                // Registered first with lower priority (0)
                $builder->singleton(
                    'test.url_provider.low',
                    fn(): EntityUrlProviderInterface => $this->low,
                    [EntityUrlProviderInterface::SERVICE_TAG],
                );

                // Registered second with highest priority (200) — returns null for non-landing bundles
                $builder->singleton(
                    'test.url_provider.high_null',
                    fn(): EntityUrlProviderInterface => $this->highNull,
                );
                $builder->tag('test.url_provider.high_null', EntityUrlProviderInterface::SERVICE_TAG, priority: 200);

                // Registered third with medium-high priority (100) — must beat low priority (0)
                $builder->singleton(
                    'test.url_provider.high',
                    fn(): EntityUrlProviderInterface => $this->high,
                );
                $builder->tag('test.url_provider.high', EntityUrlProviderInterface::SERVICE_TAG, priority: 100);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            $themeModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $resolverA = $container->get(EntityUrlResolver::class);
        $resolverB = $container->get(EntityUrlResolver::class);

        self::assertInstanceOf(EntityUrlResolver::class, $resolverA);
        self::assertSame($resolverA, $resolverB);

        // Priority 200 wins for landing bundle
        self::assertSame(
            '/landing-override',
            $resolverA->resolve('node', 'landing', 'ent_1', [], 'published'),
        );

        // Priority 200 returns null -> falls through to priority 100 (beats priority 0)
        self::assertSame(
            '/high/article/ent_2',
            $resolverA->resolve('node', 'article', 'ent_2', [], 'published'),
        );
    }

    public function testEntityModuleThrowsEntityExceptionForInvalidTaggedProvider(): void
    {
        $brokenModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.broken_url_provider';
            }

            public function dependencies(): array
            {
                return [EntityModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.invalid_url_provider',
                    static fn(): stdClass => new stdClass(),
                    [EntityUrlProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            $brokenModule,
        ]);
        $kernel->boot();

        try {
            $kernel->container()->get(EntityUrlResolver::class);
            self::fail('Expected ContainerException wrapping EntityException.');
        } catch (ContainerException $exception) {
            $previous = $exception->getPrevious();
            self::assertInstanceOf(EntityException::class, $previous);
            self::assertStringContainsString(EntityUrlProviderInterface::SERVICE_TAG, $previous->getMessage());
            self::assertStringContainsString(EntityUrlProviderInterface::class, $previous->getMessage());
            self::assertStringContainsString('stdClass', $previous->getMessage());
        }
    }

    public function testEntityModuleFactoryHandlesPlainPsr11ContainerWithoutTags(): void
    {
        $capturedFactory = null;
        $builder = new class ($capturedFactory) implements ContainerBuilderInterface {
            /** @var Closure(ContainerInterface): mixed|null */
            private ?Closure $factoryRef;

            /**
             * @param Closure(ContainerInterface): mixed|null $factoryRef
             */
            public function __construct(?Closure &$factoryRef)
            {
                $this->factoryRef = &$factoryRef;
            }

            public function singleton(string $id, callable|string $factory, array $tags = [], int $priority = 0): void
            {
                if ($id === EntityUrlResolver::class && is_callable($factory)) {
                    $this->factoryRef = Closure::fromCallable($factory);
                }
            }

            public function factory(string $id, callable|string $factory, array $tags = [], int $priority = 0): void {}

            public function alias(string $alias, string $target, int $priority = 0): void {}

            public function tag(string $id, string $tag, int $priority = 0): void {}

            public function untag(string $id, string $tag): void {}

            public function autowire(string $class, array $tags = [], bool $shared = true, int $priority = 0): void {}

            public function decorate(string $id, callable $decorator, int $priority = 0): void {}

            public function has(string $id): bool
            {
                return false;
            }
        };

        (new EntityModule())->register($builder);
        self::assertInstanceOf(Closure::class, $capturedFactory);

        $plainContainer = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new RuntimeException('Unexpected service lookup: ' . $id);
            }

            public function has(string $id): bool
            {
                return false;
            }
        };

        $resolver = $capturedFactory($plainContainer);
        self::assertInstanceOf(EntityUrlResolver::class, $resolver);
        self::assertNull($resolver->resolve('node', 'article', 'ent_1', [], 'published'));
    }

    /**
     * @param Closure(string, string, string, array<string, mixed>, string): ?string $callback
     */
    private function createProvider(Closure $callback): EntityUrlProviderInterface
    {
        return new class ($callback) implements EntityUrlProviderInterface {
            /**
             * @param Closure(string, string, string, array<string, mixed>, string): ?string $callback
             */
            public function __construct(private Closure $callback) {}

            public function resolveUrl(
                string $entityType,
                string $bundle,
                string $id,
                array $fields,
                string $state,
            ): ?string {
                return ($this->callback)($entityType, $bundle, $id, $fields, $state);
            }
        };
    }
}
