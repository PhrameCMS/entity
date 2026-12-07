<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Storage;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Driver\DbalConnection;

final class ExternalDatabaseEntityRepositoryTest extends DbalDatabaseEntityRepositoryTestCase
{
    private ?string $dsn = null;

    /** @var list<ConnectionInterface> */
    private array $openedConnections = [];

    protected function setUp(): void
    {
        $dsn = ExternalDsnTestSupport::resolveDsn();
        if ($dsn === null) {
            self::markTestSkipped(sprintf('%s is not set.', ExternalDsnTestSupport::ENV_VAR));
        }

        $driverName = ExternalDsnTestSupport::expectedDriverName($dsn);
        ExternalDsnTestSupport::assertRequiredExtensionLoaded($driverName);
        ExternalDsnTestSupport::resetDatabase($dsn);

        $this->dsn = $dsn;
        $this->openedConnections = [];

        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach ($this->openedConnections as $connection) {
            while ($connection->inTransaction()) {
                $connection->rollback();
            }
        }
        $this->openedConnections = [];

        if ($this->dsn !== null) {
            ExternalDsnTestSupport::resetDatabase($this->dsn);
        }

        parent::tearDown();
    }

    protected function createConnection(): ConnectionInterface
    {
        assert($this->dsn !== null);

        $connection = DbalConnection::fromDsn($this->dsn);
        $this->openedConnections[] = $connection;

        return $connection;
    }
}
