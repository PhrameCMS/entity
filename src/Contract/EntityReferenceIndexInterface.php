<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Contract;

use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Model\EntityReferenceUsage;

interface EntityReferenceIndexInterface
{
    /**
     * Returns referencing entity usages targeting the given entity ID.
     *
     * @return list<EntityReferenceUsage>
     *
     * @throws EntityException
     */
    public function findReferencing(string $targetId, int $limit = 50): array;

    /**
     * Returns the total number of references targeting the given entity ID.
     *
     * @throws EntityException
     */
    public function countReferencing(string $targetId): int;

    /**
     * Reconstructs the reference index from all persisted rows in the entities table.
     *
     * @return int Total number of reference entries indexed.
     *
     * @throws EntityException
     */
    public function rebuild(): int;
}
