<?php

declare(strict_types=1);

namespace App\Tests\PostgreSQL;

use App\Repository\SensorReadingRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class SensorReadingTenantIntegrationTest extends KernelTestCase
{
    private Connection $db;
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
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(getenv('PLANT_EVENT_TEST_DATABASE'), $this->db->fetchOne('SELECT current_database()'));

        $this->tenantA = (string) Uuid::v4();
        $this->tenantB = (string) Uuid::v4();
        $this->farmA = (string) Uuid::v4();
        $this->farmB = (string) Uuid::v4();
        $this->roomA = (string) Uuid::v4();
        $this->roomB = (string) Uuid::v4();
        $this->sensorA = (string) Uuid::v4();
        $this->sensorB = (string) Uuid::v4();

        foreach ([[$this->tenantA, 'A'], [$this->tenantB, 'B']] as [$id, $name]) {
            $this->db->executeStatement(
                'INSERT INTO organization (id, name, country, plan, license_status, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
                [$id, 'Sensor tenant '.$name, 'FR', 'starter', 'active'],
            );
        }
        foreach ([[$this->farmA, $this->tenantA], [$this->farmB, $this->tenantB]] as [$id, $tenant]) {
            $this->db->executeStatement('INSERT INTO farm (id, tenant_id, organization_id, name) VALUES (?, ?, ?, ?)', [$id, $tenant, $tenant, 'Sensor farm']);
        }
        foreach ([[$this->roomA, $this->tenantA, $this->farmA], [$this->roomB, $this->tenantB, $this->farmB]] as [$id, $tenant, $farm]) {
            $this->db->executeStatement('INSERT INTO room (id, tenant_id, farm_id, name, type, capacity_max) VALUES (?, ?, ?, ?, ?, ?)', [$id, $tenant, $farm, 'Sensor room', 'veg', 10]);
        }
        foreach ([[$this->sensorA, $this->tenantA, $this->roomA], [$this->sensorB, $this->tenantB, $this->roomB]] as [$id, $tenant, $room]) {
            $this->db->executeStatement('INSERT INTO sensor (id, tenant_id, room_id, type, device_id, protocol, status) VALUES (?, ?, ?, ?, ?, ?, ?)', [$id, $tenant, $room, 'temperature', 'sensor-'.$id, 'simulated', 'online']);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeStatement('DELETE FROM sensor_reading WHERE sensor_id IN (?, ?)', [$this->sensorA, $this->sensorB]);
            $this->db->executeStatement('DELETE FROM sensor WHERE id IN (?, ?)', [$this->sensorA, $this->sensorB]);
            $this->db->executeStatement('DELETE FROM room WHERE id IN (?, ?)', [$this->roomA, $this->roomB]);
            $this->db->executeStatement('DELETE FROM farm WHERE id IN (?, ?)', [$this->farmA, $this->farmB]);
            $this->db->executeStatement('DELETE FROM organization WHERE id IN (?, ?)', [$this->tenantA, $this->tenantB]);
            $this->db->close();
        }
        parent::tearDown();
    }

    public function testNativeQueriesRequireConsistentTenantAcrossReadingSensorRoomAndFarm(): void
    {
        $readings = new SensorReadingRepository($this->db);
        $readings->insert($this->sensorA, $this->tenantA, 21.5);
        $readings->insert($this->sensorB, $this->tenantB, 22.5);
        $this->db->executeStatement(
            'INSERT INTO sensor_reading (sensor_id, tenant_id, value, recorded_at) VALUES (?, ?, ?, NOW())',
            [$this->sensorB, $this->tenantA, 99.0],
        );

        self::assertSame(21.5, (float) $readings->findLatest($this->sensorA, $this->tenantA)['value']);
        self::assertNull($readings->findLatest($this->sensorB, $this->tenantA));
        self::assertNotEmpty($readings->findHistory($this->sensorA, $this->tenantA));
        self::assertSame([], $readings->findHistory($this->sensorB, $this->tenantA));
        self::assertCount(1, $readings->findRecentForRoom($this->roomA, $this->tenantA));
        self::assertSame([], $readings->findRecentForRoom($this->roomB, $this->tenantA));

        try {
            $readings->insert($this->sensorB, $this->tenantA, 99.0);
            self::fail('A foreign sensor UUID must be rejected.');
        } catch (\DomainException) {
            self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM sensor_reading WHERE sensor_id IN (?, ?)', [$this->sensorA, $this->sensorB]));
        }

        $this->db->executeStatement('UPDATE room SET farm_id = ? WHERE id = ?', [$this->farmB, $this->roomA]);
        self::assertNull($readings->findLatest($this->sensorA, $this->tenantA));
        self::assertSame([], $readings->findHistory($this->sensorA, $this->tenantA));
        self::assertSame([], $readings->findRecentForRoom($this->roomA, $this->tenantA));
        $this->expectException(\DomainException::class);
        $readings->insert($this->sensorA, $this->tenantA, 22.0);
    }

    public function testFarmOrganizationMismatchBlocksReadingAndInsert(): void
    {
        $readings = new SensorReadingRepository($this->db);
        $readings->insert($this->sensorA, $this->tenantA, 21.5);
        $this->db->executeStatement('UPDATE farm SET organization_id = ? WHERE id = ?', [$this->tenantB, $this->farmA]);

        self::assertNull($readings->findLatest($this->sensorA, $this->tenantA));
        self::assertSame([], $readings->findHistory($this->sensorA, $this->tenantA));
        self::assertSame([], $readings->findRecentForRoom($this->roomA, $this->tenantA));
        $this->expectException(\DomainException::class);
        $readings->insert($this->sensorA, $this->tenantA, 22.0);
    }
}
