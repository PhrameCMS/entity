<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Exception;

use Throwable;

class SchemaConflictException extends EntityException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly array $details = [],
    ) {
        parent::__construct($message, $code, $previous);
    }
}
