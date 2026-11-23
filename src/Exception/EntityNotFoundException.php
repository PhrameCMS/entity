<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Exception;

use Throwable;

class EntityNotFoundException extends EntityException
{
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
