<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Support;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use Psr\Container\ContainerInterface;

/**
 * Test-only module that explicitly binds AllowAllPolicyEnforcer for standalone
 * entity tests running without phramecms/user (required since phramecms/core v0.2.0).
 */
final readonly class AllowAllPolicyTestModule implements ModuleInterface
{
    public function name(): string
    {
        return 'test.allow_all_policy';
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(AllowAllPolicyEnforcer::class, AllowAllPolicyEnforcer::class);
        $builder->alias(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);
    }

    public function boot(ContainerInterface $container): void {}
}
