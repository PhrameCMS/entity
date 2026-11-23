<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema;

use PhrameCms\Entity\Exception\EntityException;

final class MachineNameValidator
{
    private const string PATTERN = '/\A[a-z][a-z0-9_]*\z/';

    public static function isValid(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }

    /**
     * @throws EntityException
     */
    public static function assertValid(string $name, string $kind = 'machine name'): void
    {
        if (!self::isValid($name)) {
            throw new EntityException(sprintf(
                'Invalid %s "%s". Machine names must match ^[a-z][a-z0-9_]*$.',
                $kind,
                $name,
            ));
        }
    }
}
