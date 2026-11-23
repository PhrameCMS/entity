<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Contract;

use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;

interface BundleSchemaCompilerInterface
{
    /**
     * @return array<string, mixed>
     *
     * @throws EntityException|EntityNotFoundException|UnknownFieldTypeException
     */
    public function compile(string $entityType, string $bundle): array;

    /**
     * @return array<string, array<string, array<string, mixed>>>
     *
     * @throws EntityException|UnknownFieldTypeException
     */
    public function compileAll(): array;
}
