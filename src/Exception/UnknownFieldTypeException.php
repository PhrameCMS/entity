<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Exception;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use Throwable;

class UnknownFieldTypeException extends EntityException implements ClientErrorExceptionInterface
{
    public function errorCategory(): DomainErrorCategory
    {
        return DomainErrorCategory::InvalidInput;
    }

    /**
     * @param list<string> $availableTypes
     */
    public static function forType(
        string $type,
        int $code = 0,
        ?Throwable $previous = null,
        array $availableTypes = [],
    ): self {
        $message = sprintf('Field type "%s" is not registered.', $type);

        if ($availableTypes !== []) {
            $sorted = array_values(array_unique($availableTypes));
            sort($sorted, SORT_STRING);
            $message .= sprintf(' Available field types: %s.', implode(', ', $sorted));
        }

        return new self(
            $message,
            $code,
            $previous,
        );
    }
}
