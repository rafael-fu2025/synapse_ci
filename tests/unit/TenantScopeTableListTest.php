<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Contract for the authoritative tenant-scoped table list consumed by tools/tenant-scope-lint.php.
 *
 * The linter itself enforces classification completeness at CI time (it exits 1 when a table
 * referenced in app/ is in neither tools/tenant-scope-tables.json nor NON_TENANT_TABLES/RETIRED_TABLES).
 * These assertions catch the failure modes that would silently weaken that gate.
 */
final class TenantScopeTableListTest extends CIUnitTestCase
{
    private const LIST_PATH = ROOTPATH . 'tools/tenant-scope-tables.json';
    private const LINT_PATH = ROOTPATH . 'tools/tenant-scope-lint.php';

    /** @return list<string> */
    private function tables(): array
    {
        self::assertFileExists(self::LIST_PATH, 'tools/tenant-scope-tables.json must exist.');

        $decoded = json_decode((string) file_get_contents(self::LIST_PATH), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('tables', $decoded);

        return array_values(array_map('strval', (array) $decoded['tables']));
    }

    public function testListIsNonEmptyUniqueAndLowercase(): void
    {
        $tables = $this->tables();

        self::assertNotSame([], $tables, 'The tenant-scoped table list must not be empty.');
        self::assertSame(
            count($tables),
            count(array_unique($tables)),
            'The tenant-scoped table list must not contain duplicates.'
        );

        foreach ($tables as $table) {
            self::assertSame(
                strtolower($table),
                $table,
                'Table names must be lowercase to match the linter comparison.'
            );
            self::assertMatchesRegularExpression('/\A[a-z0-9_]+\z/', $table, 'Unexpected table name: ' . $table);
        }
    }

    public function testDeclaredCountMatchesActualEntries(): void
    {
        $decoded = json_decode((string) file_get_contents(self::LIST_PATH), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('count', $decoded, 'The generated list must record how many tables it holds.');

        self::assertSame(
            (int) $decoded['count'],
            count($this->tables()),
            'tools/tenant-scope-tables.json "count" is stale; regenerate it from information_schema.'
        );
    }

    public function testLinterConsumesTheJsonListAndFailsOnUnclassifiedTables(): void
    {
        $lint = (string) file_get_contents(self::LINT_PATH);

        self::assertStringContainsString(
            'tenant-scope-tables.json',
            $lint,
            'The linter must read the authoritative JSON list, not a hardcoded array.'
        );
        self::assertStringNotContainsString(
            'const TENANT_SCOPED_TABLES',
            $lint,
            'The hardcoded tenant table list must stay removed.'
        );
        self::assertStringContainsString(
            '$unclassified',
            $lint,
            'The linter must fail when a table referenced in app/ is not classified.'
        );
        self::assertStringContainsString(
            'RETIRED_TABLES',
            $lint,
            'Dropped-but-still-probed tables must be classifiable as retired.'
        );
    }

    public function testNoTenantTableIsAlsoListedAsNonTenantOrRetired(): void
    {
        $lint = (string) file_get_contents(self::LINT_PATH);

        preg_match('/const NON_TENANT_TABLES = \[(.*?)\];/s', $lint, $nonTenantMatch);
        preg_match('/const RETIRED_TABLES = \[(.*?)\];/s', $lint, $retiredMatch);

        self::assertNotSame([], $nonTenantMatch, 'NON_TENANT_TABLES must remain a const array.');
        self::assertNotSame([], $retiredMatch, 'RETIRED_TABLES must remain a const array.');

        preg_match_all("/'([a-z0-9_.]+)'/", $nonTenantMatch[1] . $retiredMatch[1], $names);
        $excluded = array_values(array_unique($names[1]));

        $contradictions = array_values(array_intersect($this->tables(), $excluded));

        self::assertSame(
            [],
            $contradictions,
            'Tables classified as both tenant-scoped and non-tenant/retired: ' . implode(', ', $contradictions)
        );
    }

    public function testPredicateAwareLinterInspectsRawQueriesAndRejectsCommentsOrProjections(): void
    {
        require_once self::LINT_PATH;

        $known = ['university_users', 'audit_logs'];

        // 1. Comment mentioning branch_id must NOT satisfy the predicate check
        $commentBypass = '<?php $db->table(\'people\')->where(\'id\', $id)->get(); // branch_id checked elsewhere';
        $refs1 = \tableReferences($commentBypass, $known);
        self::assertCount(1, $refs1);
        self::assertFalse(\statementHasTenantPredicate($refs1[0]['statement'], $refs1[0]['is_raw_query']));

        // 2. SELECTing branch_id without filtering by branch_id must fail
        $selectOnly = '<?php $db->table(\'people\')->select(\'id, branch_id\')->where(\'id\', $id)->get();';
        $refs2 = \tableReferences($selectOnly, $known);
        self::assertCount(1, $refs2);
        self::assertFalse(\statementHasTenantPredicate($refs2[0]['statement'], $refs2[0]['is_raw_query']));

        // 3. Unscoped raw ->query() touching a tenant-scoped table must be detected and rejected
        $unscopedRaw = '<?php $db->query("SELECT branch_id, id FROM university_users WHERE id = ?", [$id]);';
        $refs3 = \tableReferences($unscopedRaw, $known);
        self::assertCount(1, $refs3);
        self::assertTrue($refs3[0]['is_raw_query']);
        self::assertFalse(\statementHasTenantPredicate($refs3[0]['statement'], $refs3[0]['is_raw_query']));

        // 4. Scoped raw ->query() with WHERE branch_id passes
        $scopedRaw = '<?php $db->query("SELECT id FROM university_users WHERE branch_id = ? AND id = ?", [$tid, $id]);';
        $refs4 = \tableReferences($scopedRaw, $known);
        self::assertCount(1, $refs4);
        self::assertTrue(\statementHasTenantPredicate($refs4[0]['statement'], $refs4[0]['is_raw_query']));

        // 5. Scoped builder statement passes
        $scopedBuilder = '<?php $db->table(\'people\')->where(\'branch_id\', $tid)->where(\'id\', $id)->get();';
        $refs5 = \tableReferences($scopedBuilder, $known);
        self::assertCount(1, $refs5);
        self::assertTrue(\statementHasTenantPredicate($refs5[0]['statement'], $refs5[0]['is_raw_query']));
    }
}
