<?php

declare(strict_types=1);

/**
 * Tenant-scope lint (predicate-aware, covering builder calls and raw `->query()` SQL).
 *
 * MariaDB has no row-level security, so a `branch_id` predicate is the *only*
 * isolation mechanism. A forgotten predicate is invisible in review because the
 * defect is the absence of a line, so this lint fails when a statement touches a
 * tenant-scoped table through `->table()`, `->join()`, or `->query()` without a
 * real `branch_id` predicate (comments and `SELECT branch_id` projections do NOT
 * satisfy the gate).
 *
 * Existing, reviewed occurrences are recorded in tenant-scope-allowlist.json so
 * the gate is precise rather than heuristic: it lands green and only blocks new
 * violations. Entries are keyed by `path#table#ordinal`, never by line number, so
 * unrelated edits above a query cannot invalidate the list.
 *
 * `app/Database/` is not scanned: migrations and seeds are schema/backfill work
 * that deliberately touches every tenant.
 *
 * Usage:
 *   php tools/tenant-scope-lint.php               # exit 1 on new violations
 *   php tools/tenant-scope-lint.php --list-tables # print every table name in use
 *   php tools/tenant-scope-lint.php --write-allow-list # regenerate the allow-list
 */

const TENANT_COLUMN = 'branch_id';

/** Tables with no branch_id column: framework tables, global lookups, cross-tenant administration. */
const NON_TENANT_TABLES = [
    'information_schema.columns',
    'information_schema.tables',
    'login_attempt_buckets',
    'migrations',
    'permissions',
    'role_permissions',
    'roles',
    'branches',
];

/**
 * Tables that were dropped by a later migration but are still probed behind tableExists() guards.
 * They are classified as non-tenant so the unclassified-table rule does not flag them.
 */
const RETIRED_TABLES = [
    // Dropped by 2026-11-27-000004_ConsolidateLegacyGovernanceTables; still read by LegalHoldService
    // behind a tableExists() guard for pre-consolidation databases.
    'guidance_legal_holds',
    'bmg_process_logs',
    'bmg_rotation_schedule_slots',
    'bmg_rotation_commands',
    'bmg_rotation_runs',
    'audit_events',
    'engagement_target_categories',
    'engagement_target_year_levels',
    'team_chat_message_mentions',
    'team_chat_message_tasks',
    'archive_legal_holds',
    'ai_dispatch_attempts',
    'ai_snapshots',
    'ai_reviews',
    'ai_releases',
    'background_jobs_failed',
    'ai_storage_audit',
    'guidance_case_transfers',
    'guidance_episodes',
    'guidance_mi_assignments',
    'guidance_mi_submissions',
    'team_task_activity',
    'department_staff',
    'guidance_practitioner_profiles',
    'guidance_practitioner_scopes',
    'student_intern_placements',
    'guidance_intake_referrals',
    'guidance_supervision_assignments',
    'guidance_form_definition_revisions',
    'guidance_consent_receipts',
    'guidance_document_issuances',
    'guidance_form_attestations',
    'guidance_safety_escalations',
    'guidance_evaluation_tokens',
    'guidance_service_evaluation_ratings',
    'stock_movements',
    'inventory_operations',
    'counselling_sessions',
    'clinic_vitals',
    'clinic_treatments',
    'clinic_isolation_cases',
    'clinic_enrollment_clearances',
    'clinic_enrollment_clearance_labs',
    'clinic_encounters',
    'clinic_encounter_addenda',
    'availability_exceptions',
    'student_profiles',
    'mis_year_levels',
    'mis_programs',
    'mis_departments',
    'health_profiles',
    'employee_profiles',
    'api_token_families',
];

/** Directories whose queries are schema/backfill work rather than request paths. */
const TENANT_SKIPPED_DIRECTORIES = ['/app/Database/'];

/**
 * Authoritative tenant-scoped table list, generated from information_schema.COLUMNS on a fully
 * migrated schema. Regenerate after adding a migration that introduces a branch_id column.
 *
 * @return list<string>
 */
function tenantScopedTables(): array
{
    $path = __DIR__ . '/tenant-scope-tables.json';
    if (! is_file($path)) {
        fwrite(STDERR, 'Tenant-scope lint failed: tools/tenant-scope-tables.json is missing.' . PHP_EOL);
        exit(1);
    }

    $decoded = json_decode((string) file_get_contents($path), true);
    $tables  = is_array($decoded) ? ($decoded['tables'] ?? []) : [];
    $tables  = array_values(array_filter(array_map('strval', (array) $tables)));

    if ($tables === []) {
        fwrite(STDERR, 'Tenant-scope lint failed: tools/tenant-scope-tables.json contains no tables.' . PHP_EOL);
        exit(1);
    }

    return $tables;
}

/**
 * @return list<string> absolute paths of every scanned PHP file
 */
function tenantLintScannedFiles(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        foreach (TENANT_SKIPPED_DIRECTORIES as $skipped) {
            if (str_contains(str_replace('\\', '/', $path), $skipped)) {
                continue 2;
            }
        }
        $files[] = $path;
    }
    sort($files);

    return $files;
}

/**
 * Collects tokens of the current PHP statement up to the next top-level `;`, stripping
 * PHP comments so a comment mentioning `branch_id` can never bypass the lint.
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 */
function collectStatementCode(array $tokens, int $startIndex): string
{
    $count = count($tokens);
    $statement = '';
    for ($cursor = $startIndex; $cursor < $count; $cursor++) {
        $piece = $tokens[$cursor];
        if (is_array($piece)) {
            if ($piece[0] === T_COMMENT || $piece[0] === T_DOC_COMMENT) {
                continue;
            }
            $text = $piece[1];
        } else {
            $text = $piece;
        }
        if ($text === ';') {
            break;
        }
        $statement .= $text . ' ';
    }

    return $statement;
}

/**
 * Predicate-aware check replacing naive `str_contains($statement, 'branch_id')`.
 *
 * - Strips SQL line/block comments inside string literals.
 * - Rejects statements that only mention `branch_id` in `->select('... branch_id ...')`
 *   or `SELECT ... branch_id ... FROM` without a real predicate (`WHERE`/`ON`/`AND`/
 *   `where*()`/`join()`/`insert*()`/`set()`/`VALUES`).
 */
function statementHasTenantPredicate(string $statement, bool $isRawQuery = false): bool
{
    // Remove SQL comments inside SQL strings (`-- ...` and `/* ... */`).
    $clean = preg_replace('~/\*.*?\*/~s', ' ', $statement) ?? $statement;
    $clean = preg_replace('/--[^\r\n]*/', ' ', $clean) ?? $clean;

    if (! str_contains(strtolower($clean), TENANT_COLUMN)) {
        return false;
    }

    if ($isRawQuery) {
        // Require `branch_id` in a SQL predicate/write clause, never solely in a SELECT projection.
        return preg_match(
            '/\b(?:WHERE|AND|OR|ON|SET)\b[^;]*\bbranch_id\b|\bINSERT\s+(?:IGNORE\s+)?INTO\b[^;]*\([^)]*\bbranch_id\b/is',
            $clean
        ) === 1;
    }

    // Builder statement: strip `->select(...)` argument bodies so projecting `branch_id` alone
    // never satisfies the predicate requirement.
    $withoutSelect = preg_replace('/->\s*select\s*\([^)]*\)/is', '->select()', $clean) ?? $clean;

    return preg_match(
        '/->\s*(?:where|orWhere|whereIn|orWhereIn|join|set|insert|insertBatch|update|upsert|upsertBatch)\s*\([^;]*\bbranch_id\b|\b(?:WHERE|AND|OR|ON)\b[^;]*\bbranch_id\b|\[\s*[^;]*[\'"]branch_id[\'"]\s*=>/is',
        $withoutSelect
    ) === 1;
}

/**
 * Every `->table('<name>')`, `->join('<name>', ...)`, and raw `->query(...)` touching
 * known tables in a file, paired with its comment-stripped statement text.
 *
 * @param list<string> $knownTables
 * @return list<array{line: int, table: string, statement: string, is_raw_query: bool}>
 */
function tableReferences(string $source, array $knownTables = []): array
{
    $tokens = token_get_all($source);
    $references = [];
    $count = count($tokens);
    $knownLookup = array_fill_keys($knownTables, true);

    for ($index = 0; $index < $count; $index++) {
        $token = $tokens[$index];
        if (! is_array($token) || $token[0] !== T_OBJECT_OPERATOR) {
            continue;
        }
        $name = $tokens[$index + 1] ?? null;
        if (! is_array($name) || $name[0] !== T_STRING) {
            continue;
        }

        $method = $name[1];

        // 1. Query-builder table()/join() calls
        if (in_array($method, ['table', 'join'], true)) {
            $open = $tokens[$index + 2] ?? null;
            $argument = $tokens[$index + 3] ?? null;
            if ($open !== '(' || ! is_array($argument) || $argument[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue; // dynamic or non-literal table name
            }

            // Skip dynamic concatenated table prefixes (`->table('bmg_rotation_' . $kind)`).
            for ($look = $index + 4; $look < $count; $look++) {
                $next = $tokens[$look];
                $text = is_array($next) ? $next[1] : $next;
                if (trim((string) $text) === '') {
                    continue;
                }
                if ($text === '.') {
                    continue 2;
                }
                break;
            }

            $statement = collectStatementCode($tokens, $index);
            $table = strtolower(preg_replace('/\s+.*$/', '', trim($argument[1], "'\"")) ?? $argument[1]);
            $references[] = [
                'line'         => $token[2],
                'table'        => $table,
                'statement'    => $statement,
                'is_raw_query' => false,
            ];
            continue;
        }

        // 2. Raw SQL ->query(...) calls
        if ($method === 'query' && $knownLookup !== []) {
            $open = $tokens[$index + 2] ?? null;
            if ($open !== '(') {
                continue;
            }
            $statement = collectStatementCode($tokens, $index);
            if (preg_match_all('/\b(?:FROM|JOIN|UPDATE|INTO)\s+[`"\']?([a-z_][a-z0-9_]*)[`"\']?/i', $statement, $matches)) {
                $seen = [];
                foreach ($matches[1] as $rawTable) {
                    $tbl = strtolower($rawTable);
                    if (! isset($knownLookup[$tbl]) || isset($seen[$tbl])) {
                        continue;
                    }
                    $seen[$tbl] = true;
                    $references[] = [
                        'line'         => $token[2],
                        'table'        => $tbl,
                        'statement'    => $statement,
                        'is_raw_query' => true,
                    ];
                }
            }
        }
    }

    return $references;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $root = dirname(__DIR__);
    $arguments = $argv ?? [];
    $listTables = in_array('--list-tables', $arguments, true);
    $writeAllowList = in_array('--write-allow-list', $arguments, true);

    $tenantScoped = tenantScopedTables();
    $nonTenant    = array_values(array_unique(array_merge(NON_TENANT_TABLES, RETIRED_TABLES)));

    /** @var array<string, array{table: string, line: int}> $violations */
    $violations = [];
    $discovered = [];
    /** @var array<string, string> $unclassified table => first relative path that referenced it */
    $unclassified = [];
    foreach (tenantLintScannedFiles($root) as $path) {
        $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
        $ordinals = [];
        foreach (tableReferences((string) file_get_contents($path), $tenantScoped) as $reference) {
            $table = $reference['table'];
            $discovered[$table] = true;

            if (in_array($table, $nonTenant, true)) {
                continue;
            }
            if (! in_array($table, $tenantScoped, true)) {
                $unclassified[$table] ??= $relative;
                continue;
            }

            if (statementHasTenantPredicate($reference['statement'], $reference['is_raw_query'])) {
                continue;
            }
            $ordinals[$table] = ($ordinals[$table] ?? 0) + 1;
            $key = $relative . '#' . $table . '#' . $ordinals[$table];
            $violations[$key] = ['table' => $table, 'line' => $reference['line']];
        }
    }
    ksort($violations);
    ksort($unclassified);

    if ($listTables) {
        ksort($discovered);
        echo implode(PHP_EOL, array_keys($discovered)), PHP_EOL;
        exit(0);
    }

    if ($unclassified !== []) {
        fwrite(STDERR, 'Tenant-scope lint failed: tables referenced in app/ are not classified.' . PHP_EOL);
        fwrite(STDERR, 'Add each to tools/tenant-scope-tables.json (has branch_id) or NON_TENANT_TABLES/RETIRED_TABLES (has not).' . PHP_EOL);
        foreach ($unclassified as $table => $where) {
            fwrite(STDERR, sprintf('  %s  (first seen in %s)', $table, $where) . PHP_EOL);
        }
        exit(1);
    }

    $allowPath = __DIR__ . '/tenant-scope-allowlist.json';
    if ($writeAllowList) {
        file_put_contents($allowPath, json_encode(array_keys($violations), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        echo sprintf('Recorded %d reviewed exception(s) in tools/tenant-scope-allowlist.json.', count($violations)), PHP_EOL;
        exit(0);
    }

    $allowList = is_file($allowPath)
        ? array_values(array_filter((array) json_decode((string) file_get_contents($allowPath), true), 'is_string'))
        : [];

    $new = array_values(array_diff(array_keys($violations), $allowList));
    $stale = array_values(array_diff($allowList, array_keys($violations)));

    if ($new !== []) {
        fwrite(STDERR, 'Tenant-scope lint failed: a statement touches a tenant-scoped table without a branch_id predicate.' . PHP_EOL);
        foreach ($new as $key) {
            fwrite(STDERR, sprintf('  %s  (line %d)', $key, $violations[$key]['line']) . PHP_EOL);
        }
        fwrite(STDERR, PHP_EOL . 'Add the tenant predicate, or record a reviewed exception with --write-allow-list.' . PHP_EOL);
        exit(1);
    }

    if ($stale !== []) {
        fwrite(STDERR, 'Tenant-scope lint: allow-list entries no longer match a violation (remove them):' . PHP_EOL);
        foreach ($stale as $key) {
            fwrite(STDERR, '  ' . $key . PHP_EOL);
        }
        exit(1);
    }

    echo sprintf('Tenant-scope lint passed (%d reviewed exception%s).', count($allowList), count($allowList) === 1 ? '' : 's'), PHP_EOL;
    exit(0);
}
