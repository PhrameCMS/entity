<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Entity\Model\EntityReferenceUsage;
use PhrameCms\Entity\Workflow\WorkflowState;

/**
 * Filters referencing entity usages against source-bundle read and read_published permissions.
 *
 * @internal
 */
final class ReferenceVisibilityFilter
{
    private const string ACCESS_ALL = 'all';
    private const string ACCESS_PUBLISHED_ONLY = 'published_only';
    private const string ACCESS_NONE = 'none';

    /** @var array<string, self::ACCESS_*> */
    private array $accessByBundle = [];

    /**
     * @param array<string, mixed> $input
     */
    public function __construct(
        private readonly PolicyEnforcerInterface $policyEnforcer,
        private readonly ExecutionContext $context,
        private readonly string $operation,
        private readonly array $input,
    ) {}

    /**
     * @param list<EntityReferenceUsage> $usages
     * @param array<string, mixed> $input
     *
     * @return list<EntityReferenceUsage>
     */
    public static function filter(
        array $usages,
        PolicyEnforcerInterface $policyEnforcer,
        ExecutionContext $context,
        string $operation,
        array $input,
    ): array {
        return (new self($policyEnforcer, $context, $operation, $input))->filterBatch($usages);
    }

    /**
     * @param list<EntityReferenceUsage> $usages
     *
     * @return list<EntityReferenceUsage>
     */
    public function filterBatch(array $usages): array
    {
        if ($usages === []) {
            return [];
        }

        $visible = [];

        foreach ($usages as $usage) {
            $bundleKey = $usage->sourceEntityType . '.' . $usage->sourceBundle;
            if (!array_key_exists($bundleKey, $this->accessByBundle)) {
                $this->accessByBundle[$bundleKey] = self::resolveBundleAccess(
                    policyEnforcer: $this->policyEnforcer,
                    context: $this->context,
                    operation: $this->operation,
                    input: $this->input,
                    entityType: $usage->sourceEntityType,
                    bundle: $usage->sourceBundle,
                );
            }

            $access = $this->accessByBundle[$bundleKey];
            if (
                $access === self::ACCESS_ALL
                || ($access === self::ACCESS_PUBLISHED_ONLY && $usage->sourceState === WorkflowState::Published)
            ) {
                $visible[] = $usage;
            }
        }

        return $visible;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return self::ACCESS_*
     */
    private static function resolveBundleAccess(
        PolicyEnforcerInterface $policyEnforcer,
        ExecutionContext $context,
        string $operation,
        array $input,
        string $entityType,
        string $bundle,
    ): string {
        $policyContext = [
            'input' => $input,
            'dryRun' => $context->dryRun,
            'correlationId' => $context->correlationId,
            'entity_type' => $entityType,
            'bundle' => $bundle,
        ];

        $readPermission = sprintf('entity.%s.%s.read', $entityType, $bundle);
        try {
            $policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $operation,
                requiredPermissions: [$readPermission],
                context: $policyContext,
            );

            return self::ACCESS_ALL;
        } catch (AuthorizationException) {
            // Fall through to read_published check.
        }

        $readPublishedPermission = sprintf('entity.%s.%s.read_published', $entityType, $bundle);
        try {
            $policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $operation,
                requiredPermissions: [$readPublishedPermission],
                context: $policyContext,
            );

            return self::ACCESS_PUBLISHED_ONLY;
        } catch (AuthorizationException) {
            return self::ACCESS_NONE;
        }
    }
}
