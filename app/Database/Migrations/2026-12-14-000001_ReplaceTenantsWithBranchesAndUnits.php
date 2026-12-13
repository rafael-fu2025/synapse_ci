<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Phase 1 Panel Alignment:
 * 1. Eradicate `tenants` / `tenant_id` across the entire database:
 *    - Rename `tenants` -> `branches`
 *    - Rename every `tenant_id` column across all tables -> `branch_id`
 *    - Preserve and recreate every Foreign Key constraint cleanly with `branches` / `branch_id`
 * 2. Create normalized `units` table (`clinic`, `guidance`, `bmg`) per branch and link core
 *    cross-unit operational tables via `unit_id` (or `service_unit_id` on `bmg_units`) with
 *    automatic insert/update sync triggers so existing queries remain 100% compatible.
 */
final class ReplaceTenantsWithBranchesAndUnits extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $this->sanitizeZeroDates();
        $this->renameTenantsToBranches();
        $this->createUnitsTableAndLinkCoreTables();

        $this->db->resetDataCache();
    }

    private function sanitizeZeroDates(): void
    {
        $ep = $this->db->prefixTable('employee_profiles');
        if (! $this->tableExistsRaw($ep)) {
            return;
        }
        $prevMode = (string) ($this->db->query('SELECT @@SESSION.sql_mode AS m')->getRowArray()['m'] ?? '');
        $this->execRaw("SET SESSION sql_mode = ''");
        try {
            $q = $this->db->protectIdentifiers($ep);
            $this->execRaw("UPDATE {$q} SET `created_at` = '2026-10-14 00:00:00' WHERE CAST(`created_at` AS CHAR) = '0000-00-00 00:00:00'");
            $this->execRaw("UPDATE {$q} SET `updated_at` = '2026-10-14 00:00:00' WHERE CAST(`updated_at` AS CHAR) = '0000-00-00 00:00:00'");
        } finally {
            if ($prevMode !== '') {
                $this->execRaw('SET SESSION sql_mode = ' . $this->db->escape($prevMode));
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Phase 1 branches/units migration is forward-only.');
    }

    private function renameTenantsToBranches(): void
    {
        $prefix = $this->db->getPrefix();
        $tenantsTable = $this->db->prefixTable('tenants');
        $branchesTable = $this->db->prefixTable('branches');

        // 1. Capture every FK in the current schema that touches `tenants` or `tenant_id`.
        $fkRows = $this->db->query(
            "SELECT
                kcu.TABLE_NAME,
                kcu.CONSTRAINT_NAME,
                kcu.REFERENCED_TABLE_NAME,
                GROUP_CONCAT(kcu.COLUMN_NAME ORDER BY kcu.ORDINAL_POSITION SEPARATOR ',') AS cols,
                GROUP_CONCAT(kcu.REFERENCED_COLUMN_NAME ORDER BY kcu.ORDINAL_POSITION SEPARATOR ',') AS ref_cols,
                rc.DELETE_RULE,
                rc.UPDATE_RULE
             FROM information_schema.KEY_COLUMN_USAGE kcu
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA
              AND rc.TABLE_NAME = kcu.TABLE_NAME
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE kcu.TABLE_SCHEMA = DATABASE()
               AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
             GROUP BY kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.REFERENCED_TABLE_NAME, rc.DELETE_RULE, rc.UPDATE_RULE"
        )->getResultArray();

        $affectedFks = [];
        foreach ($fkRows as $fk) {
            $cols = explode(',', (string) $fk['cols']);
            $refCols = explode(',', (string) $fk['ref_cols']);
            $touchesTenant = ((string) $fk['TABLE_NAME'] === $tenantsTable)
                || ((string) $fk['REFERENCED_TABLE_NAME'] === $tenantsTable)
                || in_array('tenant_id', $cols, true)
                || in_array('tenant_id', $refCols, true);

            if ($touchesTenant) {
                $affectedFks[] = [
                    'table'       => (string) $fk['TABLE_NAME'],
                    'name'        => (string) $fk['CONSTRAINT_NAME'],
                    'ref_table'   => (string) $fk['REFERENCED_TABLE_NAME'],
                    'cols'        => $cols,
                    'ref_cols'    => $refCols,
                    'delete_rule' => (string) $fk['DELETE_RULE'],
                    'update_rule' => (string) $fk['UPDATE_RULE'],
                ];
            }
        }

        // 2. Drop all affected FKs cleanly before renaming table & columns.
        foreach ($affectedFks as $fk) {
            $this->execRaw(sprintf(
                'ALTER TABLE %s DROP FOREIGN KEY %s',
                $this->db->protectIdentifiers($fk['table']),
                $this->db->protectIdentifiers($fk['name'])
            ));
        }

        // 3. Rename `tenants` -> `branches` if still present.
        if ($this->tableExistsRaw($tenantsTable) && ! $this->tableExistsRaw($branchesTable)) {
            $this->execRaw(sprintf(
                'RENAME TABLE %s TO %s',
                $this->db->protectIdentifiers($tenantsTable),
                $this->db->protectIdentifiers($branchesTable)
            ));
        }

        // 4. Rename every `tenant_id` column across all base tables to `branch_id` preserving exact definition.
        $colRows = $this->db->query(
            "SELECT c.TABLE_NAME, c.COLUMN_TYPE, c.IS_NULLABLE, c.COLUMN_DEFAULT, c.EXTRA
             FROM information_schema.COLUMNS c
             INNER JOIN information_schema.TABLES t
               ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
             WHERE c.TABLE_SCHEMA = DATABASE()
               AND t.TABLE_TYPE = 'BASE TABLE'
               AND c.COLUMN_NAME = 'tenant_id'
             ORDER BY c.TABLE_NAME ASC"
        )->getResultArray();

        foreach ($colRows as $col) {
            $tbl = (string) $col['TABLE_NAME'];
            $type = (string) $col['COLUMN_TYPE'];
            $nullSql = ((string) $col['IS_NULLABLE'] === 'YES') ? 'NULL' : 'NOT NULL';
            $defaultSql = '';
            if ($col['COLUMN_DEFAULT'] !== null) {
                $def = (string) $col['COLUMN_DEFAULT'];
                $defaultSql = is_numeric($def) ? " DEFAULT {$def}" : " DEFAULT " . $this->db->escape($def);
            } elseif ((string) $col['IS_NULLABLE'] === 'YES') {
                $defaultSql = ' DEFAULT NULL';
            }
            $extra = trim((string) ($col['EXTRA'] ?? ''));
            $extraSql = $extra !== '' ? ' ' . $extra : '';

            $this->execRaw(sprintf(
                'ALTER TABLE %s CHANGE COLUMN `tenant_id` `branch_id` %s %s%s%s',
                $this->db->protectIdentifiers($tbl),
                $type,
                $nullSql,
                $defaultSql,
                $extraSql
            ));
        }

        // 5. Recreate every dropped FK with updated table/column/constraint names.
        foreach ($affectedFks as $fk) {
            $newTable = ($fk['table'] === $tenantsTable) ? $branchesTable : $fk['table'];
            $newRefTable = ($fk['ref_table'] === $tenantsTable) ? $branchesTable : $fk['ref_table'];
            $newCols = array_map(static fn (string $c): string => $c === 'tenant_id' ? 'branch_id' : $c, $fk['cols']);
            $newRefCols = array_map(static fn (string $c): string => $c === 'tenant_id' ? 'branch_id' : $c, $fk['ref_cols']);
            $newName = substr(str_replace(['tenants', 'tenant'], ['branches', 'branch'], $fk['name']), 0, 64);

            // Guard against colliding constraint name if already recreated.
            if ($this->constraintExistsRaw($newTable, $newName)) {
                continue;
            }

            $colsSql = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $newCols));
            $refColsSql = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $newRefCols));

            $this->execRaw(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s',
                $this->db->protectIdentifiers($newTable),
                $this->db->protectIdentifiers($newName),
                $colsSql,
                $this->db->protectIdentifiers($newRefTable),
                $refColsSql,
                $fk['delete_rule'],
                $fk['update_rule']
            ));
        }

        // Ensure `branches` has no stale `tenant` index name if needed (keep PK/slug UK intact).
        unset($prefix);
    }

    private function createUnitsTableAndLinkCoreTables(): void
    {
        $unitsTable = $this->db->prefixTable('units');
        $branchesTable = $this->db->prefixTable('branches');

        if (! $this->tableExistsRaw($unitsTable)) {
            $fkBranch = $this->constraintName('fk_units_branch');
            $this->execRaw(sprintf(
                "CREATE TABLE %s (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `branch_id` INT(10) UNSIGNED NOT NULL DEFAULT 1,
                    `code` ENUM('clinic','guidance','bmg') NOT NULL,
                    `name` VARCHAR(100) NOT NULL,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_at` DATETIME NULL,
                    `updated_at` DATETIME NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_units_branch_code` (`branch_id`, `code`),
                    UNIQUE KEY `uq_units_branch_id` (`branch_id`, `id`),
                    CONSTRAINT %s FOREIGN KEY (`branch_id`) REFERENCES %s (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                $this->db->protectIdentifiers($unitsTable),
                $this->db->protectIdentifiers($fkBranch),
                $this->db->protectIdentifiers($branchesTable)
            ));
        }

        // Seed the 3 campus service units for every branch present in `branches`.
        $now = date('Y-m-d H:i:s');
        $branches = $this->db->table('branches')->select('id')->get()->getResultArray();
        $unitDefs = [
            ['code' => 'clinic',   'name' => 'University Clinic'],
            ['code' => 'guidance', 'name' => 'Guidance & Counseling Center'],
            ['code' => 'bmg',      'name' => 'Buildings, Maintenance & Grounds'],
        ];
        foreach ($branches as $branch) {
            $branchId = (int) $branch['id'];
            foreach ($unitDefs as $def) {
                $exists = $this->db->table('units')
                    ->where('branch_id', $branchId)
                    ->where('code', $def['code'])
                    ->get()
                    ->getRowArray();
                if ($exists === null) {
                    $this->db->table('units')->insert([
                        'branch_id'  => $branchId,
                        'code'       => $def['code'],
                        'name'       => $def['name'],
                        'is_active'  => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        // Link core cross-unit tables with `unit_id` FK -> units(branch_id, id) + auto-sync triggers.
        $unitCodeTables = [
            'appointments'     => 'fk_appt_unit',
            'queue_entries'    => 'fk_queue_unit',
            'department_staff' => 'fk_dept_staff_unit',
            'announcements'    => 'fk_ann_unit',
            'team_tasks'       => 'fk_team_tasks_unit',
        ];

        foreach ($unitCodeTables as $baseTable => $fkBase) {
            $fullTable = $this->db->prefixTable($baseTable);
            if (! $this->tableExistsRaw($fullTable)) {
                continue;
            }
            if (! $this->columnExistsRaw($fullTable, 'unit_id')) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD COLUMN `unit_id` INT(10) UNSIGNED NULL AFTER `branch_id`',
                    $this->db->protectIdentifiers($fullTable)
                ));
            }
            $this->execRaw(sprintf(
                'UPDATE %s t
                 INNER JOIN %s u ON u.branch_id = t.branch_id AND u.code = CAST(t.unit AS CHAR) COLLATE utf8mb4_unicode_ci
                 SET t.unit_id = u.id
                 WHERE t.unit_id IS NULL',
                $this->db->protectIdentifiers($fullTable),
                $this->db->protectIdentifiers($unitsTable)
            ));
            $fkName = $this->constraintName($fkBase);
            if (! $this->constraintExistsRaw($fullTable, $fkName)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (`branch_id`, `unit_id`) REFERENCES %s (`branch_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT',
                    $this->db->protectIdentifiers($fullTable),
                    $this->db->protectIdentifiers($fkName),
                    $this->db->protectIdentifiers($unitsTable)
                ));
            }

            // Auto-sync trigger so legacy inserts specifying only `unit` populate `unit_id` automatically.
            $trigBi = $this->constraintName('trg_' . $baseTable . '_sync_unit_bi');
            $trigBu = $this->constraintName('trg_' . $baseTable . '_sync_unit_bu');
            $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($trigBi));
            $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($trigBu));
            $this->execRaw(sprintf(
                "CREATE TRIGGER %s BEFORE INSERT ON %s FOR EACH ROW
                 BEGIN
                   IF NEW.unit_id IS NULL AND NEW.unit IS NOT NULL THEN
                     SET NEW.unit_id = (SELECT id FROM %s WHERE branch_id = NEW.branch_id AND code = CAST(NEW.unit AS CHAR) COLLATE utf8mb4_unicode_ci LIMIT 1);
                   END IF;
                 END",
                $this->db->protectIdentifiers($trigBi),
                $this->db->protectIdentifiers($fullTable),
                $this->db->protectIdentifiers($unitsTable)
            ));
            $this->execRaw(sprintf(
                "CREATE TRIGGER %s BEFORE UPDATE ON %s FOR EACH ROW
                 BEGIN
                   IF NEW.unit IS NOT NULL AND (NEW.unit_id IS NULL OR NEW.unit <> OLD.unit) THEN
                     SET NEW.unit_id = (SELECT id FROM %s WHERE branch_id = NEW.branch_id AND code = CAST(NEW.unit AS CHAR) COLLATE utf8mb4_unicode_ci LIMIT 1);
                   END IF;
                 END",
                $this->db->protectIdentifiers($trigBu),
                $this->db->protectIdentifiers($fullTable),
                $this->db->protectIdentifiers($unitsTable)
            ));
        }

        // Link `bmg_units` to `units` ('bmg') via `service_unit_id`.
        $bmgUnitsTable = $this->db->prefixTable('bmg_units');
        if ($this->tableExistsRaw($bmgUnitsTable)) {
            if (! $this->columnExistsRaw($bmgUnitsTable, 'service_unit_id')) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD COLUMN `service_unit_id` INT(10) UNSIGNED NULL AFTER `branch_id`',
                    $this->db->protectIdentifiers($bmgUnitsTable)
                ));
            }
            $this->execRaw(sprintf(
                "UPDATE %s b
                 INNER JOIN %s u ON u.branch_id = b.branch_id AND u.code = 'bmg'
                 SET b.service_unit_id = u.id
                 WHERE b.service_unit_id IS NULL",
                $this->db->protectIdentifiers($bmgUnitsTable),
                $this->db->protectIdentifiers($unitsTable)
            ));
            $fkBmg = $this->constraintName('fk_bmg_units_service_unit');
            if (! $this->constraintExistsRaw($bmgUnitsTable, $fkBmg)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (`branch_id`, `service_unit_id`) REFERENCES %s (`branch_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT',
                    $this->db->protectIdentifiers($bmgUnitsTable),
                    $this->db->protectIdentifiers($fkBmg),
                    $this->db->protectIdentifiers($unitsTable)
                ));
            }
        }
    }

    private function execRaw(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            $err = $this->db->error();
            throw new RuntimeException('Phase 1 migration SQL failed: ' . ($err['message'] ?? 'unknown error') . ' | SQL: ' . $sql);
        }
    }

    private function constraintName(string $base): string
    {
        $prefix = $this->db->getPrefix();
        $name = $prefix !== '' ? $prefix . $base : $base;
        return substr($name, 0, 64);
    }

    private function tableExistsRaw(string $table): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        )->getRowArray();
        return $row !== null;
    }

    private function columnExistsRaw(string $table, string $column): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [$table, $column]
        )->getRowArray();
        return $row !== null;
    }

    private function constraintExistsRaw(string $table, string $constraint): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1',
            [$table, $constraint]
        )->getRowArray();
        return $row !== null;
    }
}
