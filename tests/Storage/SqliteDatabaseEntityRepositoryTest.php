<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Storage;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Driver\DbalConnection;

final class SqliteDatabaseEntityRepositoryTest extends DbalDatabaseEntityRepositoryTestCase
{
    protected function createConnection(): ConnectionInterface
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        return DbalConnection::fromDsn('sqlite::memory:');
    }
}
