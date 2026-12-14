<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Exception;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use PhrameCms\Entity\Model\EntityReferenceUsage;
use Throwable;

class EntityReferencedException extends EntityException implements ClientErrorExceptionInterface
{
    /**
     * @param list<EntityReferenceUsage> $references
     */
    public function __construct(
        public readonly string $targetId,
        public readonly int $referenceCount,
        public readonly array $references = [],
        ?string $message = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $message ?? self::buildDefaultMessage($targetId, $referenceCount, $references),
            $code,
            $previous,
        );
    }

    public function errorCategory(): DomainErrorCategory
    {
        return DomainErrorCategory::Conflict;
    }

    /**
     * @param list<EntityReferenceUsage> $references
     */
    public static function forTarget(
        string $targetId,
        int $referenceCount,
        array $references = [],
        int $code = 0,
        ?Throwable $previous = null,
    ): self {
        return new self(
            targetId: $targetId,
            referenceCount: $referenceCount,
            references: $references,
            code: $code,
            previous: $previous,
        );
    }

    /**
     * @param list<EntityReferenceUsage> $references
     */
    private static function buildDefaultMessage(string $targetId, int $referenceCount, array $references): string
    {
        $base = sprintf(
            'Cannot delete entity "%s": still referenced by %d entity(ies).',
            $targetId,
            $referenceCount,
        );

        if ($references === []) {
            return $base;
        }

        $samples = [];
        foreach ($references as $usage) {
            $samples[] = sprintf(
                '%s (%s via %s)',
                $usage->sourceDisplayLabel,
                $usage->sourceId,
                $usage->fieldName,
            );
        }

        return sprintf('%s Referenced by: %s.', $base, implode(', ', $samples));
    }
}
