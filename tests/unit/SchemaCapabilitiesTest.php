<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Database\SchemaCapabilities;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * Contract for App\Services\Database\SchemaCapabilities.
 *
 * Verifies:
 * 1. Persistent schemas with a `migrations` table cache table existence, column lists, and
 *    normalized index metadata across separate connection instances (simulating consecutive HTTP
 *    requests) with zero metadata/PRAGMA/INFORMATION_SCHEMA probes on steady-state reads.
 * 2. Adding a migration row (simulating `php spark migrate`) changes the migration signature and
 *    invalidates the cached schema immediately with zero TTL lag.
 * 3. Ephemeral `:memory:` SQLite connections without `migrations` bypass the shared cache so
 *    unit tests that mutate DDL mid-test observe index/table drops immediately.
 */
final class SchemaCapabilitiesTest extends CIUnitTestCase
{
    private string $tempDir;

    /** @var list<BaseConnection> */
    private array $connections = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('sqlite3')) {
            self::markTestSkipped('SQLite3 extension is required.');
        }

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synapse_schema_caps_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
        SchemaCapabilities::invalidate();
        cache()->clean();
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $conn) {
            try {
                $conn->close();
            } catch (\Throwable) {
            }
        }
        $this->connections = [];
        SchemaCapabilities::invalidate();
        cache()->clean();

        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    private function connectFileDb(string $path): BaseConnection
    {
        $conn = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => $path,
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);
        $this->connections[] = $conn;

        return $conn;
    }

    /**
     * @return list<string>
     */
    private function captureMetadataProbes(BaseConnection $db, callable $operation): array
    {
        $probes = [];
        $listener = static function ($query) use (&$probes): void {
            $sql = $query->getQuery();
            if (stripos($sql, 'sqlite_master') !== false
                || stripos($sql, 'PRAGMA ') !== false
                || stripos($sql, 'INFORMATION_SCHEMA') !== false) {
                $probes[] = $sql;
            }
        };
        Events::on('DBQuery', $listener);
        try {
            $operation($db);
        } finally {
            Events::removeListener('DBQuery', $listener);
        }

        return $probes;
    }

    public function testCachesAcrossConnectionsAndInvalidatesOnMigrationBatchChange(): void
    {
        $dbPath = $this->tempDir . DIRECTORY_SEPARATOR . 'caps.sqlite';

        $db1 = $this->connectFileDb($dbPath);
        $db1->query('CREATE TABLE migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, version TEXT, class TEXT, "group" TEXT, namespace TEXT, time INTEGER, batch INTEGER)');
        $db1->query("INSERT INTO migrations (version, class, \"group\", namespace, time, batch) VALUES ('2026-01-01-000001', 'Init', 'default', 'App', 1, 1)");
        $db1->query('CREATE TABLE sample_items (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, code TEXT NOT NULL)');
        $db1->query('CREATE UNIQUE INDEX uq_sample_code ON sample_items (tenant_id, code)');

        self::assertTrue(SchemaCapabilities::isCacheable($db1));
        self::assertTrue(SchemaCapabilities::tableExists($db1, 'sample_items'));
        self::assertTrue(SchemaCapabilities::hasColumns($db1, 'sample_items', ['id', 'tenant_id', 'code']));
        self::assertFalse(SchemaCapabilities::fieldExists($db1, 'v2_col', 'sample_items'));
        self::assertTrue(SchemaCapabilities::hasIndex($db1, 'sample_items', ['tenant_id', 'code'], ['UNIQUE'], 'uq_sample_code'));
        self::assertFalse(SchemaCapabilities::hasIndex($db1, 'sample_items', ['code'], ['UNIQUE']));

        // A second independent connection simulates a fresh HTTP request with empty BaseConnection::$dataCache.
        $db2 = $this->connectFileDb($dbPath);
        $probes = $this->captureMetadataProbes($db2, static function (BaseConnection $db): void {
            self::assertTrue(SchemaCapabilities::tableExists($db, 'sample_items'));
            self::assertTrue(SchemaCapabilities::hasColumns($db, 'sample_items', ['id', 'tenant_id', 'code']));
            self::assertFalse(SchemaCapabilities::fieldExists($db, 'v2_col', 'sample_items'));
            self::assertTrue(SchemaCapabilities::hasIndex($db, 'sample_items', ['tenant_id', 'code'], ['UNIQUE'], 'uq_sample_code'));
        });

        self::assertSame(
            [],
            $probes,
            'Warm SchemaCapabilities must execute zero metadata/PRAGMA probes across fresh connections: ' . implode(' | ', $probes)
        );

        // Simulate a migration adding a column and advancing the migrations batch.
        $db1->query('ALTER TABLE sample_items ADD COLUMN v2_col TEXT NULL');
        $db1->query("INSERT INTO migrations (version, class, \"group\", namespace, time, batch) VALUES ('2026-01-02-000001', 'AddV2Col', 'default', 'App', 2, 2)");

        $db3 = $this->connectFileDb($dbPath);
        self::assertTrue(
            SchemaCapabilities::fieldExists($db3, 'v2_col', 'sample_items'),
            'A new migration batch must invalidate the cached column list immediately.'
        );
    }

    public function testEphemeralMemoryDatabasesBypassSharedCache(): void
    {
        $mem = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);
        $this->connections[] = $mem;

        $mem->query('CREATE TABLE mem_items (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL)');
        $mem->query('CREATE UNIQUE INDEX uq_mem_code ON mem_items (code)');

        self::assertFalse(SchemaCapabilities::isCacheable($mem));
        self::assertTrue(SchemaCapabilities::hasIndex($mem, 'mem_items', ['code'], ['UNIQUE'], 'uq_mem_code'));

        $mem->query('DROP INDEX uq_mem_code');
        self::assertFalse(
            SchemaCapabilities::hasIndex($mem, 'mem_items', ['code'], ['UNIQUE'], 'uq_mem_code'),
            'Ephemeral :memory: databases must observe dropped indexes immediately.'
        );
    }

    public function testControllersAndServicesUseSchemaCapabilitiesInsteadOfDirectProbes(): void
    {
        $direct = [];
        foreach (['app/Controllers', 'app/Services'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOTPATH . $dir));
            foreach ($it as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php' || $file->getFilename() === 'SchemaCapabilities.php') {
                    continue;
                }
                $src = (string) file_get_contents($file->getPathname());
                if (preg_match('/->(?:tableExists|fieldExists|getFieldNames|getIndexData)\(/', $src)) {
                    $direct[] = str_replace(ROOTPATH, '', $file->getPathname());
                }
            }
        }

        self::assertSame(
            [],
            $direct,
            'Controllers and Services must route schema metadata probes through SchemaCapabilities: ' . implode(', ', $direct)
        );
    }
}
