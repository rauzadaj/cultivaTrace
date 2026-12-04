<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\SensorReadingRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class SensorReadingRepositoryTest extends TestCase
{
    private Connection $db;
    private SensorReadingRepository $readings;
    private string $tenantA;
    private string $tenantB;
    private string $farmA;
    private string $farmB;
    private string $roomA;
    private string $roomB;
    private string $sensorA;
    private string $sensorB;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE farm (id BLOB PRIMARY KEY, tenant_id BLOB NOT NULL, organization_id BLOB NOT NULL)');
        $this->db->executeStatement('CREATE TABLE room (id BLOB PRIMARY KEY, tenant_id BLOB NOT NULL, farm_id BLOB NOT NULL)');
        $this->db->executeStatement('CREATE TABLE sensor (id BLOB PRIMARY KEY, tenant_id BLOB NOT NULL, room_id BLOB NOT NULL)');
        $this->db->executeStatement('CREATE TABLE sensor_reading (sensor_id BLOB NOT NULL, tenant_id BLOB NOT NULL, value REAL NOT NULL, recorded_at TEXT NOT NULL)');

        $this->tenantA = (string) Uuid::v4();
        $this->tenantB = (string) Uuid::v4();
        $this->farmA = (string) Uuid::v4();
        $this->farmB = (string) Uuid::v4();
        $this->roomA = (string) Uuid::v4();
        $this->roomB = (string) Uuid::v4();
        $this->sensorA = (string) Uuid::v4();
        $this->sensorB = (string) Uuid::v4();
        foreach ([[$this->farmA, $this->tenantA], [$this->farmB, $this->tenantB]] as [$id, $tenant]) {
            $this->db->executeStatement('INSERT INTO farm (id, tenant_id, organization_id) VALUES (?, ?, ?)', [Uuid::fromString($id)->toBinary(), Uuid::fromString($tenant)->toBinary(), Uuid::fromString($tenant)->toBinary()], [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY]);
        }
        foreach ([[$this->roomA, $this->tenantA, $this->farmA], [$this->roomB, $this->tenantB, $this->farmB]] as [$id, $tenant, $farm]) {
            $this->db->executeStatement('INSERT INTO room (id, tenant_id, farm_id) VALUES (?, ?, ?)', [Uuid::fromString($id)->toBinary(), Uuid::fromString($tenant)->toBinary(), Uuid::fromString($farm)->toBinary()], [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY]);
        }
        foreach ([[$this->sensorA, $this->tenantA, $this->roomA], [$this->sensorB, $this->tenantB, $this->roomB]] as [$id, $tenant, $room]) {
            $this->db->executeStatement('INSERT INTO sensor (id, tenant_id, room_id) VALUES (?, ?, ?)', [Uuid::fromString($id)->toBinary(), Uuid::fromString($tenant)->toBinary(), Uuid::fromString($room)->toBinary()], [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY]);
        }
        $this->readings = new SensorReadingRepository($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testInsertRequiresSensorAndRoomToBelongToTenant(): void
    {
        $this->readings->insert($this->sensorA, $this->tenantA, 21.5);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM sensor_reading'));

        try {
            $this->readings->insert($this->sensorB, $this->tenantA, 99.0);
            self::fail('A foreign sensor UUID must be rejected.');
        } catch (\DomainException) {
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM sensor_reading'));
        }

        $this->db->executeStatement('UPDATE sensor SET room_id = ? WHERE id = ?', [Uuid::fromString($this->roomB)->toBinary(), Uuid::fromString($this->sensorA)->toBinary()], [ParameterType::BINARY, ParameterType::BINARY]);
        $this->expectException(\DomainException::class);
        $this->readings->insert($this->sensorA, $this->tenantA, 22.0);
    }

    public function testQueriesRejectForgedReadingAndInconsistentRoom(): void
    {
        $this->readings->insert($this->sensorA, $this->tenantA, 21.5);
        $this->readings->insert($this->sensorB, $this->tenantB, 22.5);
        $this->db->executeStatement(
            'INSERT INTO sensor_reading (sensor_id, tenant_id, value, recorded_at) VALUES (?, ?, ?, ?)',
            [Uuid::fromString($this->sensorB)->toBinary(), Uuid::fromString($this->tenantA)->toBinary(), 99.0, gmdate('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING],
        );

        self::assertSame(21.5, (float) $this->readings->findLatest($this->sensorA, $this->tenantA)['value']);
        self::assertNull($this->readings->findLatest($this->sensorB, $this->tenantA));
        self::assertCount(1, $this->readings->findHistory($this->sensorA, $this->tenantA));
        self::assertSame([], $this->readings->findHistory($this->sensorB, $this->tenantA));
        self::assertCount(1, $this->readings->findRecentForRoom($this->roomA, $this->tenantA));
        self::assertSame([], $this->readings->findRecentForRoom($this->roomB, $this->tenantA));

        $this->db->executeStatement('UPDATE sensor SET room_id = ? WHERE id = ?', [Uuid::fromString($this->roomB)->toBinary(), Uuid::fromString($this->sensorA)->toBinary()], [ParameterType::BINARY, ParameterType::BINARY]);
        self::assertNull($this->readings->findLatest($this->sensorA, $this->tenantA));
        self::assertSame([], $this->readings->findHistory($this->sensorA, $this->tenantA));
        self::assertSame([], $this->readings->findRecentForRoom($this->roomB, $this->tenantA));
    }

    public function testLegacyTextUuidsRemainReadableWithoutExposingForeignTenant(): void
    {
        $this->db->executeStatement(
            'INSERT INTO sensor_reading (sensor_id, tenant_id, value, recorded_at) VALUES (?, ?, ?, ?)',
            [$this->sensorA, $this->tenantA, 23.0, gmdate('Y-m-d H:i:s')],
        );
        $this->db->executeStatement(
            'INSERT INTO sensor_reading (sensor_id, tenant_id, value, recorded_at) VALUES (?, ?, ?, ?)',
            [$this->sensorB, $this->tenantA, 99.0, gmdate('Y-m-d H:i:s')],
        );

        self::assertSame(23.0, (float) $this->readings->findLatest($this->sensorA, $this->tenantA)['value']);
        self::assertCount(1, $this->readings->findHistory($this->sensorA, $this->tenantA));
        self::assertCount(1, $this->readings->findRecentForRoom($this->roomA, $this->tenantA));
        self::assertNull($this->readings->findLatest($this->sensorB, $this->tenantA));
    }

    public function testFarmTenantMismatchBlocksInsertAndReads(): void
    {
        $this->readings->insert($this->sensorA, $this->tenantA, 21.5);
        $this->db->executeStatement(
            'UPDATE room SET farm_id = ? WHERE id = ?',
            [Uuid::fromString($this->farmB)->toBinary(), Uuid::fromString($this->roomA)->toBinary()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        self::assertNull($this->readings->findLatest($this->sensorA, $this->tenantA));
        self::assertSame([], $this->readings->findHistory($this->sensorA, $this->tenantA));
        self::assertSame([], $this->readings->findRecentForRoom($this->roomA, $this->tenantA));
        $this->expectException(\DomainException::class);
        $this->readings->insert($this->sensorA, $this->tenantA, 22.0);
    }

    public function testFarmOrganizationMismatchBlocksInsertAndReads(): void
    {
        $this->readings->insert($this->sensorA, $this->tenantA, 21.5);
        $this->db->executeStatement(
            'UPDATE farm SET organization_id = ? WHERE id = ?',
            [Uuid::fromString($this->tenantB)->toBinary(), Uuid::fromString($this->farmA)->toBinary()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        self::assertNull($this->readings->findLatest($this->sensorA, $this->tenantA));
        self::assertSame([], $this->readings->findHistory($this->sensorA, $this->tenantA));
        self::assertSame([], $this->readings->findRecentForRoom($this->roomA, $this->tenantA));
        $this->expectException(\DomainException::class);
        $this->readings->insert($this->sensorA, $this->tenantA, 22.0);
    }
}
