<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Storage;

final readonly class SqlEntityQueryPlan
{
    /**
     * @param list<mixed> $countParams
     * @param list<mixed> $selectParams
     */
    public function __construct(
        public string $countSql,
        public array $countParams,
        public string $selectSql,
        public array $selectParams,
    ) {}
}
