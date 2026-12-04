<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';

// Never use DATABASE_URL as an administrative connection.
$adminUrl = getenv('POSTGRES_TEST_ADMIN_URL');
if (!$adminUrl) {
    fwrite(STDERR, "Set POSTGRES_TEST_ADMIN_URL to a disposable PostgreSQL 16 server.\n");
    exit(2);
}
$urlParts = parse_url($adminUrl);
if ($urlParts === false || !isset($urlParts['host']) || ($urlParts['path'] ?? '') !== '/postgres') {
    throw new RuntimeException('POSTGRES_TEST_ADMIN_URL must specify a host and /postgres administrative database.');
}
$parser = new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']);
$admin = DriverManager::getConnection($parser->parse($adminUrl));
$version = (int) $admin->fetchOne('SHOW server_version_num');
if ($version < 160000 || $version >= 170000) {
    throw new RuntimeException('This suite requires real PostgreSQL 16; got '.$version);
}

$created = [];
$createDatabase = static function () use ($admin, $adminUrl, $urlParts, &$created): array {
    $base = 'cultivatrace_it_'.bin2hex(random_bytes(8));
    $name = $base.'_test'; // config/packages/test/doctrine.yaml adds this suffix.
    $query = [];
    parse_str($urlParts['query'] ?? '', $query);
    $query['serverVersion'] = '16';
    $query['charset'] = 'utf8';
    $adminBaseUrl = explode('?', $adminUrl, 2)[0];
    $replace = static function (string $database) use ($adminBaseUrl, $query, $urlParts): string {
        $baseUrl = preg_replace('~/postgres$~', '/'.$database, $adminBaseUrl);
        if ($baseUrl === null || $baseUrl === $adminBaseUrl) {
            throw new RuntimeException('Could not derive disposable database URL.');
        }
        $url = $baseUrl.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $derived = parse_url($url);
        $derivedQuery = [];
        parse_str($derived['query'] ?? '', $derivedQuery);
        foreach (['scheme', 'host', 'port', 'user', 'pass'] as $part) {
            if (($derived[$part] ?? null) !== ($urlParts[$part] ?? null)) {
                throw new RuntimeException('Disposable database URL changed connection identity.');
            }
        }
        if ($derivedQuery !== $query) {
            throw new RuntimeException('Disposable database URL lost connection parameters.');
        }
        return $url;
    };
    $testUrl = $replace($base);
    $directUrl = $replace($name);
    if ($testUrl === $adminUrl || $directUrl === $adminUrl) {
        throw new RuntimeException('Could not derive disposable database URLs.');
    }
    $admin->executeStatement('CREATE DATABASE '.$admin->quoteIdentifier($name));
    $created[] = $name;
    echo "Created $name\n";
    return [$directUrl, [
        'APP_ENV' => 'test', 'APP_DEBUG' => '1', 'DATABASE_URL' => $testUrl,
        'PLANT_EVENT_TEST_DATABASE' => $name,
    ]];
};
$run = static function (array $command, array $env, bool $failureExpected = false, ?string $expectedError = null): void {
    $process = new Process($command, dirname(__DIR__), $env, timeout: 180);
    $status = $process->run(static function (string $type, string $output): void { echo $output; });
    if (($status === 0) === $failureExpected) {
        throw new RuntimeException(sprintf('Unexpected exit status %d: %s', $status, implode(' ', $command)));
    }
    if ($expectedError !== null && !str_contains($process->getOutput().$process->getErrorOutput(), $expectedError)) {
        throw new RuntimeException(sprintf('Migration failed without expected reason: %s', $expectedError));
    }
};
$migrate = static function (array $env, string $target = 'latest', ?string $expectedError = null) use ($run): void {
    $run([PHP_BINARY, 'bin/console', 'doctrine:migrations:migrate', $target, '--no-interaction', '--env=test'], $env, $expectedError !== null, $expectedError);
};
$check = static function (mixed $actual, mixed $expected, string $label): void {
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf('%s: expected %s, got %s', $label, var_export($expected, true), var_export($actual, true)));
    }
};
$nullable = static fn (Connection $db, string $table): string => (string) $db->fetchOne(
    'SELECT is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
    [$table, 'tenant_id'],
);
$seed = static function (Connection $db, bool $ambiguous): void {
    $db->executeStatement("INSERT INTO organization (id, name, country, plan, license_status, created_at) VALUES ('11111111-1111-4111-8111-111111111111', 'Upgrade fixture', 'FR', 'starter', 'active', NOW())");
    if ($ambiguous) {
        $db->executeStatement("INSERT INTO organization (id, name, country, plan, license_status, created_at) VALUES ('22222222-2222-4222-8222-222222222222', 'Second tenant', 'DE', 'starter', 'active', NOW())");
    } else {
        $db->executeStatement("INSERT INTO \"user\" (email, roles, password, organization_id, role) VALUES ('migration-fixture@example.test', '[\"ROLE_OPERATOR\"]', 'test-hash', '11111111-1111-4111-8111-111111111111', 'ROLE_OPERATOR')");
    }
    $db->executeStatement("INSERT INTO genetic (id, code, name, metadata) VALUES ('01AAAAAAAAAAAAAAAAAAAAAAAA', 'upgrade-genetic', 'Upgrade genetic', '{}')");
    $db->executeStatement("INSERT INTO crop (id, genetic_id, batch_code, display_name, current_stage, seeded_at) VALUES ('01BBBBBBBBBBBBBBBBBBBBBBBB', '01AAAAAAAAAAAAAAAAAAAAAAAA', 'upgrade-crop', 'Upgrade crop', 'seedling', NOW())");
    $db->executeStatement("INSERT INTO journal_entry (id, crop_id, type, occurred_at, metadata) VALUES ('01CCCCCCCCCCCCCCCCCCCCCCCC', '01BBBBBBBBBBBBBBBBBBBBBBBB', 'observation', NOW(), '{}')");
};
$assertJournalAppendOnly = static function (Connection $db): void {
    foreach ([
        "UPDATE journal_entry SET notes = 'mutated' WHERE id = '01CCCCCCCCCCCCCCCCCCCCCCCC'",
        "DELETE FROM journal_entry WHERE id = '01CCCCCCCCCCCCCCCCCCCCCCCC'",
    ] as $sql) {
        try {
            $db->executeStatement($sql);
            throw new RuntimeException('Journal append-only trigger allowed mutation.');
        } catch (DbalException $e) {
            if (!str_contains($e->getMessage(), 'append-only')) {
                throw $e;
            }
        }
    }
};
$assertNoNullTenants = static function (Connection $db) use ($check): void {
    $tables = $db->fetchFirstColumn("SELECT table_name FROM information_schema.columns WHERE table_schema = current_schema() AND column_name = 'tenant_id' ORDER BY table_name");
    if ($tables === []) {
        throw new RuntimeException('No tenant-scoped tables found.');
    }
    foreach ($tables as $table) {
        $quotedTable = $db->quoteIdentifier((string) $table);
        $check((int) $db->fetchOne('SELECT COUNT(*) FROM '.$quotedTable.' WHERE tenant_id IS NULL'), 0, $table.' null tenant rows');
    }
    echo sprintf("Verified no NULL tenant_id across %d tenant-scoped tables.\n", count($tables));
};

try {
    // Preserve main's fresh-install and populated legacy upgrade coverage.
    [$freshUrl, $freshEnv] = $createDatabase();
    $migrate($freshEnv);
    $run([PHP_BINARY, 'bin/console', 'doctrine:schema:validate', '--env=test', '--verbose'], $freshEnv);
    verifyFreshSchema(DriverManager::getConnection($parser->parse($freshUrl)));

    [$legacyUrl, $legacyEnv] = $createDatabase();
    $legacyDb = DriverManager::getConnection($parser->parse($legacyUrl));
    $migrate($legacyEnv, 'DoctrineMigrations\\Version20260602000000');
    seedUpgradeFixture($legacyDb);
    $migrate($legacyEnv);
    verifyUpgradeFixture($legacyDb);

    [$validUrl, $validEnv] = $createDatabase();
    $validDb = DriverManager::getConnection($parser->parse($validUrl));
    $migrate($validEnv, 'DoctrineMigrations\\Version20260323111000');
    $seed($validDb, false);
    $migrate($validEnv);
    $tenant = '11111111-1111-4111-8111-111111111111';
    $check($validDb->fetchOne("SELECT tenant_id FROM crop WHERE batch_code = 'upgrade-crop'"), $tenant, 'crop tenant backfill');
    $check($validDb->fetchOne("SELECT tenant_id FROM journal_entry WHERE id = '01CCCCCCCCCCCCCCCCCCCCCCCC'"), $tenant, 'journal tenant backfill');
    $check($nullable($validDb, 'crop'), 'NO', 'crop tenant constraint');
    $check($nullable($validDb, 'journal_entry'), 'NO', 'journal tenant constraint');
    $check((int) $validDb->fetchOne('SELECT COUNT(*) FROM organization'), 1, 'organization preservation');
    $check((int) $validDb->fetchOne('SELECT COUNT(*) FROM "user" WHERE organization_id = ?', [$tenant]), 1, 'user preservation');
    $check((int) $validDb->fetchOne('SELECT COUNT(*) FROM journal_entry'), 1, 'journal preservation');
    $assertJournalAppendOnly($validDb);
    $assertNoNullTenants($validDb);
    echo "Populated upgrade preserved organization, user, crop and journal; tenant constraints and append-only trigger verified.\n";

    [$orphanUrl, $orphanEnv] = $createDatabase();
    $orphanDb = DriverManager::getConnection($parser->parse($orphanUrl));
    $migrate($orphanEnv, 'DoctrineMigrations\\Version20260323111000');
    $seed($orphanDb, true);
    $migrate($orphanEnv, 'DoctrineMigrations\\Version20260327100000');
    $check($orphanDb->fetchOne("SELECT tenant_id FROM crop WHERE batch_code = 'upgrade-crop'"), null, 'ambiguous crop remains unassigned');
    $migrate($orphanEnv, 'DoctrineMigrations\\Version20260330103000', 'Cannot enforce crop tenant isolation');
    $check($nullable($orphanDb, 'crop'), 'YES', 'failed migration crop rollback');
    $check($nullable($orphanDb, 'journal_entry'), 'YES', 'failed migration journal rollback');
    $check((int) $orphanDb->fetchOne("SELECT COUNT(*) FROM doctrine_migration_versions WHERE version = 'DoctrineMigrations\\Version20260330103000'"), 0, 'failed migration not recorded');
    $check((int) $orphanDb->fetchOne('SELECT COUNT(*) FROM journal_entry'), 1, 'failed migration data preservation');
    $assertJournalAppendOnly($orphanDb);
    echo "Ambiguous tenant migration rejected; rollback and journal trigger verified.\n";

    [$previousUrl, $previousEnv] = $createDatabase();
    $previousDb = DriverManager::getConnection($parser->parse($previousUrl));
    $migrate($previousEnv, 'DoctrineMigrations\\Version20260602000000');
    $previousDb->executeStatement("INSERT INTO health_canada_registry (id, license_number, company_name) VALUES (500, 'HC-MIGRATION', 'Registry fixture')");
    // Sequence high-water mark exceeds remaining rows, as after deleting a producer.
    $previousDb->executeStatement("SELECT setval('health_canada_registry_id_seq', 900, true)");
    $previousDb->executeStatement("INSERT INTO organization (id, name, country, plan, license_status, created_at) VALUES ('11111111-1111-4111-8111-111111111111', 'Latest-1 fixture', 'FR', 'growth', 'active', NOW())");
    $previousDb->executeStatement("INSERT INTO genetic (id, code, name, metadata) VALUES ('01AAAAAAAAAAAAAAAAAAAAAAAA', 'latest-genetic', 'Latest genetic', '{}')");
    $previousDb->executeStatement("INSERT INTO crop (id, genetic_id, batch_code, display_name, current_stage, seeded_at, tenant_id) VALUES ('01BBBBBBBBBBBBBBBBBBBBBBBB', '01AAAAAAAAAAAAAAAAAAAAAAAA', 'latest-crop', 'Latest crop', 'seedling', NOW(), '11111111-1111-4111-8111-111111111111')");
    $previousDb->executeStatement("INSERT INTO journal_entry (id, crop_id, type, occurred_at, metadata, tenant_id) VALUES ('01CCCCCCCCCCCCCCCCCCCCCCCC', '01BBBBBBBBBBBBBBBBBBBBBBBB', 'observation', NOW(), '{}', '11111111-1111-4111-8111-111111111111')");
    $migrate($previousEnv);
    $check((int) $previousDb->fetchOne("SELECT id FROM health_canada_registry WHERE license_number = 'HC-MIGRATION'"), 500, 'registry row preservation');
    $check((int) $previousDb->fetchOne("INSERT INTO health_canada_registry (license_number, company_name) VALUES ('HC-AFTER-UPGRADE', 'After upgrade') RETURNING id"), 901, 'registry identity preserves sequence high-water mark');
    $check($previousDb->fetchOne("SELECT attidentity FROM pg_attribute WHERE attrelid = 'health_canada_registry'::regclass AND attname = 'id'"), 'd', 'registry uses BY DEFAULT identity');
    $check($previousDb->fetchOne("SELECT plan FROM organization WHERE name = 'Latest-1 fixture'"), 'growth', 'latest-1 organization preservation');
    $check($previousDb->fetchOne("SELECT tenant_id FROM crop WHERE batch_code = 'latest-crop'"), $tenant, 'latest-1 crop preservation');
    $check($previousDb->fetchOne("SELECT tenant_id FROM journal_entry WHERE id = '01CCCCCCCCCCCCCCCCCCCCCCCC'"), $tenant, 'latest-1 journal preservation');
    $check($nullable($previousDb, 'crop'), 'NO', 'latest-1 crop tenant constraint');
    $check($nullable($previousDb, 'journal_entry'), 'NO', 'latest-1 journal tenant constraint');
    $check($nullable($previousDb, 'effect_outbox'), 'NO', 'latest-1 outbox tenant constraint');
    $assertJournalAppendOnly($previousDb);
    $assertNoNullTenants($previousDb);
    echo "Latest-1 populated upgrade preserved tenant data, constraints and append-only trigger.\n";

    $migrate($previousEnv, 'DoctrineMigrations\\Version20261118000000');
    $check((int) $previousDb->fetchOne("SELECT id FROM health_canada_registry WHERE license_number = 'HC-MIGRATION'"), 500, 'registry rollback row preservation');
    $check($previousDb->fetchOne("SELECT attidentity FROM pg_attribute WHERE attrelid = 'health_canada_registry'::regclass AND attname = 'id'"), '', 'registry rollback restores SERIAL');
    $check((int) $previousDb->fetchOne("INSERT INTO health_canada_registry (license_number, company_name) VALUES ('HC-AFTER-ROLLBACK', 'After rollback') RETURNING id"), 902, 'registry rollback preserves sequence high-water mark');
    $migrate($previousEnv);
    $check((int) $previousDb->fetchOne("SELECT id FROM health_canada_registry WHERE license_number = 'HC-MIGRATION'"), 500, 'registry re-upgrade row preservation');
    $check($previousDb->fetchOne("SELECT attidentity FROM pg_attribute WHERE attrelid = 'health_canada_registry'::regclass AND attname = 'id'"), 'd', 'registry re-upgrade restores BY DEFAULT identity');
    $check((int) $previousDb->fetchOne("INSERT INTO health_canada_registry (license_number, company_name) VALUES ('HC-AFTER-REUPGRADE', 'After re-upgrade') RETURNING id"), 903, 'registry re-upgrade preserves sequence high-water mark');
    echo "Registry identity rollback and re-upgrade preserved IDs and sequence high-water marks.\n";

    $run([PHP_BINARY, 'bin/phpunit', '-c', 'phpunit.postgresql.xml.dist', ...array_slice($argv, 1)], $validEnv);
} finally {
    foreach ([$validDb ?? null, $orphanDb ?? null, $previousDb ?? null, $legacyDb ?? null] as $db) {
        $db?->close();
    }
    foreach (array_reverse($created) as $name) {
        $admin->executeStatement('DROP DATABASE '.$admin->quoteIdentifier($name).' WITH (FORCE)');
        echo "Dropped $name\n";
    }
    $admin->close();
}

function seedUpgradeFixture(\Doctrine\DBAL\Connection $connection): void
{
    $connection->executeStatement("INSERT INTO organization (id, name, country, plan, license_status, created_at) VALUES ('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'Upgrade fixture', 'CA', 'growth', 'active', NOW())");
    $connection->executeStatement("INSERT INTO \"user\" (id, email, roles, password, organization_id, account_status) VALUES (918273, 'migration-fixture@example.test', '[\"ROLE_ORG_ADMIN\"]', 'not-a-real-password', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'active')");
    $connection->executeStatement("INSERT INTO farm (id, tenant_id, organization_id, name) VALUES ('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'Upgrade farm')");
    $connection->executeStatement("INSERT INTO room (id, tenant_id, farm_id, name, type, capacity_max) VALUES ('cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'Upgrade room', 'veg', 20)");
    $connection->executeStatement("INSERT INTO plant (id, tenant_id, rfid_tag, stage, status, germinated_at, created_at, room_id, created_by_id) VALUES ('dddddddd-dddd-4ddd-8ddd-dddddddddddd', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'UPGRADE-001', 'germination', 'active', CURRENT_DATE, NOW(), 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 918273)");
    $connection->executeStatement("INSERT INTO plant_event (id, tenant_id, event_type, payload, occurred_at, hash_previous, hash_self, ip_address, plant_id, user_id) VALUES ('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'note', '{\"migrationFixture\":true}', NOW(), REPEAT('0', 64), REPEAT('1', 64), '127.0.0.1', 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 918273)");
    $connection->executeStatement('SELECT setval(pg_get_serial_sequence(\'"user"\', \'id\'), GREATEST((SELECT MAX(id) FROM "user"), 1))');
    echo "Seeded representative tenant, farm, room, plant and append-only event rows before upgrade.\n";
}

function verifyFreshSchema(\Doctrine\DBAL\Connection $connection): void
{
    try {
        if (!$connection->createSchemaManager()->tablesExist(['organization', 'plant_event', 'effect_outbox'])) {
            throw new RuntimeException('Fresh migration did not create the expected latest schema.');
        }
        if ((int) $connection->fetchOne("SELECT COUNT(*) FROM pg_trigger WHERE tgname = 'trg_plant_event_append_only' AND tgenabled = 'O'") !== 1) {
            throw new RuntimeException('Fresh migration did not install the PlantEvent append-only trigger.');
        }
        $latest = $connection->fetchOne('SELECT version FROM doctrine_migration_versions ORDER BY version DESC LIMIT 1');
        if ($latest !== 'DoctrineMigrations\\Version20261204000100') {
            throw new RuntimeException(sprintf('Fresh migration stopped at unexpected migration %s.', (string) $latest));
        }
        echo "Empty database migrated to the latest schema successfully.\n";
        $firstRegistryId = (int) $connection->fetchOne("INSERT INTO health_canada_registry (license_number, company_name) VALUES ('HC-FRESH-FIRST', 'First producer') RETURNING id");
        if ($firstRegistryId !== 1) {
            throw new RuntimeException(sprintf('Fresh registry identity expected first ID 1, got %d.', $firstRegistryId));
        }
    } finally {
        $connection->close();
    }
}

function verifyUpgradeFixture(\Doctrine\DBAL\Connection $connection): void
{
    if ((int) $connection->fetchOne("SELECT COUNT(*) FROM plant_event WHERE id = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee' AND tenant_id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'") !== 1) {
        throw new RuntimeException('Upgrade did not preserve the representative PlantEvent row.');
    }

    $tenantTables = $connection->fetchFirstColumn("SELECT table_name FROM information_schema.columns WHERE table_schema = 'public' AND column_name = 'tenant_id' ORDER BY table_name");
    foreach ($tenantTables as $table) {
        if ((int) $connection->fetchOne('SELECT COUNT(*) FROM '.$connection->quoteIdentifier($table).' WHERE tenant_id IS NULL') !== 0) {
            throw new RuntimeException(sprintf('Upgrade left tenant_id NULL rows in %s.', $table));
        }
    }

    if ((int) $connection->fetchOne("SELECT COUNT(*) FROM pg_trigger WHERE tgname = 'trg_plant_event_append_only' AND tgenabled = 'O'") !== 1) {
        throw new RuntimeException('Upgrade did not preserve the PlantEvent append-only trigger.');
    }

    $connection->beginTransaction();
    try {
        $connection->executeStatement('SAVEPOINT append_only_check');
        try {
            $connection->executeStatement("UPDATE plant_event SET notes = 'should fail' WHERE id = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee'");
            throw new RuntimeException('PlantEvent update unexpectedly succeeded after upgrade.');
        } catch (\Doctrine\DBAL\Exception\DriverException) {
            $connection->executeStatement('ROLLBACK TO SAVEPOINT append_only_check');
        }
        $connection->rollBack();
    } catch (\Throwable $exception) {
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        throw $exception;
    }

    $latest = $connection->fetchOne('SELECT version FROM doctrine_migration_versions ORDER BY version DESC LIMIT 1');
    if ($latest !== 'DoctrineMigrations\\Version20261204000100') {
        throw new RuntimeException(sprintf('Upgrade stopped at unexpected migration %s.', (string) $latest));
    }
    echo "Upgrade preserved tenant data and append-only protections; all tenant_id values are non-null.\n";
}
