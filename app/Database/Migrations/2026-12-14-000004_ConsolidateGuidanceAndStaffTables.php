<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Phase 4 Panel Alignment (Guidance & Staff Consolidation: -12 tables):
 * 1. Merge `department_staff` + `guidance_practitioner_profiles` + `guidance_practitioner_scopes`
 *    + `student_intern_placements` -> `unit_staff`.
 * 2. Merge `guidance_intake_referrals` -> `referrals` (`referral_scope = 'guidance_intake'`).
 * 3. Merge `guidance_supervision_assignments` -> `guidance_case_assignments` (`assignment_scope = 'supervision'`).
 * 4. Fold `guidance_form_definition_revisions` -> `guidance_form_definitions`.
 * 5. Fold `guidance_consent_receipts` + `guidance_document_issuances` -> `guidance_form_instances`.
 * 6. Fold `guidance_form_attestations` -> `guidance_form_revisions`.
 * 7. Fold `guidance_safety_escalations` -> `guidance_safety_assessments`.
 * 8. Fold `guidance_evaluation_tokens` + `guidance_service_evaluation_ratings` -> `guidance_service_evaluations`.
 */
final class ConsolidateGuidanceAndStaffTables extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $this->consolidateUnitStaff();
        $this->consolidateReferrals();
        $this->consolidateCaseAssignments();
        $this->consolidateFormDefinitions();
        $this->consolidateFormInstances();
        $this->consolidateFormRevisions();
        $this->consolidateSafetyAssessments();
        $this->consolidateServiceEvaluations();

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        throw new RuntimeException('Phase 4 guidance/staff consolidation is forward-only.');
    }

    private function consolidateUnitStaff(): void
    {
        $dsTable = $this->db->prefixTable('department_staff');
        $usTable = $this->db->prefixTable('unit_staff');
        $gppTable = $this->db->prefixTable('guidance_practitioner_profiles');
        $gpsTable = $this->db->prefixTable('guidance_practitioner_scopes');
        $sipTable = $this->db->prefixTable('student_intern_placements');

        // Drop triggers on department_staff before rename.
        $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($this->constraintName('trg_department_staff_sync_unit_bi')));
        $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($this->constraintName('trg_department_staff_sync_unit_bu')));

        if ($this->tableExistsRaw($dsTable) && ! $this->tableExistsRaw($usTable)) {
            $fks = $this->captureFksFor([$dsTable]);
            $this->dropFks($fks);
            $this->execRaw(sprintf('RENAME TABLE %s TO %s', $this->db->protectIdentifiers($dsTable), $this->db->protectIdentifiers($usTable)));
            $this->recreateFks($fks, [$dsTable => $usTable]);
        }
        if (! $this->tableExistsRaw($usTable)) {
            return;
        }

        // Relax composite (branch_id, unit, staff_assignment_id) FKs referencing unit_staff(branch_id, unit, id)
        // to (branch_id, staff_assignment_id) -> unit_staff(branch_id, id) so unit_staff.unit can hold 'bmg' interns too.
        $incomingUnitFks = $this->db->query(
            "SELECT kcu.TABLE_NAME, kcu.CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE kcu
             WHERE kcu.TABLE_SCHEMA = DATABASE()
               AND kcu.REFERENCED_TABLE_NAME = ?
               AND kcu.REFERENCED_COLUMN_NAME = 'unit'",
            [$usTable]
        )->getResultArray();
        $rewrittenStaffFks = [];
        foreach ($incomingUnitFks as $row) {
            $childTable = (string) $row['TABLE_NAME'];
            $fkName = (string) $row['CONSTRAINT_NAME'];
            $this->execRaw(sprintf('ALTER TABLE %s DROP FOREIGN KEY %s', $this->db->protectIdentifiers($childTable), $this->db->protectIdentifiers($fkName)));
            $rewrittenStaffFks[] = [$childTable, $fkName];
        }

        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `person_id` BIGINT(20) UNSIGNED NULL,
             MODIFY COLUMN `unit` VARCHAR(20) NOT NULL DEFAULT 'clinic',
             MODIFY COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'active'",
            $this->db->protectIdentifiers($usTable)
        ));

        foreach ($rewrittenStaffFks as [$childTable, $fkName]) {
            $idxName = $this->constraintName('idx_' . $childTable . '_branch_staff_asgn');
            $idxExists = $this->db->query(
                'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
                [$childTable, $idxName]
            )->getRowArray();
            if ($idxExists === null) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD KEY %s (`branch_id`, `staff_assignment_id`)', $this->db->protectIdentifiers($childTable), $this->db->protectIdentifiers($idxName)));
            }
            $this->execRaw(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (`branch_id`, `staff_assignment_id`) REFERENCES %s (`branch_id`, `id`)',
                $this->db->protectIdentifiers($childTable),
                $this->db->protectIdentifiers($fkName),
                $this->db->protectIdentifiers($usTable)
            ));
        }

        $cols = [
            'staff_kind'            => "ENUM('staff','practitioner','intern') NOT NULL DEFAULT 'staff' AFTER `branch_id`",
            'user_id'               => 'BIGINT(20) UNSIGNED NULL AFTER `person_id`',
            // Practitioner columns
            'credential_tier'       => "ENUM('counselor_associate','licensed_counselor','guidance_supervisor','qualified_assessor') NULL",
            'license_number'        => 'VARCHAR(64) NULL',
            'credential_expiry'     => 'DATE NULL',
            'professional_standing' => "ENUM('active','suspended','lapsed') NULL",
            'service_scope_json'    => 'LONGTEXT NULL',
            'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
            // Intern placement columns
            'intern_role'           => 'VARCHAR(32) NULL',
            'supervisor_user_id'    => 'BIGINT(20) UNSIGNED NULL',
            'starts_at'             => 'DATETIME NULL',
            'ends_at'               => 'DATETIME NULL',
            'academic_term'         => 'VARCHAR(64) NULL',
            'assignment_reason'     => 'VARCHAR(500) NULL',
            'activated_at'          => 'DATETIME NULL',
            'ended_at'              => 'DATETIME NULL',
            'revoked_by_user_id'    => 'BIGINT(20) UNSIGNED NULL',
            'revoke_reason'         => 'VARCHAR(500) NULL',
            'created_by_user_id'    => 'BIGINT(20) UNSIGNED NULL',
            'updated_by_user_id'    => 'BIGINT(20) UNSIGNED NULL',
            'version'               => 'INT(10) UNSIGNED NOT NULL DEFAULT 1',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($usTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($usTable), $col, $def));
            }
        }

        // Ensure a non-unique index on (branch_id, person_id) exists before dropping the unique index used by department_staff_ibfk_2.
        $bpIdx = $this->constraintName('idx_unit_staff_branch_person');
        $bpExists = $this->db->query(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$usTable, $bpIdx]
        )->getRowArray();
        if ($bpExists === null) {
            $this->execRaw(sprintf('ALTER TABLE %s ADD KEY %s (`branch_id`, `person_id`)', $this->db->protectIdentifiers($usTable), $this->db->protectIdentifiers($bpIdx)));
        }

        // Drop unique constraint on (branch_id, person_id, unit) if present so a person can have staff + practitioner rows cleanly.
        $uqRows = $this->db->query(
            "SELECT INDEX_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'
             GROUP BY INDEX_NAME
             HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') IN ('branch_id,person_id,unit','person_id,unit')",
            [$usTable]
        )->getResultArray();
        foreach ($uqRows as $uq) {
            $this->execRaw(sprintf('ALTER TABLE %s DROP INDEX %s', $this->db->protectIdentifiers($usTable), $this->db->protectIdentifiers((string) $uq['INDEX_NAME'])));
        }

        // Fold guidance_practitioner_scopes + guidance_practitioner_profiles -> unit_staff.
        if ($this->tableExistsRaw($gpsTable)) {
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($gpsTable));
        }
        if ($this->tableExistsRaw($gppTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, staff_kind, unit, person_id, user_id, status, credential_tier, license_number, credential_expiry, professional_standing, service_scope_json, is_active, created_at, updated_at)
                 SELECT branch_id, 'practitioner', 'guidance', person_id, user_id, IF(is_active = 1, 'active', 'inactive'), credential_tier, license_number, credential_expiry, professional_standing, service_scope_json, is_active, created_at, updated_at
                 FROM %s",
                $this->db->protectIdentifiers($usTable),
                $this->db->protectIdentifiers($gppTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($gppTable));
        }

        // Fold student_intern_placements -> unit_staff.
        if ($this->tableExistsRaw($sipTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, staff_kind, unit, person_id, user_id, intern_role, supervisor_user_id, status, starts_at, ends_at, academic_term, assignment_reason, activated_at, ended_at, revoked_by_user_id, revoke_reason, created_by_user_id, updated_by_user_id, version, is_active, created_at, updated_at)
                 SELECT branch_id, 'intern', unit, person_id, user_id, intern_role, supervisor_user_id, status, starts_at, ends_at, academic_term, assignment_reason, activated_at, ended_at, revoked_by_user_id, revoke_reason, created_by_user_id, updated_by_user_id, version, IF(status = 'active', 1, 0), COALESCE(created_at, NOW()), COALESCE(updated_at, NOW())
                 FROM %s",
                $this->db->protectIdentifiers($usTable),
                $this->db->protectIdentifiers($sipTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($sipTable));
        }

        // Backfill unit_id on all new rows in unit_staff.
        $unitsTable = $this->db->prefixTable('units');
        $this->execRaw(sprintf(
            'UPDATE %s t INNER JOIN %s u ON u.branch_id = t.branch_id AND u.code = CAST(t.unit AS CHAR) COLLATE utf8mb4_unicode_ci
             SET t.unit_id = u.id WHERE t.unit_id IS NULL',
            $this->db->protectIdentifiers($usTable),
            $this->db->protectIdentifiers($unitsTable)
        ));

        // Recreate unit_id sync triggers on unit_staff.
        $biTrig = $this->constraintName('trg_unit_staff_sync_unit_bi');
        $buTrig = $this->constraintName('trg_unit_staff_sync_unit_bu');
        $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($biTrig));
        $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($buTrig));
        $this->execRaw(sprintf(
            "CREATE TRIGGER %s BEFORE INSERT ON %s FOR EACH ROW
             BEGIN
               IF NEW.unit_id IS NULL AND NEW.unit IS NOT NULL THEN
                 SET NEW.unit_id = (SELECT u.id FROM %s u WHERE u.branch_id = NEW.branch_id AND u.code = CAST(NEW.unit AS CHAR) COLLATE utf8mb4_unicode_ci LIMIT 1);
               END IF;
             END",
            $this->db->protectIdentifiers($biTrig),
            $this->db->protectIdentifiers($usTable),
            $this->db->protectIdentifiers($unitsTable)
        ));
        $this->execRaw(sprintf(
            "CREATE TRIGGER %s BEFORE UPDATE ON %s FOR EACH ROW
             BEGIN
               IF (NEW.unit_id IS NULL OR NOT (NEW.unit <=> OLD.unit)) AND NEW.unit IS NOT NULL THEN
                 SET NEW.unit_id = (SELECT u.id FROM %s u WHERE u.branch_id = NEW.branch_id AND u.code = CAST(NEW.unit AS CHAR) COLLATE utf8mb4_unicode_ci LIMIT 1);
               END IF;
             END",
            $this->db->protectIdentifiers($buTrig),
            $this->db->protectIdentifiers($usTable),
            $this->db->protectIdentifiers($unitsTable)
        ));
    }

    private function consolidateReferrals(): void
    {
        $refTable = $this->db->prefixTable('referrals');
        $girTable = $this->db->prefixTable('guidance_intake_referrals');
        if (! $this->tableExistsRaw($refTable)) {
            return;
        }

        $chkExists = $this->db->query(
            "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK' AND CONSTRAINT_NAME = 'chk_ref_distinct_modules'",
            [$refTable]
        )->getRowArray();
        if ($chkExists !== null) {
            $this->execRaw(sprintf('ALTER TABLE %s DROP CONSTRAINT `chk_ref_distinct_modules`', $this->db->protectIdentifiers($refTable)));
        }

        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `source_module` VARCHAR(32) NULL,
             MODIFY COLUMN `target_module` VARCHAR(32) NULL,
             MODIFY COLUMN `priority` VARCHAR(32) NOT NULL DEFAULT 'routine',
             MODIFY COLUMN `reason_code` VARCHAR(64) NULL,
             MODIFY COLUMN `status` VARCHAR(32) NOT NULL DEFAULT 'submitted'",
            $this->db->protectIdentifiers($refTable)
        ));

        $cols = [
            'referral_scope'               => "ENUM('cross_unit','guidance_intake') NOT NULL DEFAULT 'cross_unit' AFTER `branch_id`",
            'source_type'                  => 'VARCHAR(32) NULL',
            'clinic_referral_id'           => 'BIGINT(20) UNSIGNED NULL',
            'referrer_person_id'           => 'BIGINT(20) UNSIGNED NULL',
            'referrer_name_snapshot'       => 'VARCHAR(255) NULL',
            'referrer_designation_snapshot'=> 'VARCHAR(128) NULL',
            'referrer_department_snapshot' => 'VARCHAR(128) NULL',
            'referrer_contact_snapshot'    => 'VARCHAR(64) NULL',
            'concern_catalog_version'      => 'VARCHAR(16) NULL',
            'selections_cipher'            => 'LONGBLOB NULL',
            'selections_nonce'             => 'VARBINARY(16) NULL',
            'selections_tag'               => 'VARBINARY(16) NULL',
            'selections_key_version'       => 'INT(10) UNSIGNED NULL',
            'narrative_cipher'             => 'LONGBLOB NULL',
            'narrative_nonce'              => 'VARBINARY(16) NULL',
            'narrative_tag'                => 'VARBINARY(16) NULL',
            'narrative_key_version'        => 'INT(10) UNSIGNED NULL',
            'prior_actions_cipher'         => 'LONGBLOB NULL',
            'prior_actions_nonce'          => 'VARBINARY(16) NULL',
            'prior_actions_tag'            => 'VARBINARY(16) NULL',
            'prior_actions_key_version'    => 'INT(10) UNSIGNED NULL',
            'triage_notes'                 => 'TEXT NULL',
            'decline_reason'               => 'TEXT NULL',
            'external_facility'            => 'VARCHAR(255) NULL',
            'submitted_at'                 => 'DATETIME NULL',
            'received_at'                  => 'DATETIME NULL',
            'triaged_at'                   => 'DATETIME NULL',
            'responded_at'                 => 'DATETIME NULL',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($refTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($refTable), $col, $def));
            }
        }

        if (! $this->tableExistsRaw($girTable)) {
            return;
        }

        $girFks = $this->captureFksFor([$girTable]);
        $this->dropFks($girFks);

        $rows = $this->db->table('guidance_intake_referrals')->orderBy('id', 'ASC')->get()->getResultArray();
        $idMap = [];
        foreach ($rows as $r) {
            $oldId = (int) $r['id'];
            $this->db->table('referrals')->insert([
                'branch_id'                    => (int) $r['branch_id'],
                'referral_scope'               => 'guidance_intake',
                'referral_code'                => (string) $r['referral_number'],
                'patient_person_id'            => (int) $r['subject_person_id'],
                'source_module'                => 'guidance',
                'target_module'                => 'guidance',
                'source_type'                  => $r['source_type'],
                'clinic_referral_id'           => $r['clinic_referral_id'] !== null ? (int) $r['clinic_referral_id'] : null,
                'issuer_user_id'               => (int) $r['referrer_user_id'],
                'referrer_person_id'           => $r['referrer_person_id'] !== null ? (int) $r['referrer_person_id'] : null,
                'referrer_name_snapshot'       => $r['referrer_name_snapshot'],
                'referrer_designation_snapshot'=> $r['referrer_designation_snapshot'],
                'referrer_department_snapshot' => $r['referrer_department_snapshot'],
                'referrer_contact_snapshot'    => $r['referrer_contact_snapshot'],
                'assigned_user_id'             => $r['assigned_counsellor_user_id'] !== null ? (int) $r['assigned_counsellor_user_id'] : null,
                'target_case_id'               => $r['linked_case_id'] !== null ? (int) $r['linked_case_id'] : null,
                'priority'                     => (string) $r['priority_hint'],
                'status'                       => (string) $r['status'],
                'concern_catalog_version'      => $r['concern_catalog_version'],
                'selections_cipher'            => $r['selections_cipher'],
                'selections_nonce'             => $r['selections_nonce'],
                'selections_tag'               => $r['selections_tag'],
                'selections_key_version'       => $r['selections_key_version'],
                'narrative_cipher'             => $r['narrative_cipher'],
                'narrative_nonce'              => $r['narrative_nonce'],
                'narrative_tag'                => $r['narrative_tag'],
                'narrative_key_version'        => $r['narrative_key_version'],
                'prior_actions_cipher'         => $r['prior_actions_cipher'],
                'prior_actions_nonce'          => $r['prior_actions_nonce'],
                'prior_actions_tag'            => $r['prior_actions_tag'],
                'prior_actions_key_version'    => $r['prior_actions_key_version'],
                'triage_notes'                 => $r['triage_notes'],
                'decline_reason'               => $r['decline_reason'],
                'external_facility'            => $r['external_facility'],
                'submitted_at'                 => $r['submitted_at'],
                'received_at'                  => $r['received_at'],
                'triaged_at'                   => $r['triaged_at'],
                'responded_at'                 => $r['responded_at'],
                'closed_at'                    => $r['closed_at'],
                'created_at'                   => $r['created_at'],
                'updated_at'                   => $r['updated_at'],
            ]);
            $idMap[$oldId] = (int) $this->db->insertID();
        }

        // Remap child tables referencing guidance_intake_referrals.id -> referrals.id.
        $tmpOffset = 1000000000;
        $childTargets = [
            ['counselling_cases', 'intake_referral_id'],
            ['guidance_safety_assessments', 'intake_referral_id'],
            ['guidance_form_instances', 'intake_id'],
        ];
        foreach ($childTargets as [$tbl, $col]) {
            $full = $this->db->prefixTable($tbl);
            if (! $this->tableExistsRaw($full) || ! $this->columnExistsRaw($full, $col)) {
                continue;
            }
            foreach ($idMap as $oldId => $newId) {
                $this->db->table($tbl)->where($col, $oldId)->update([$col => $newId + $tmpOffset]);
            }
            foreach ($idMap as $newId) {
                $this->db->table($tbl)->where($col, $newId + $tmpOffset)->update([$col => $newId]);
            }
        }

        $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($girTable));
        $this->ensureUniqueKeyRaw($refTable, 'uq_ref_branch_id', ['branch_id', 'id']);
        $this->ensureUniqueKeyRaw($refTable, 'uq_ref_branch_id_person', ['branch_id', 'id', 'patient_person_id']);

        foreach ($girFks as $fk) {
            if ($fk['table'] === $girTable || ! $this->tableExistsRaw($fk['table']) || $this->constraintExistsRaw($fk['table'], $fk['name'])) {
                continue;
            }
            $refCols = array_map(static fn (string $c): string => $c === 'subject_person_id' ? 'patient_person_id' : $c, $fk['ref_cols']);
            $colsSql = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $fk['cols']));
            $refColsSql = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $refCols));
            $this->execRaw(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s',
                $this->db->protectIdentifiers($fk['table']),
                $this->db->protectIdentifiers($fk['name']),
                $colsSql,
                $this->db->protectIdentifiers($refTable),
                $refColsSql,
                $fk['delete_rule'],
                $fk['update_rule']
            ));
        }
    }

    private function consolidateCaseAssignments(): void
    {
        $gcaTable = $this->db->prefixTable('guidance_case_assignments');
        $gsaTable = $this->db->prefixTable('guidance_supervision_assignments');
        if (! $this->tableExistsRaw($gcaTable)) {
            return;
        }

        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `case_id` BIGINT(20) UNSIGNED NULL,
             MODIFY COLUMN `assigned_by_user_id` BIGINT(20) UNSIGNED NULL,
             MODIFY COLUMN `assignment_type` VARCHAR(32) NOT NULL DEFAULT 'initial',
             MODIFY COLUMN `assigned_at` DATETIME NULL,
             MODIFY COLUMN `status` VARCHAR(32) NOT NULL DEFAULT 'active'",
            $this->db->protectIdentifiers($gcaTable)
        ));

        $cols = [
            'assignment_scope'   => "ENUM('case','supervision') NOT NULL DEFAULT 'case' AFTER `branch_id`",
            'supervisor_user_id' => 'BIGINT(20) UNSIGNED NULL',
            'co_sign_required'   => 'TINYINT(1) NOT NULL DEFAULT 0',
            'starts_at'          => 'DATETIME NULL',
            'ends_at'            => 'DATETIME NULL',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($gcaTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($gcaTable), $col, $def));
            }
        }

        if ($this->tableExistsRaw($gsaTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, assignment_scope, case_id, counsellor_user_id, supervisor_user_id, assignment_type, status, co_sign_required, starts_at, ends_at, assigned_at, created_at)
                 SELECT branch_id, 'supervision', NULL, associate_user_id, supervisor_user_id, 'supervision', status, co_sign_required, starts_at, ends_at, starts_at, created_at
                 FROM %s",
                $this->db->protectIdentifiers($gcaTable),
                $this->db->protectIdentifiers($gsaTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($gsaTable));
        }
    }

    private function consolidateFormDefinitions(): void
    {
        $gfdTable = $this->db->prefixTable('guidance_form_definitions');
        $gfdrTable = $this->db->prefixTable('guidance_form_definition_revisions');
        if (! $this->tableExistsRaw($gfdTable) || ! $this->tableExistsRaw($gfdrTable)) {
            return;
        }

        $cols = [
            'revision_number'  => 'VARCHAR(16) NULL',
            'schema_version'   => 'VARCHAR(16) NULL',
            'renderer_version' => 'VARCHAR(16) NULL',
            'schema_json'      => 'LONGTEXT NULL',
            'schema_hash'      => 'VARCHAR(64) NULL',
            'approval_state'   => "ENUM('provisional_gated','approved','deprecated') NULL",
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($gfdTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($gfdTable), $col, $def));
            }
        }

        $fks = $this->captureFksFor([$gfdrTable]);
        $this->dropFks($fks);

        // Map latest revision per form_definition_id onto guidance_form_definitions and remap child definition_revision_id -> form_definition_id.
        $revs = $this->db->table('guidance_form_definition_revisions')->orderBy('id', 'ASC')->get()->getResultArray();
        $revToDef = [];
        foreach ($revs as $rev) {
            $defId = (int) $rev['form_definition_id'];
            $revToDef[(int) $rev['id']] = $defId;
            $this->db->table('guidance_form_definitions')->where('id', $defId)->update([
                'revision_number'  => $rev['revision_number'],
                'schema_version'   => $rev['schema_version'],
                'renderer_version' => $rev['renderer_version'],
                'schema_json'      => $rev['schema_json'],
                'schema_hash'      => $rev['schema_hash'],
                'effectivity_date' => $rev['effectivity_date'],
                'approval_state'   => $rev['approval_state'],
            ]);
        }

        $tmpOffset = 1000000000;
        foreach (['guidance_form_instances', 'guidance_form_revisions'] as $childTbl) {
            $full = $this->db->prefixTable($childTbl);
            if (! $this->tableExistsRaw($full) || ! $this->columnExistsRaw($full, 'definition_revision_id')) {
                continue;
            }
            foreach ($revToDef as $oldRevId => $defId) {
                $this->db->table($childTbl)->where('definition_revision_id', $oldRevId)->update(['definition_revision_id' => $defId + $tmpOffset]);
            }
            foreach (array_unique(array_values($revToDef)) as $defId) {
                $this->db->table($childTbl)->where('definition_revision_id', $defId + $tmpOffset)->update(['definition_revision_id' => $defId]);
            }
        }

        $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($gfdrTable));
        $this->ensureUniqueKeyRaw($gfdTable, 'uq_gfd_branch_id', ['branch_id', 'id']);

        foreach (['guidance_form_instances' => 'fk_gfi_def_rev_merged', 'guidance_form_revisions' => 'fk_gfr_def_rev_merged'] as $childTbl => $fkBase) {
            $full = $this->db->prefixTable($childTbl);
            $fkName = $this->constraintName($fkBase);
            if ($this->tableExistsRaw($full) && ! $this->constraintExistsRaw($full, $fkName)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (`branch_id`, `definition_revision_id`) REFERENCES %s (`branch_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT',
                    $this->db->protectIdentifiers($full),
                    $this->db->protectIdentifiers($fkName),
                    $this->db->protectIdentifiers($gfdTable)
                ));
            }
        }
    }

    private function consolidateFormInstances(): void
    {
        $gfiTable = $this->db->prefixTable('guidance_form_instances');
        $gcrTable = $this->db->prefixTable('guidance_consent_receipts');
        $gdiTable = $this->db->prefixTable('guidance_document_issuances');
        if (! $this->tableExistsRaw($gfiTable)) {
            return;
        }

        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `form_definition_id` BIGINT(20) UNSIGNED NULL,
             MODIFY COLUMN `definition_revision_id` BIGINT(20) UNSIGNED NULL,
             MODIFY COLUMN `instance_number` VARCHAR(64) NULL,
             MODIFY COLUMN `status` VARCHAR(32) NOT NULL DEFAULT 'draft'",
            $this->db->protectIdentifiers($gfiTable)
        ));

        $cols = [
            'record_kind'        => "ENUM('instance','consent','issuance') NOT NULL DEFAULT 'instance' AFTER `branch_id`",
            // Consent receipt fields
            'collection_basis'   => "ENUM('legal_obligation','vital_interest','legitimate_interest','explicit_consent') NULL",
            'consent_given'      => 'TINYINT(1) NULL',
            'statement_hash'     => 'VARCHAR(64) NULL',
            'recorded_at'        => 'DATETIME NULL',
            // Document issuance fields
            'parent_instance_id' => 'BIGINT(20) UNSIGNED NULL',
            'form_revision_id'   => 'BIGINT(20) UNSIGNED NULL',
            'verification_code'  => 'VARCHAR(64) NULL',
            'pdf_sha256'         => 'VARCHAR(64) NULL',
            'renderer_version'   => 'VARCHAR(16) NULL',
            'issued_by_user_id'  => 'BIGINT(20) UNSIGNED NULL',
            'issued_at'          => 'DATETIME NULL',
            'void_reason'        => 'TEXT NULL',
            'voided_by_user_id'  => 'BIGINT(20) UNSIGNED NULL',
            'voided_at'          => 'DATETIME NULL',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($gfiTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($gfiTable), $col, $def));
            }
        }

        if ($this->tableExistsRaw($gcrTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, record_kind, person_id, created_by_user_id, privacy_notice_id, collection_basis, consent_given, statement_hash, recorded_at, status, created_at, updated_at)
                 SELECT branch_id, 'consent', person_id, user_id, privacy_notice_id, collection_basis, consent_given, statement_hash, recorded_at, 'finalized', recorded_at, recorded_at
                 FROM %s",
                $this->db->protectIdentifiers($gfiTable),
                $this->db->protectIdentifiers($gcrTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($gcrTable));
        }

        if ($this->tableExistsRaw($gdiTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, record_kind, parent_instance_id, form_revision_id, person_id, created_by_user_id, verification_code, pdf_sha256, renderer_version, issued_by_user_id, issued_at, status, void_reason, voided_by_user_id, voided_at, created_at, updated_at)
                 SELECT d.branch_id, 'issuance', d.form_instance_id, d.form_revision_id, i.person_id, d.issued_by_user_id, d.verification_code, d.pdf_sha256, d.renderer_version, d.issued_by_user_id, d.issued_at, d.status, d.void_reason, d.voided_by_user_id, d.voided_at, d.issued_at, d.issued_at
                 FROM %s d INNER JOIN %s i ON i.id = d.form_instance_id AND i.branch_id = d.branch_id",
                $this->db->protectIdentifiers($gfiTable),
                $this->db->protectIdentifiers($gdiTable),
                $this->db->protectIdentifiers($gfiTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($gdiTable));
        }
    }

    private function consolidateFormRevisions(): void
    {
        $gfrTable = $this->db->prefixTable('guidance_form_revisions');
        $gfaTable = $this->db->prefixTable('guidance_form_attestations');
        if (! $this->tableExistsRaw($gfrTable)) {
            return;
        }

        $cols = [
            'signer_user_id'             => 'BIGINT(20) UNSIGNED NULL',
            'signer_person_id'           => 'BIGINT(20) UNSIGNED NULL',
            'signer_role'                => 'VARCHAR(64) NULL',
            'signer_auth_version'        => 'INT(10) UNSIGNED NULL',
            'credential_snapshot'        => 'TEXT NULL',
            'attestation_statement_hash' => 'VARCHAR(64) NULL',
            'attested_at'                => 'DATETIME NULL',
            'attestation_method'         => 'VARCHAR(32) NULL',
            'attestation_ip'             => 'VARCHAR(45) NULL',
            'attestation_user_agent'     => 'VARCHAR(255) NULL',
            'attestations_json'          => 'LONGTEXT NULL',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($gfrTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($gfrTable), $col, $def));
            }
        }

        if ($this->tableExistsRaw($gfaTable)) {
            $attRows = $this->db->table('guidance_form_attestations')->orderBy('id', 'ASC')->get()->getResultArray();
            $byRev = [];
            foreach ($attRows as $a) {
                $byRev[(int) $a['form_revision_id']][] = $a;
            }
            foreach ($byRev as $revId => $list) {
                $last = end($list);
                $this->db->table('guidance_form_revisions')->where('id', $revId)->update([
                    'signer_user_id'             => (int) $last['signer_user_id'],
                    'signer_person_id'           => $last['signer_person_id'] !== null ? (int) $last['signer_person_id'] : null,
                    'signer_role'                => $last['signer_role'],
                    'signer_auth_version'        => (int) $last['signer_auth_version'],
                    'credential_snapshot'        => $last['credential_snapshot'],
                    'attestation_statement_hash' => $last['attestation_statement_hash'],
                    'attested_at'                => $last['attested_at'],
                    'attestation_method'         => $last['attestation_method'],
                    'attestation_ip'             => $last['ip_address'],
                    'attestation_user_agent'     => $last['user_agent'],
                    'attestations_json'          => json_encode($list, JSON_UNESCAPED_UNICODE),
                ]);
            }
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($gfaTable));
        }
    }

    private function consolidateSafetyAssessments(): void
    {
        $gsaTable = $this->db->prefixTable('guidance_safety_assessments');
        $gseTable = $this->db->prefixTable('guidance_safety_escalations');
        if (! $this->tableExistsRaw($gsaTable)) {
            return;
        }

        $cols = [
            'escalated_by_user_id'        => 'BIGINT(20) UNSIGNED NULL',
            'escalation_channel'          => "ENUM('internal_crisis_team','dean_student_affairs','university_physician','external_emergency','guardian_contact') NULL",
            'escalation_recipient'        => 'VARCHAR(255) NULL',
            'escalation_summary_notes'    => 'TEXT NULL',
            'escalation_acknowledged_at'  => 'DATETIME NULL',
            'escalation_acknowledged_by'  => 'VARCHAR(255) NULL',
            'escalated_at'                => 'DATETIME NULL',
            'escalations_json'            => 'LONGTEXT NULL',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($gsaTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($gsaTable), $col, $def));
            }
        }

        if ($this->tableExistsRaw($gseTable)) {
            $escRows = $this->db->table('guidance_safety_escalations')->orderBy('id', 'ASC')->get()->getResultArray();
            $byAssess = [];
            foreach ($escRows as $e) {
                $byAssess[(int) $e['safety_assessment_id']][] = $e;
            }
            foreach ($byAssess as $aid => $list) {
                $last = end($list);
                $this->db->table('guidance_safety_assessments')->where('id', $aid)->update([
                    'escalated_by_user_id'       => (int) $last['escalated_by_user_id'],
                    'escalation_channel'         => $last['escalation_channel'],
                    'escalation_recipient'       => $last['recipient_agency_or_person'],
                    'escalation_summary_notes'   => $last['summary_notes'],
                    'escalation_acknowledged_at' => $last['acknowledged_at'],
                    'escalation_acknowledged_by' => $last['acknowledged_by'],
                    'escalated_at'               => $last['occurred_at'],
                    'escalations_json'           => json_encode($list, JSON_UNESCAPED_UNICODE),
                ]);
            }
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($gseTable));
        }
    }

    private function consolidateServiceEvaluations(): void
    {
        $evalTable = $this->db->prefixTable('guidance_service_evaluations');
        $tokTable = $this->db->prefixTable('guidance_evaluation_tokens');
        $ratTable = $this->db->prefixTable('guidance_service_evaluation_ratings');
        if (! $this->tableExistsRaw($evalTable)) {
            return;
        }

        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `form_code` VARCHAR(32) NULL,
             MODIFY COLUMN `ratings_json` LONGTEXT NULL,
             MODIFY COLUMN `boolean_response` TINYINT(1) NULL,
             MODIFY COLUMN `submitted_date` DATE NULL",
            $this->db->protectIdentifiers($evalTable)
        ));

        $cols = [
            'record_kind'      => "ENUM('evaluation','token') NOT NULL DEFAULT 'evaluation' AFTER `branch_id`",
            'episode_id'       => 'BIGINT(20) UNSIGNED NULL',
            'session_id'       => 'BIGINT(20) UNSIGNED NULL',
            'appointment_id'   => 'BIGINT(20) UNSIGNED NULL',
            'person_id'        => 'BIGINT(20) UNSIGNED NULL',
            'eligibility_hmac' => 'VARCHAR(64) NULL',
            'token_hash'       => 'VARCHAR(64) NULL',
            'encrypted_token'  => 'TEXT NULL',
            'token_status'     => "ENUM('issued','redeemed','expired') NULL",
            'issued_at'        => 'DATETIME NULL',
            'email_sent_at'    => 'DATETIME NULL',
            'redeemed_at'      => 'DATETIME NULL',
            'expires_at'       => 'DATETIME NULL',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($evalTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($evalTable), $col, $def));
            }
        }

        if ($this->tableExistsRaw($ratTable)) {
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($ratTable));
        }

        if ($this->tableExistsRaw($tokTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, record_kind, episode_id, session_id, appointment_id, person_id, evaluation_type, provider_user_id, eligibility_hmac, token_hash, encrypted_token, token_status, issued_at, email_sent_at, redeemed_at, expires_at, created_at, updated_at)
                 SELECT branch_id, 'token', episode_id, session_id, appointment_id, person_id, evaluation_type, provider_user_id, eligibility_hmac, token_hash, encrypted_token, status, issued_at, email_sent_at, redeemed_at, expires_at, created_at, updated_at
                 FROM %s",
                $this->db->protectIdentifiers($evalTable),
                $this->db->protectIdentifiers($tokTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($tokTable));
        }
    }

    /** @param list<string> $tables @return list<array<string, mixed>> */
    private function captureFksFor(array $tables): array
    {
        $rows = $this->db->query(
            "SELECT kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.REFERENCED_TABLE_NAME,
                    GROUP_CONCAT(kcu.COLUMN_NAME ORDER BY kcu.ORDINAL_POSITION SEPARATOR ',') AS cols,
                    GROUP_CONCAT(kcu.REFERENCED_COLUMN_NAME ORDER BY kcu.ORDINAL_POSITION SEPARATOR ',') AS ref_cols,
                    rc.DELETE_RULE, rc.UPDATE_RULE
             FROM information_schema.KEY_COLUMN_USAGE kcu
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA AND rc.TABLE_NAME = kcu.TABLE_NAME AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE kcu.TABLE_SCHEMA = DATABASE() AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
             GROUP BY kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.REFERENCED_TABLE_NAME, rc.DELETE_RULE, rc.UPDATE_RULE"
        )->getResultArray();

        $out = [];
        foreach ($rows as $r) {
            if (in_array((string) $r['TABLE_NAME'], $tables, true) || in_array((string) $r['REFERENCED_TABLE_NAME'], $tables, true)) {
                $out[] = [
                    'table'       => (string) $r['TABLE_NAME'],
                    'name'        => (string) $r['CONSTRAINT_NAME'],
                    'ref_table'   => (string) $r['REFERENCED_TABLE_NAME'],
                    'cols'        => explode(',', (string) $r['cols']),
                    'ref_cols'    => explode(',', (string) $r['ref_cols']),
                    'delete_rule' => (string) $r['DELETE_RULE'],
                    'update_rule' => (string) $r['UPDATE_RULE'],
                ];
            }
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $fks */
    private function dropFks(array $fks): void
    {
        foreach ($fks as $fk) {
            if ($this->constraintExistsRaw($fk['table'], $fk['name'])) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s DROP FOREIGN KEY %s',
                    $this->db->protectIdentifiers($fk['table']),
                    $this->db->protectIdentifiers($fk['name'])
                ));
            }
        }
    }

    /** @param list<array<string, mixed>> $fks @param array<string, string> $renameMap */
    private function recreateFks(array $fks, array $renameMap): void
    {
        foreach ($fks as $fk) {
            $newTable = $renameMap[$fk['table']] ?? $fk['table'];
            $newRefTable = $renameMap[$fk['ref_table']] ?? $fk['ref_table'];
            if (! $this->tableExistsRaw($newTable) || ! $this->tableExistsRaw($newRefTable) || $this->constraintExistsRaw($newTable, $fk['name'])) {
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
    }

    /** @param list<string> $cols */
    private function ensureUniqueKeyRaw(string $table, string $name, array $cols): void
    {
        $expected = implode(',', $cols);
        $rows = $this->db->query(
            'SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR \',\') AS c
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0
             GROUP BY INDEX_NAME',
            [$table]
        )->getResultArray();
        foreach ($rows as $r) {
            if (($r['c'] ?? '') === $expected) {
                return;
            }
        }
        $quoted = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $cols));
        $this->execRaw(sprintf(
            'ALTER TABLE %s ADD UNIQUE KEY %s (%s)',
            $this->db->protectIdentifiers($table),
            $this->db->protectIdentifiers($this->constraintName($name)),
            $quoted
        ));
    }

    private function execRaw(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            $err = $this->db->error();
            throw new RuntimeException('Phase 4 migration SQL failed: ' . ($err['message'] ?? 'unknown error') . ' | SQL: ' . $sql);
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
}
