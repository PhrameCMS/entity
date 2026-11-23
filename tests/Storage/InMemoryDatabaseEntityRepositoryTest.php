<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Storage;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Driver\InMemoryConnection;

final class InMemoryDatabaseEntityRepositoryTest extends DatabaseEntityRepositoryTestCase
{
    protected function createConnection(): ConnectionInterface
    {
        return new InMemoryConnection();
    }
}
