<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Contract;

use PhrameCms\Entity\Exception\EntityException;

interface EntityFieldIndexInterface
{
    /**
     * Rebuilds the materialized field index from persisted rows in the entities table.
     *
     * Optionally scopes the rebuild to a single entity type and/or field name.
     *
     * @return int Total number of field index entries written.
     *
     * @throws EntityException
     */
    public function rebuild(?string $entityType = null, ?string $fieldName = null): int;
}
