<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Exception;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use Throwable;

class SchemaConflictException extends EntityException implements ClientErrorExceptionInterface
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

    public function errorCategory(): DomainErrorCategory
    {
        return DomainErrorCategory::Conflict;
    }
}
