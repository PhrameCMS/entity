<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Exception;

use Throwable;

class UnknownFieldTypeException extends EntityException
{
    public static function forType(string $type, int $code = 0, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('Field type "%s" is not registered.', $type),
            $code,
            $previous,
        );
    }
}
