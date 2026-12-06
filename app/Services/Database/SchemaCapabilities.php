<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Services\Logging\SafeExceptionLogger;
use CodeIgniter\Database\BaseConnection;
use SplObjectStorage;
use Throwable;

/**
 * Process- and cross-request cache for database schema capabilities
 * (table existence, column lists, and index metadata).
 *
 * Why this exists:
 * - CodeIgniter's BaseConnection caches tableExists() and getFieldNames() only within a single
 *   request/connection, so cold HTTP requests re-probe INFORMATION_SCHEMA / SHOW TABLES / SHOW
 *   COLUMNS repeatedly across controllers and services.
 * - BaseConnection::getIndexData() is completely uncached even within a single request (`_indexData()`
 *   runs SHOW INDEX / PRAGMA index_list on every call).
 *
 * Invalidation & safety:
 * - Persistent schemas (not `:memory:` SQLite, and with a `migrations` history table) key the shared
 *   cache on the connection identity AND the current migration signature `(count, max(batch), max(id))`.
 *   Any migration `up()` or `down()` immediately changes the signature so cached metadata cannot go stale.
 * - Ephemeral `:memory:` SQLite databases and schemas without a `migrations` table bypass the shared
 *   cache completely so tests that run raw DDL (`DROP TABLE`, `DROP INDEX`, `ALTER TABLE`) mid-test
 *   observe schema changes immediately.
 */
final class SchemaCapabilities
{
    private const CACHE_TTL = 300;

    /**
     * Per-connection memoized state so repeated calls within a single request never re-hit
     * `migrations` or `cache()`.
     *
     * @var SplObjectStorage<BaseConnection, array{
     *     cacheKey: ?string,
     *     snapshot: array{tables: array<string, bool>, fields: array<string, list<string>>, indexes: array<string, array<string, array{type: string, fields: list<string>}>>}
     * }>|null
     */
    private static ?SplObjectStorage $connections = null;

    public static function tableExists(BaseConnection $db, string $table): bool
    {
        $state = self::state($db);
        $cacheKey = $state['cacheKey'];
        if ($cacheKey === null) {
            return $db->tableExists($table);
        }

        if (array_key_exists($table, $state['snapshot']['tables'])) {
            return $state['snapshot']['tables'][$table];
        }

        $exists = $db->tableExists($table);
        $state['snapshot']['tables'][$table] = $exists;
        self::persist($db, $state);

        return $exists;
    }

    /**
     * @return list<string>
     */
    public static function fieldNames(BaseConnection $db, string $table): array
    {
        $state = self::state($db);
        $cacheKey = $state['cacheKey'];
        if ($cacheKey === null) {
            return $db->tableExists($table) ? array_values($db->getFieldNames($table)) : [];
        }

        if (array_key_exists($table, $state['snapshot']['fields'])) {
            return $state['snapshot']['fields'][$table];
        }

        $exists = self::tableExists($db, $table);
        $state = self::state($db);
        $names = $exists ? array_values($db->getFieldNames($table)) : [];
        $state['snapshot']['fields'][$table] = $names;
        self::persist($db, $state);

        return $names;
    }

    public static function fieldExists(BaseConnection $db, string $field, string $table): bool
    {
        return in_array($field, self::fieldNames($db, $table), true);
    }

    /**
     * @param list<string> $required
     */
    public static function hasColumns(BaseConnection $db, string $table, array $required): bool
    {
        return self::tableExists($db, $table)
            && array_diff($required, self::fieldNames($db, $table)) === [];
    }

    /**
     * Normalized index metadata keyed by index name: `['type' => string, 'fields' => list<string>]`.
     *
     * Unlike BaseConnection::getIndexData(), this caches across calls and requests on persistent
     * schemas, eliminating uncached SHOW INDEX probes.
     *
     * @return array<string, array{type: string, fields: list<string>}>
     */
    public static function indexData(BaseConnection $db, string $table): array
    {
        $state = self::state($db);
        $cacheKey = $state['cacheKey'];
        if ($cacheKey === null) {
            return self::normalizeIndexes($db->tableExists($table) ? $db->getIndexData($table) : []);
        }

        if (array_key_exists($table, $state['snapshot']['indexes'])) {
            return $state['snapshot']['indexes'][$table];
        }

        $exists = self::tableExists($db, $table);
        $state = self::state($db);
        $indexes = $exists ? self::normalizeIndexes($db->getIndexData($table)) : [];
        $state['snapshot']['indexes'][$table] = $indexes;
        self::persist($db, $state);

        return $indexes;
    }

    /**
     * @param list<string> $fields
     * @param list<string> $types
     */
    public static function hasIndex(
        BaseConnection $db,
        string $table,
        array $fields,
        array $types = ['PRIMARY', 'UNIQUE'],
        ?string $name = null
    ): bool {
        $indexes = self::indexData($db, $table);
        $allowedTypes = array_map('strtoupper', $types);

        if ($name !== null) {
            $entry = $indexes[$name] ?? null;
            return $entry !== null
                && in_array(strtoupper($entry['type']), $allowedTypes, true)
                && $entry['fields'] === $fields;
        }

        foreach ($indexes as $entry) {
            if (in_array(strtoupper($entry['type']), $allowedTypes, true) && $entry['fields'] === $fields) {
                return true;
            }
        }

        return false;
    }

    public static function isCacheable(BaseConnection $db): bool
    {
        return self::state($db)['cacheKey'] !== null;
    }

    public static function invalidate(?BaseConnection $db = null): void
    {
        if (self::$connections === null) {
            return;
        }

        if ($db === null) {
            foreach (self::$connections as $conn) {
                $entry = self::$connections[$conn];
                if ($entry['cacheKey'] !== null) {
                    self::deleteCacheKey($entry['cacheKey']);
                }
            }
            self::$connections = new SplObjectStorage();
            return;
        }

        if (isset(self::$connections[$db])) {
            $entry = self::$connections[$db];
            if ($entry['cacheKey'] !== null) {
                self::deleteCacheKey($entry['cacheKey']);
            }
            unset(self::$connections[$db]);
        }
    }

    /**
     * @return array{
     *     cacheKey: ?string,
     *     snapshot: array{tables: array<string, bool>, fields: array<string, list<string>>, indexes: array<string, array<string, array{type: string, fields: list<string>}>>}
     * }
     */
    private static function state(BaseConnection $db): array
    {
        self::$connections ??= new SplObjectStorage();

        if (isset(self::$connections[$db])) {
            return self::$connections[$db];
        }

        $emptySnapshot = ['tables' => [], 'fields' => [], 'indexes' => []];
        $cacheKey = self::resolveCacheKey($db);
        if ($cacheKey === null) {
            $state = ['cacheKey' => null, 'snapshot' => $emptySnapshot];
            self::$connections[$db] = $state;
            return $state;
        }

        $snapshot = $emptySnapshot;
        try {
            $cached = cache()->get($cacheKey);
            if (is_array($cached)
                && is_array($cached['tables'] ?? null)
                && is_array($cached['fields'] ?? null)
                && is_array($cached['indexes'] ?? null)) {
                $snapshot = $cached;
            }
        } catch (Throwable $error) {
            SafeExceptionLogger::log($error, 'schema_capabilities.cache_read', [], 'warning');
        }

        $state = ['cacheKey' => $cacheKey, 'snapshot' => $snapshot];
        self::$connections[$db] = $state;

        return $state;
    }

    /**
     * @param array{
     *     cacheKey: ?string,
     *     snapshot: array{tables: array<string, bool>, fields: array<string, list<string>>, indexes: array<string, array<string, array{type: string, fields: list<string>}>>}
     * } $state
     */
    private static function persist(BaseConnection $db, array $state): void
    {
        self::$connections ??= new SplObjectStorage();
        self::$connections[$db] = $state;

        if ($state['cacheKey'] === null) {
            return;
        }

        try {
            cache()->save($state['cacheKey'], $state['snapshot'], self::CACHE_TTL);
        } catch (Throwable $error) {
            SafeExceptionLogger::log($error, 'schema_capabilities.cache_write', [], 'warning');
        }
    }

    private static function resolveCacheKey(BaseConnection $db): ?string
    {
        $database = (string) ($db->database ?? '');
        if ($database === '' || $database === ':memory:') {
            return null;
        }

        try {
            $migrationsTable = config('Migrations')->table;
            // Query the migration table directly instead of calling tableExists(): on a cold
            // connection, tableExists() triggers a full SHOW TABLES / INFORMATION_SCHEMA scan,
            // defeating the goal of zero schema probes on steady-state requests.
            $result = $db->table($migrationsTable)
                ->select('COUNT(*) AS total, COALESCE(MAX(batch), 0) AS max_batch, COALESCE(MAX(id), 0) AS max_id', false)
                ->get();
            $row = $result === false ? null : $result->getRowArray();
            if (! is_array($row)) {
                return null;
            }
            $signature = sprintf(
                '%d:%d:%d',
                (int) ($row['total'] ?? 0),
                (int) ($row['max_batch'] ?? 0),
                (int) ($row['max_id'] ?? 0)
            );
        } catch (Throwable $error) {
            // An absent migrations table on a synthetic test schema legitimately disables shared
            // caching; keep this at debug to avoid noisy logs when no migrations table exists.
            SafeExceptionLogger::log($error, 'schema_capabilities.migration_probe', [], 'debug');
            return null;
        }

        $namespace = implode('|', [
            (string) $db->DBDriver,
            (string) $db->hostname,
            (string) $db->port,
            $database,
            (string) $db->DBPrefix,
        ]);

        return 'schema_caps_' . substr(hash('sha256', $namespace . '|' . $signature), 0, 32);
    }

    private static function deleteCacheKey(string $cacheKey): void
    {
        try {
            cache()->delete($cacheKey);
        } catch (Throwable $error) {
            SafeExceptionLogger::log($error, 'schema_capabilities.cache_delete', [], 'warning');
        }
    }

    /**
     * @param array<string, object|array<string, mixed>> $rawIndexes
     * @return array<string, array{type: string, fields: list<string>}>
     */
    private static function normalizeIndexes(array $rawIndexes): array
    {
        $normalized = [];
        foreach ($rawIndexes as $name => $index) {
            $type = is_object($index) ? (string) ($index->type ?? '') : (string) ($index['type'] ?? '');
            $fields = is_object($index) ? ($index->fields ?? []) : ($index['fields'] ?? []);
            $normalized[(string) $name] = [
                'type'   => $type,
                'fields' => array_values(array_map('strval', is_array($fields) ? $fields : [])),
            ];
        }

        return $normalized;
    }
}
