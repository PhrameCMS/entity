<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Internal;

use JsonException;
use PhrameCms\Entity\Exception\EntityException;

/**
 * Computes deterministic SHA-256 digests for normalized unique field values.
 *
 * @internal
 */
final class UniqueValueHasher
{
    /**
     * @throws EntityException
     */
    public static function hash(mixed $normalizedValue): string
    {
        try {
            $canonical = json_encode($normalizedValue, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new EntityException(
                sprintf('Failed to encode unique field value: %s', $e->getMessage()),
                $e->getCode(),
                $e,
            );
        }

        return hash('sha256', $canonical);
    }
}
