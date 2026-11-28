<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use PhrameCms\Config\ConfigMutationResult;

final readonly class SchemaApplyResult
{
    /**
     * @param list<string> $created
     * @param list<string> $updated
     * @param list<string> $unchanged
     */
    public function __construct(
        public ConfigMutationResult $mutation,
        public int $entityTypeCount,
        public int $bundleCount,
        public int $fieldStorageCount,
        public int $fieldInstanceCount,
        public array $created,
        public array $updated,
        public array $unchanged,
    ) {}

    public function changed(): bool
    {
        return !$this->mutation->diff->isEmpty();
    }
}
