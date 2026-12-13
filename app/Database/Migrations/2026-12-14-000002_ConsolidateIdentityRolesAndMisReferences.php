<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Phase 2 Panel Alignment:
 * 1. Create normalized `roles` table (16 SYNAPSE roles) and link `user_accounts` & `role_permissions` via `role_id` FK.
 * 2. Fold 1:1 `student_profiles`, `employee_profiles`, and `health_profiles` into `people`, then rename `people` -> `university_users`.
 * 3. Rename `users` -> `user_accounts` and enforce `UNIQUE(branch_id, person_id)` for exact 1 : 0..1 `authenticated identity`.
 * 4. Consolidate `mis_departments`, `mis_programs`, `mis_year_levels` -> `mis_references`.
 * 5. Drop redundant `api_token_families` (family metadata already lives on `api_tokens`).
 */
final class ConsolidateIdentityRolesAndMisReferences extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $this->createAndSeedRoles();
        $this->foldProfilesIntoPeople();
        $this->renamePeopleAndUsersAndLinkRoles();
        $this->consolidateMisReferences();
        $this->dropApiTokenFamilies();

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        throw new RuntimeException('Phase 2 identity/roles/MIS consolidation is forward-only.');
    }

    private function createAndSeedRoles(): void
    {
        $rolesTable = $this->db->prefixTable('roles');
        if (! $this->tableExistsRaw($rolesTable)) {
            $this->execRaw(sprintf(
                "CREATE TABLE %s (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `role_name` VARCHAR(50) NOT NULL,
                    `description` VARCHAR(255) NOT NULL DEFAULT '',
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_at` DATETIME NULL,
                    `updated_at` DATETIME NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_roles_name` (`role_name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                $this->db->protectIdentifiers($rolesTable)
            ));
        }

        $descriptions = [
            'superadmin'          => 'Platform Super Administrator',
            'clinic_admin'        => 'University Clinic Administrator / Head Nurse',
            'clinic_staff'        => 'University Clinic Nurse / Staff',
            'clinic_physician'    => 'University Clinic Physician',
            'clinic_intern'       => 'University Clinic Student Intern',
            'guidance_admin'      => 'Guidance Center Administrator',
            'guidance_supervisor' => 'Guidance Clinical Supervisor',
            'counsellor'          => 'Guidance Counselor',
            'guidance_intern'     => 'Guidance Student Intern',
            'bmg_admin'           => 'Buildings, Maintenance & Grounds Administrator',
            'facilities_op'       => 'BMG Facilities Operator',
            'bmg_intern'          => 'BMG Student Intern',
            'employee'            => 'University Employee / Faculty',
            'student'             => 'University Student',
            'audit_reader'        => 'Read-Only Audit Ledger Reviewer',
            'report_viewer'       => 'Aggregate Report Viewer',
        ];

        // Also include any distinct role present in existing users/role_permissions.
        $discovered = array_keys($descriptions);
        foreach (['users', 'user_accounts', 'role_permissions'] as $src) {
            $full = $this->db->prefixTable($src);
            if ($this->tableExistsRaw($full) && $this->columnExistsRaw($full, 'role')) {
                $rows = $this->db->query('SELECT DISTINCT `role` FROM ' . $this->db->protectIdentifiers($full) . ' WHERE `role` IS NOT NULL AND `role` <> ""')->getResultArray();
                foreach ($rows as $r) {
                    $discovered[] = (string) $r['role'];
                }
            }
        }
        $discovered = array_values(array_unique($discovered));
        sort($discovered);

        $now = date('Y-m-d H:i:s');
        foreach ($discovered as $roleName) {
            $exists = $this->db->table('roles')->where('role_name', $roleName)->get()->getRowArray();
            if ($exists === null) {
                $this->db->table('roles')->insert([
                    'role_name'   => $roleName,
                    'description' => $descriptions[$roleName] ?? ucwords(str_replace('_', ' ', $roleName)),
                    'is_active'   => 1,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);
            }
        }
    }

    private function foldProfilesIntoPeople(): void
    {
        $peopleTable = $this->tableExistsRaw($this->db->prefixTable('university_users'))
            ? $this->db->prefixTable('university_users')
            : $this->db->prefixTable('people');

        if (! $this->tableExistsRaw($peopleTable)) {
            return;
        }

        $columns = [
            'program'                        => 'VARCHAR(100) NULL',
            'year_level'                     => 'TINYINT(3) UNSIGNED NULL',
            'section'                        => 'VARCHAR(50) NULL',
            'department'                     => 'VARCHAR(100) NULL',
            'enrollment_type'                => "ENUM('new','continuing','transferee') NULL",
            'is_graduating'                  => 'TINYINT(3) UNSIGNED NULL',
            'position'                       => 'VARCHAR(100) NULL',
            'employment_status'              => 'VARCHAR(50) NULL',
            'is_teaching'                    => 'TINYINT(1) NULL',
            'blood_type'                     => 'VARCHAR(10) NULL',
            'allergies'                      => 'TEXT NULL',
            'chronic_conditions'             => 'TEXT NULL',
            'medical_history_notes'          => 'TEXT NULL',
            'surgical_history'               => 'TEXT NULL',
            'immunization_notes'             => 'TEXT NULL',
            'family_history'                 => 'TEXT NULL',
            'emergency_contact_name'         => 'VARCHAR(150) NULL',
            'emergency_contact_phone'        => 'VARCHAR(50) NULL',
            'emergency_contact_relationship' => 'VARCHAR(50) NULL',
        ];
        foreach ($columns as $col => $def) {
            if (! $this->columnExistsRaw($peopleTable, $col)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD COLUMN `%s` %s',
                    $this->db->protectIdentifiers($peopleTable),
                    $col,
                    $def
                ));
            }
        }

        $spTable = $this->db->prefixTable('student_profiles');
        if ($this->tableExistsRaw($spTable)) {
            $dup = (int) ($this->db->query(
                'SELECT COALESCE(MAX(c),0) AS m FROM (SELECT COUNT(*) c FROM ' . $this->db->protectIdentifiers($spTable) . ' GROUP BY person_id) t'
            )->getRowArray()['m'] ?? 0);
            if ($dup > 1) {
                throw new RuntimeException('Cannot fold student_profiles: multiple rows per person_id detected.');
            }
            $this->execRaw(sprintf(
                'UPDATE %s p INNER JOIN %s sp ON sp.person_id = p.id AND sp.branch_id = p.branch_id
                 SET p.program = sp.program,
                     p.year_level = sp.year_level,
                     p.section = sp.section,
                     p.department = COALESCE(p.department, sp.department),
                     p.enrollment_type = sp.enrollment_type,
                     p.is_graduating = sp.is_graduating',
                $this->db->protectIdentifiers($peopleTable),
                $this->db->protectIdentifiers($spTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($spTable));
        }

        $epTable = $this->db->prefixTable('employee_profiles');
        if ($this->tableExistsRaw($epTable)) {
            $dup = (int) ($this->db->query(
                'SELECT COALESCE(MAX(c),0) AS m FROM (SELECT COUNT(*) c FROM ' . $this->db->protectIdentifiers($epTable) . ' GROUP BY person_id) t'
            )->getRowArray()['m'] ?? 0);
            if ($dup > 1) {
                throw new RuntimeException('Cannot fold employee_profiles: multiple rows per person_id detected.');
            }
            $this->execRaw(sprintf(
                'UPDATE %s p INNER JOIN %s ep ON ep.person_id = p.id AND ep.branch_id = p.branch_id
                 SET p.department = COALESCE(ep.department, p.department),
                     p.position = ep.position,
                     p.employment_status = ep.employment_status,
                     p.is_teaching = ep.is_teaching',
                $this->db->protectIdentifiers($peopleTable),
                $this->db->protectIdentifiers($epTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($epTable));
        }

        $hpTable = $this->db->prefixTable('health_profiles');
        if ($this->tableExistsRaw($hpTable)) {
            $dup = (int) ($this->db->query(
                'SELECT COALESCE(MAX(c),0) AS m FROM (SELECT COUNT(*) c FROM ' . $this->db->protectIdentifiers($hpTable) . ' GROUP BY person_id) t'
            )->getRowArray()['m'] ?? 0);
            if ($dup > 1) {
                throw new RuntimeException('Cannot fold health_profiles: multiple rows per person_id detected.');
            }
            $this->execRaw(sprintf(
                'UPDATE %s p INNER JOIN %s hp ON hp.person_id = p.id AND hp.branch_id = p.branch_id
                 SET p.blood_type = hp.blood_type,
                     p.allergies = hp.allergies,
                     p.chronic_conditions = hp.chronic_conditions,
                     p.medical_history_notes = hp.medical_history_notes,
                     p.surgical_history = hp.surgical_history,
                     p.immunization_notes = hp.immunization_notes,
                     p.family_history = hp.family_history,
                     p.emergency_contact_name = hp.emergency_contact_name,
                     p.emergency_contact_phone = hp.emergency_contact_phone,
                     p.emergency_contact_relationship = hp.emergency_contact_relationship',
                $this->db->protectIdentifiers($peopleTable),
                $this->db->protectIdentifiers($hpTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($hpTable));
        }
    }

    private function renamePeopleAndUsersAndLinkRoles(): void
    {
        $peopleTable = $this->db->prefixTable('people');
        $uniUsersTable = $this->db->prefixTable('university_users');
        $usersTable = $this->db->prefixTable('users');
        $userAccTable = $this->db->prefixTable('user_accounts');
        $rolesTable = $this->db->prefixTable('roles');
        $rpTable = $this->db->prefixTable('role_permissions');

        // 1. Capture all FKs referencing `people` or `users` (or owned by them) before rename.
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
            $t = (string) $fk['TABLE_NAME'];
            $rt = (string) $fk['REFERENCED_TABLE_NAME'];
            if (in_array($t, [$peopleTable, $usersTable], true) || in_array($rt, [$peopleTable, $usersTable], true)) {
                $affectedFks[] = [
                    'table'       => $t,
                    'name'        => (string) $fk['CONSTRAINT_NAME'],
                    'ref_table'   => $rt,
                    'cols'        => explode(',', (string) $fk['cols']),
                    'ref_cols'    => explode(',', (string) $fk['ref_cols']),
                    'delete_rule' => (string) $fk['DELETE_RULE'],
                    'update_rule' => (string) $fk['UPDATE_RULE'],
                ];
            }
        }

        foreach ($affectedFks as $fk) {
            $this->execRaw(sprintf(
                'ALTER TABLE %s DROP FOREIGN KEY %s',
                $this->db->protectIdentifiers($fk['table']),
                $this->db->protectIdentifiers($fk['name'])
            ));
        }

        if ($this->tableExistsRaw($peopleTable) && ! $this->tableExistsRaw($uniUsersTable)) {
            $this->execRaw(sprintf(
                'RENAME TABLE %s TO %s',
                $this->db->protectIdentifiers($peopleTable),
                $this->db->protectIdentifiers($uniUsersTable)
            ));
        }

        if ($this->tableExistsRaw($usersTable) && ! $this->tableExistsRaw($userAccTable)) {
            $this->execRaw(sprintf(
                'RENAME TABLE %s TO %s',
                $this->db->protectIdentifiers($usersTable),
                $this->db->protectIdentifiers($userAccTable)
            ));
        }

        // Recreate every dropped FK targeting university_users / user_accounts.
        foreach ($affectedFks as $fk) {
            $newTable = match ($fk['table']) {
                $peopleTable => $uniUsersTable,
                $usersTable  => $userAccTable,
                default      => $fk['table'],
            };
            $newRefTable = match ($fk['ref_table']) {
                $peopleTable => $uniUsersTable,
                $usersTable  => $userAccTable,
                default      => $fk['ref_table'],
            };
            if ($this->constraintExistsRaw($newTable, $fk['name'])) {
                continue;
            }
            $colsSql = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $fk['cols']));
            $refColsSql = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $fk['ref_cols']));
            $this->execRaw(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s',
                $this->db->protectIdentifiers($newTable),
                $this->db->protectIdentifiers($fk['name']),
                $colsSql,
                $this->db->protectIdentifiers($newRefTable),
                $refColsSql,
                $fk['delete_rule'],
                $fk['update_rule']
            ));
        }

        // Link `user_accounts.role_id` -> `roles.id` + enforce UNIQUE(branch_id, person_id) for 1:0..1 authenticated identity.
        if ($this->tableExistsRaw($userAccTable)) {
            if (! $this->columnExistsRaw($userAccTable, 'role_id')) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD COLUMN `role_id` INT(10) UNSIGNED NULL AFTER `role`',
                    $this->db->protectIdentifiers($userAccTable)
                ));
            }
            $this->execRaw(sprintf(
                'UPDATE %s ua INNER JOIN %s r ON r.role_name = CAST(ua.role AS CHAR) COLLATE utf8mb4_unicode_ci
                 SET ua.role_id = r.id WHERE ua.role_id IS NULL',
                $this->db->protectIdentifiers($userAccTable),
                $this->db->protectIdentifiers($rolesTable)
            ));
            $this->execRaw(sprintf(
                'ALTER TABLE %s MODIFY COLUMN `role_id` INT(10) UNSIGNED NOT NULL',
                $this->db->protectIdentifiers($userAccTable)
            ));
            $fkRole = $this->constraintName('fk_user_accounts_role');
            if (! $this->constraintExistsRaw($userAccTable, $fkRole)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (`role_id`) REFERENCES %s (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT',
                    $this->db->protectIdentifiers($userAccTable),
                    $this->db->protectIdentifiers($fkRole),
                    $this->db->protectIdentifiers($rolesTable)
                ));
            }
            $uqAuthId = $this->constraintName('uq_user_accounts_branch_person');
            if (! $this->hasIndexRaw($userAccTable, $uqAuthId)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD UNIQUE KEY %s (`branch_id`, `person_id`)',
                    $this->db->protectIdentifiers($userAccTable),
                    $this->db->protectIdentifiers($uqAuthId)
                ));
            }

            // Sync triggers keeping `role` and `role_id` always in lockstep.
            $tBi = $this->constraintName('trg_user_accounts_role_bi');
            $tBu = $this->constraintName('trg_user_accounts_role_bu');
            $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($tBi));
            $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($tBu));
            $this->execRaw(sprintf(
                "CREATE TRIGGER %s BEFORE INSERT ON %s FOR EACH ROW
                 BEGIN
                   IF (NEW.role_id IS NULL OR NEW.role_id = 0) AND NEW.role IS NOT NULL AND NEW.role <> '' THEN
                     SET NEW.role_id = (SELECT id FROM %s WHERE role_name = CAST(NEW.role AS CHAR) COLLATE utf8mb4_unicode_ci LIMIT 1);
                   ELSEIF NEW.role_id IS NOT NULL AND (NEW.role IS NULL OR NEW.role = '') THEN
                     SET NEW.role = (SELECT role_name FROM %s WHERE id = NEW.role_id LIMIT 1);
                   END IF;
                 END",
                $this->db->protectIdentifiers($tBi),
                $this->db->protectIdentifiers($userAccTable),
                $this->db->protectIdentifiers($rolesTable),
                $this->db->protectIdentifiers($rolesTable)
            ));
            $this->execRaw(sprintf(
                "CREATE TRIGGER %s BEFORE UPDATE ON %s FOR EACH ROW
                 BEGIN
                   IF NEW.role <> OLD.role AND NEW.role_id = OLD.role_id THEN
                     SET NEW.role_id = (SELECT id FROM %s WHERE role_name = CAST(NEW.role AS CHAR) COLLATE utf8mb4_unicode_ci LIMIT 1);
                   ELSEIF NEW.role_id <> OLD.role_id AND NEW.role = OLD.role THEN
                     SET NEW.role = (SELECT role_name FROM %s WHERE id = NEW.role_id LIMIT 1);
                   END IF;
                 END",
                $this->db->protectIdentifiers($tBu),
                $this->db->protectIdentifiers($userAccTable),
                $this->db->protectIdentifiers($rolesTable),
                $this->db->protectIdentifiers($rolesTable)
            ));
        }

        // Link `role_permissions.role_id` -> `roles.id` with auto-sync trigger.
        if ($this->tableExistsRaw($rpTable)) {
            if (! $this->columnExistsRaw($rpTable, 'role_id')) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD COLUMN `role_id` INT(10) UNSIGNED NULL FIRST',
                    $this->db->protectIdentifiers($rpTable)
                ));
            }
            $this->execRaw(sprintf(
                'UPDATE %s rp INNER JOIN %s r ON r.role_name = CAST(rp.role AS CHAR) COLLATE utf8mb4_unicode_ci
                 SET rp.role_id = r.id WHERE rp.role_id IS NULL',
                $this->db->protectIdentifiers($rpTable),
                $this->db->protectIdentifiers($rolesTable)
            ));
            $this->execRaw(sprintf(
                'ALTER TABLE %s MODIFY COLUMN `role_id` INT(10) UNSIGNED NOT NULL',
                $this->db->protectIdentifiers($rpTable)
            ));
            $fkRp = $this->constraintName('fk_role_permissions_role');
            if (! $this->constraintExistsRaw($rpTable, $fkRp)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (`role_id`) REFERENCES %s (`id`) ON DELETE CASCADE ON UPDATE RESTRICT',
                    $this->db->protectIdentifiers($rpTable),
                    $this->db->protectIdentifiers($fkRp),
                    $this->db->protectIdentifiers($rolesTable)
                ));
            }
            $tRp = $this->constraintName('trg_role_permissions_role_bi');
            $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($tRp));
            $this->execRaw(sprintf(
                "CREATE TRIGGER %s BEFORE INSERT ON %s FOR EACH ROW
                 BEGIN
                   IF (NEW.role_id IS NULL OR NEW.role_id = 0) AND NEW.role IS NOT NULL THEN
                     SET NEW.role_id = (SELECT id FROM %s WHERE role_name = CAST(NEW.role AS CHAR) COLLATE utf8mb4_unicode_ci LIMIT 1);
                   ELSEIF NEW.role_id IS NOT NULL AND (NEW.role IS NULL OR NEW.role = '') THEN
                     SET NEW.role = (SELECT role_name FROM %s WHERE id = NEW.role_id LIMIT 1);
                   END IF;
                 END",
                $this->db->protectIdentifiers($tRp),
                $this->db->protectIdentifiers($rpTable),
                $this->db->protectIdentifiers($rolesTable),
                $this->db->protectIdentifiers($rolesTable)
            ));
        }
    }

    private function consolidateMisReferences(): void
    {
        $misRef = $this->db->prefixTable('mis_references');
        $branchesTable = $this->db->prefixTable('branches');
        if (! $this->tableExistsRaw($misRef)) {
            $fkBranch = $this->constraintName('fk_mis_references_branch');
            $this->execRaw(sprintf(
                "CREATE TABLE %s (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `branch_id` INT(10) UNSIGNED NOT NULL DEFAULT 1,
                    `kind` ENUM('department','program','year_level') NOT NULL,
                    `code` VARCHAR(50) NOT NULL,
                    `name` VARCHAR(150) NOT NULL,
                    `department_code` VARCHAR(50) NULL,
                    `synced_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_mis_ref_branch_kind_code` (`branch_id`, `kind`, `code`),
                    KEY `idx_mis_ref_branch_kind` (`branch_id`, `kind`),
                    CONSTRAINT %s FOREIGN KEY (`branch_id`) REFERENCES %s (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                $this->db->protectIdentifiers($misRef),
                $this->db->protectIdentifiers($fkBranch),
                $this->db->protectIdentifiers($branchesTable)
            ));
        }

        // Drop incoming FK from mis_programs -> mis_departments first if present.
        $progTable = $this->db->prefixTable('mis_programs');
        $deptTable = $this->db->prefixTable('mis_departments');
        $ylTable = $this->db->prefixTable('mis_year_levels');

        if ($this->tableExistsRaw($deptTable)) {
            $this->execRaw(sprintf(
                "INSERT IGNORE INTO %s (branch_id, kind, code, name, department_code, synced_at)
                 SELECT branch_id, 'department', code, name, NULL, synced_at FROM %s",
                $this->db->protectIdentifiers($misRef),
                $this->db->protectIdentifiers($deptTable)
            ));
        }
        if ($this->tableExistsRaw($progTable)) {
            $this->execRaw(sprintf(
                "INSERT IGNORE INTO %s (branch_id, kind, code, name, department_code, synced_at)
                 SELECT branch_id, 'program', code, name, department_code, synced_at FROM %s",
                $this->db->protectIdentifiers($misRef),
                $this->db->protectIdentifiers($progTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($progTable));
        }
        if ($this->tableExistsRaw($deptTable)) {
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($deptTable));
        }
        if ($this->tableExistsRaw($ylTable)) {
            $this->execRaw(sprintf(
                "INSERT IGNORE INTO %s (branch_id, kind, code, name, department_code, synced_at)
                 SELECT branch_id, 'year_level', code, name, NULL, synced_at FROM %s",
                $this->db->protectIdentifiers($misRef),
                $this->db->protectIdentifiers($ylTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($ylTable));
        }
    }

    private function dropApiTokenFamilies(): void
    {
        $famTable = $this->db->prefixTable('api_token_families');
        if (! $this->tableExistsRaw($famTable)) {
            return;
        }
        $rows = $this->db->query(
            'SELECT DISTINCT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ?',
            [$famTable]
        )->getResultArray();
        foreach ($rows as $r) {
            $this->execRaw(sprintf(
                'ALTER TABLE %s DROP FOREIGN KEY %s',
                $this->db->protectIdentifiers((string) $r['TABLE_NAME']),
                $this->db->protectIdentifiers((string) $r['CONSTRAINT_NAME'])
            ));
        }
        $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($famTable));
    }

    private function execRaw(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            $err = $this->db->error();
            throw new RuntimeException('Phase 2 migration SQL failed: ' . ($err['message'] ?? 'unknown error') . ' | SQL: ' . $sql);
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
        return $this->db->query(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        )->getRowArray() !== null;
    }

    private function columnExistsRaw(string $table, string $column): bool
    {
        return $this->db->query(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [$table, $column]
        )->getRowArray() !== null;
    }

    private function constraintExistsRaw(string $table, string $constraint): bool
    {
        return $this->db->query(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1',
            [$table, $constraint]
        )->getRowArray() !== null;
    }

    private function hasIndexRaw(string $table, string $index): bool
    {
        return $this->db->query(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $index]
        )->getRowArray() !== null;
    }
}
