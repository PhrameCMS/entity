<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Exception;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use Throwable;

class EntityNotFoundException extends EntityException implements ClientErrorExceptionInterface
{
    public function errorCategory(): DomainErrorCategory
    {
        return DomainErrorCategory::NotFound;
    }

    public static function forId(string $id, ?string $entityType = null, int $code = 0, ?Throwable $previous = null): self
    {
        if ($entityType !== null && $entityType !== '') {
            return new self(
                sprintf('Entity "%s" of type "%s" was not found.', $id, $entityType),
                $code,
                $previous,
            );
        }

        return new self(
            sprintf('Entity "%s" was not found.', $id),
            $code,
            $previous,
        );
    }
}
