<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * SensorReadingRepository — native DBAL queries on TimescaleDB.
 *
 * The sensor_reading table is a TimescaleDB hypertable.
 * Doctrine ORM is NOT used here for performance reasons.
 *
 * Table schema (created via manual migration):
 *   CREATE TABLE sensor_reading (
 *     sensor_id   UUID        NOT NULL,
 *     tenant_id   UUID        NOT NULL,
 *     value       FLOAT       NOT NULL,
 *     recorded_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
 *   );
 *   SELECT create_hypertable('sensor_reading', 'recorded_at');
 *   CREATE INDEX ON sensor_reading (sensor_id, recorded_at DESC);
 *
 * If TimescaleDB is unavailable, the table works as a standard
 * PostgreSQL table (less performant beyond 90 days).
 */
class SensorReadingRepository
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * Inserts a new sensor reading.
     */
    public function insert(string $sensorId, string $tenantId, float $value): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        // SQLite stores dates as plain TEXT — no offset understood in comparisons.
        // PostgreSQL TIMESTAMPTZ requires the offset so the session timezone is not
        // applied: without it, a PHP runtime in Europe/Paris would store an instant
        // 1–2 hours off from the true UTC value.
        $isSQLite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        $recordedAt = $isSQLite
            ? $now->format('Y-m-d H:i:s')
            : $now->format('Y-m-d H:i:sP');

        $inserted = $this->connection->executeStatement(
            'INSERT INTO sensor_reading (sensor_id, tenant_id, value, recorded_at)
             SELECT s.id, s.tenant_id, :value, :recordedAt
             FROM sensor s
             INNER JOIN room r ON '.$this->uuidEquals('r.id', 's.room_id').' AND '.$this->uuidEquals('r.tenant_id', 's.tenant_id').'
             INNER JOIN farm f ON '.$this->uuidEquals('f.id', 'r.farm_id').' AND '.$this->uuidEquals('f.tenant_id', 'r.tenant_id').' AND '.$this->uuidEquals('f.organization_id', 'f.tenant_id').'
             WHERE '.$this->uuidPredicate('s.id', 'sensorId').' AND '.$this->uuidPredicate('s.tenant_id', 'tenantId'),
            [
                'sensorId'   => $this->uuidParameter($sensorId),
                'tenantId'   => $this->uuidParameter($tenantId),
                'value'      => $value,
                'recordedAt' => $recordedAt,
            ]
        );

        if ($inserted !== 1) {
            throw new \DomainException('Sensor, room and farm must belong to the requested tenant.');
        }
    }

    /**
     * Latest reading for a sensor.
     *
     * @return array<string, mixed>|null
     */
    public function findLatest(string $sensorId, string $tenantId): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT value, recorded_at
             FROM sensor_reading sr
             '.$this->readingJoins().'
             WHERE '.$this->uuidPredicate('sr.sensor_id', 'sensorId').'
               AND '.$this->uuidPredicate('sr.tenant_id', 'tenantId').'
             ORDER BY sr.recorded_at DESC
             LIMIT 1',
            ['sensorId' => $this->uuidParameter($sensorId), 'tenantId' => $this->uuidParameter($tenantId)]
        ) ?: null;
    }

    /**
     * Aggregated history for the given period.
     * Uses TimescaleDB time_bucket if available.
     *
     * @return array<array{bucket: string, avg_value: float, min_value: float, max_value: float}>
     */
    public function findHistory(string $sensorId, string $tenantId, string $period = '30d'): array
    {
        [$days, $bucket] = match ($period) {
            '7d'   => [7,   '1 hour'],
            '30d'  => [30,  '3 hours'],
            '90d'  => [90,  '12 hours'],
            '365d' => [365, '1 day'],
            default => [30, '3 hours'],
        };
        $isSQLite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        $sinceUtc = new \DateTimeImmutable(sprintf('-%d days', $days), new \DateTimeZone('UTC'));
        $since = $isSQLite ? $sinceUtc->format('Y-m-d H:i:s') : $sinceUtc->format('Y-m-d H:i:sP');
        $sensorPredicate = $this->uuidPredicate('sr.sensor_id', 'sensorId');
        $tenantPredicate = $this->uuidPredicate('sr.tenant_id', 'tenantId');

        if ($isSQLite) {
            return $this->connection->fetchAllAssociative(
                "SELECT
                    strftime('%Y-%m-%d %H:00:00', recorded_at) AS bucket,
                    AVG(value) AS avg_value,
                    MIN(value) AS min_value,
                    MAX(value) AS max_value
                 FROM sensor_reading sr
                 {$this->readingJoins()}
                 WHERE {$sensorPredicate}
                   AND {$tenantPredicate}
                   AND sr.recorded_at > :since
                 GROUP BY strftime('%Y-%m-%d %H:00:00', sr.recorded_at)
                 ORDER BY bucket ASC",
                [
                    'sensorId' => $this->uuidParameter($sensorId),
                    'tenantId' => $this->uuidParameter($tenantId),
                    'since'    => $since,
                ]
            );
        }

        // Try TimescaleDB time_bucket, fall back to date_trunc
        try {
            return $this->connection->fetchAllAssociative(
                "SELECT
                    time_bucket(:bucket, recorded_at) AS bucket,
                    AVG(value)  AS avg_value,
                    MIN(value)  AS min_value,
                    MAX(value)  AS max_value
                 FROM sensor_reading sr
                 {$this->readingJoins()}
                 WHERE {$sensorPredicate}
                   AND {$tenantPredicate}
                   AND sr.recorded_at > :since
                 GROUP BY bucket
                 ORDER BY bucket ASC",
                [
                    'bucket'   => $bucket,
                    'sensorId' => $this->uuidParameter($sensorId),
                    'tenantId' => $this->uuidParameter($tenantId),
                    'since'    => $since,
                ]
            );
        } catch (\Exception) {
            // Standard PostgreSQL fallback when TimescaleDB is unavailable
            return $this->connection->fetchAllAssociative(
                "SELECT
                    date_trunc('hour', recorded_at) AS bucket,
                    AVG(value) AS avg_value,
                    MIN(value) AS min_value,
                    MAX(value) AS max_value
                 FROM sensor_reading sr
                 {$this->readingJoins()}
                 WHERE {$sensorPredicate}
                   AND {$tenantPredicate}
                   AND sr.recorded_at > :since
                 GROUP BY bucket
                 ORDER BY bucket ASC",
                [
                    'sensorId' => $this->uuidParameter($sensorId),
                    'tenantId' => $this->uuidParameter($tenantId),
                    'since'    => $since,
                ]
            );
        }
    }

    /**
     * All readings for a room over the last X minutes.
     * Used by the real-time dashboard.
     *
     * @return array<array{sensor_id: string, value: float, recorded_at: string}>
     */
    public function findRecentForRoom(string $roomId, string $tenantId, int $minutes = 5): array
    {
        $sinceUtc = new \DateTimeImmutable(sprintf('-%d minutes', $minutes), new \DateTimeZone('UTC'));
        $since = $this->connection->getDatabasePlatform() instanceof SQLitePlatform
            ? $sinceUtc->format('Y-m-d H:i:s')
            : $sinceUtc->format('Y-m-d H:i:sP');

        return $this->connection->fetchAllAssociative(
            'SELECT sr.sensor_id, sr.value, sr.recorded_at
             FROM sensor_reading sr
             '.$this->readingJoins().'
             WHERE '.$this->uuidPredicate('s.room_id', 'roomId').'
               AND '.$this->uuidPredicate('sr.tenant_id', 'tenantId').'
               AND sr.recorded_at > :since
             ORDER BY sr.recorded_at DESC',
            [
                'roomId'   => $this->uuidParameter($roomId),
                'tenantId' => $this->uuidParameter($tenantId),
                'since'    => $since,
            ]
        );
    }

    private function uuidPredicate(string $column, string $parameter): string
    {
        return $this->uuidSqlValue($column).' = :'.$parameter;
    }

    private function uuidEquals(string $left, string $right): string
    {
        return $this->uuidSqlValue($left).' = '.$this->uuidSqlValue($right);
    }

    private function uuidSqlValue(string $column): string
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform
            ? sprintf("LOWER(REPLACE(CASE WHEN LENGTH(HEX(%1\$s)) = 32 THEN HEX(%1\$s) ELSE %1\$s END, '-', ''))", $column)
            : $column;
    }

    private function readingJoins(): string
    {
        return 'INNER JOIN sensor s ON '.$this->uuidEquals('s.id', 'sr.sensor_id').' AND '.$this->uuidEquals('s.tenant_id', 'sr.tenant_id').'
                INNER JOIN room r ON '.$this->uuidEquals('r.id', 's.room_id').' AND '.$this->uuidEquals('r.tenant_id', 's.tenant_id').'
                INNER JOIN farm f ON '.$this->uuidEquals('f.id', 'r.farm_id').' AND '.$this->uuidEquals('f.tenant_id', 'r.tenant_id').' AND '.$this->uuidEquals('f.organization_id', 'f.tenant_id');
    }

    private function uuidParameter(string $id): string
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform
            ? str_replace('-', '', strtolower($id))
            : $id;
    }
}
