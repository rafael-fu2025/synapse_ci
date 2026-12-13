<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Phase 3 Panel Alignment:
 * 1. Unify `clinic_encounters` + `clinic_vitals` + `clinic_treatments` + `clinic_encounter_addenda`
 *    + `counselling_sessions` (which already includes `guidance_followups`) into one `patient_charts` table
 *    scoped by `unit_id` (clinic vs guidance) and `chart_type`.
 * 2. Merge `clinic_isolation_cases` + `clinic_enrollment_clearances` + `clinic_enrollment_clearance_labs` -> `clinic_cases`.
 * 3. Merge `inventory_operations` + `stock_movements` -> `clinic_stock_ledger` (preserving append-only triggers).
 * 4. Fold `availability_exceptions` -> `provider_availability`.
 */
final class UnifyPatientChartsAndConsolidateClinicScheduling extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $this->unifyPatientCharts();
        $this->consolidateClinicCases();
        $this->consolidateClinicStockLedger();
        $this->foldAvailabilityExceptions();

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        throw new RuntimeException('Phase 3 patient_charts/clinic/scheduling consolidation is forward-only.');
    }

    private function unifyPatientCharts(): void
    {
        $encTable = $this->db->prefixTable('clinic_encounters');
        $chartsTable = $this->db->prefixTable('patient_charts');
        $unitsTable = $this->db->prefixTable('units');
        $casesTable = $this->db->prefixTable('counselling_cases');
        $sessionsTable = $this->db->prefixTable('counselling_sessions');
        $vitalsTable = $this->db->prefixTable('clinic_vitals');
        $treatTable = $this->db->prefixTable('clinic_treatments');
        $addTable = $this->db->prefixTable('clinic_encounter_addenda');
        $uaTable = $this->db->prefixTable('user_accounts');

        $targetTable = $this->tableExistsRaw($chartsTable) ? $chartsTable : $encTable;
        if (! $this->tableExistsRaw($targetTable)) {
            return;
        }

        // 1. Add unified unit, chart_type, vitals, treatment, addenda, and counselling session columns.
        $columns = [
            'unit_id'                      => 'INT(10) UNSIGNED NULL AFTER `branch_id`',
            'chart_type'                   => "ENUM('clinic_encounter','counselling_session','guidance_followup') NOT NULL DEFAULT 'clinic_encounter' AFTER `unit_id`",
            // Vitals (1:1 from clinic_vitals)
            'bp_systolic'                  => 'SMALLINT(5) UNSIGNED NULL',
            'bp_diastolic'                 => 'SMALLINT(5) UNSIGNED NULL',
            'pulse_bpm'                    => 'SMALLINT(5) UNSIGNED NULL',
            'temp_c'                       => 'DECIMAL(4,2) NULL',
            'spo2_pct'                     => 'TINYINT(3) UNSIGNED NULL',
            'weight_kg'                    => 'DECIMAL(6,2) NULL',
            'height_cm'                    => 'DECIMAL(6,2) NULL',
            'bmi'                          => 'DECIMAL(5,2) NULL',
            'vitals_recorded_by_user_id'   => 'BIGINT(20) UNSIGNED NULL',
            'vitals_recorded_at'           => 'DATETIME NULL',
            // Treatment (1:1 from clinic_treatments)
            'diagnosis'                    => 'VARCHAR(255) NULL',
            'treatment_plan'               => 'TEXT NULL',
            'services_rendered'            => 'TEXT NULL',
            // Addenda JSON snapshot (from clinic_encounter_addenda)
            'addenda_json'                 => 'LONGTEXT NULL',
            // Guidance counselling session / followup fields (from counselling_sessions)
            'case_id'                      => 'BIGINT(20) UNSIGNED NULL',
            'parent_session_id'            => 'BIGINT(20) UNSIGNED NULL',
            'session_number'               => 'INT(10) UNSIGNED NULL',
            'session_type'                 => "ENUM('intake','regular','crisis','follow_up','termination') NULL",
            'counsellor_user_id'           => 'BIGINT(20) UNSIGNED NULL',
            'ended_at'                     => 'DATETIME NULL',
            'entry_type'                   => "ENUM('encounter','session','followup') NOT NULL DEFAULT 'encounter'",
            'due_date'                     => 'DATE NULL',
            'action_plan'                  => 'TEXT NULL',
            'completed_by'                 => 'BIGINT(20) UNSIGNED NULL',
            'completion_notes_cipher'      => 'VARBINARY(8000) NULL',
            'completion_notes_nonce'       => 'BINARY(12) NULL',
            'completion_notes_tag'         => 'BINARY(16) NULL',
            'completion_notes_key_version' => 'INT(10) UNSIGNED NULL',
        ];

        // Widen status + relax attending_user_id & started_at to nullable for Guidance followups.
        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `attending_user_id` BIGINT(20) UNSIGNED NULL,
             MODIFY COLUMN `started_at` DATETIME NULL,
             MODIFY COLUMN `status` ENUM('scheduled','in_progress','pending','completed','referred','missed','cancelled') NOT NULL DEFAULT 'in_progress'",
            $this->db->protectIdentifiers($targetTable)
        ));

        foreach ($columns as $col => $def) {
            if (! $this->columnExistsRaw($targetTable, $col)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD COLUMN `%s` %s',
                    $this->db->protectIdentifiers($targetTable),
                    $col,
                    $def
                ));
            }
        }

        // Backfill clinic unit_id on existing clinic encounters.
        $this->execRaw(sprintf(
            "UPDATE %s t INNER JOIN %s u ON u.branch_id = t.branch_id AND u.code = 'clinic'
             SET t.unit_id = u.id WHERE t.unit_id IS NULL AND t.chart_type = 'clinic_encounter'",
            $this->db->protectIdentifiers($targetTable),
            $this->db->protectIdentifiers($unitsTable)
        ));

        // 2. Fold clinic_vitals (1:1) -> targetTable and drop clinic_vitals.
        if ($this->tableExistsRaw($vitalsTable)) {
            $this->execRaw(sprintf(
                'UPDATE %s e INNER JOIN %s v ON v.encounter_id = e.id AND v.branch_id = e.branch_id
                 SET e.bp_systolic = v.bp_systolic,
                     e.bp_diastolic = v.bp_diastolic,
                     e.pulse_bpm = v.pulse_bpm,
                     e.temp_c = v.temp_c,
                     e.spo2_pct = v.spo2_pct,
                     e.weight_kg = v.weight_kg,
                     e.height_cm = v.height_cm,
                     e.bmi = v.bmi,
                     e.vitals_recorded_by_user_id = v.recorded_by_user_id,
                     e.vitals_recorded_at = v.recorded_at',
                $this->db->protectIdentifiers($targetTable),
                $this->db->protectIdentifiers($vitalsTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($vitalsTable));
        }

        // 3. Fold clinic_treatments (1:1) -> targetTable and drop clinic_treatments.
        if ($this->tableExistsRaw($treatTable)) {
            $this->execRaw(sprintf(
                'UPDATE %s e INNER JOIN %s tr ON tr.encounter_id = e.id AND tr.branch_id = e.branch_id
                 SET e.diagnosis = tr.diagnosis,
                     e.treatment_plan = tr.treatment_plan,
                     e.services_rendered = tr.services_rendered',
                $this->db->protectIdentifiers($targetTable),
                $this->db->protectIdentifiers($treatTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($treatTable));
        }

        // 4. Fold clinic_encounter_addenda -> addenda_json on targetTable and drop clinic_encounter_addenda.
        if ($this->tableExistsRaw($addTable)) {
            $addRows = $this->db->table('clinic_encounter_addenda')->orderBy('id', 'ASC')->get()->getResultArray();
            $byEnc = [];
            foreach ($addRows as $r) {
                $byEnc[(int) $r['encounter_id']][] = [
                    'id'             => (int) $r['id'],
                    'addendum_type'  => $r['addendum_type'],
                    'note'           => $r['note'],
                    'lab_result_id'  => $r['lab_result_id'] !== null ? (int) $r['lab_result_id'] : null,
                    'author_user_id' => $r['author_user_id'] !== null ? (int) $r['author_user_id'] : null,
                    'created_at'     => $r['created_at'],
                    'updated_at'     => $r['updated_at'],
                ];
            }
            foreach ($byEnc as $encId => $items) {
                $this->db->table($targetTable === $chartsTable ? 'patient_charts' : 'clinic_encounters')
                    ->where('id', $encId)
                    ->update(['addenda_json' => json_encode($items, JSON_UNESCAPED_UNICODE)]);
            }
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($addTable));
        }

        // 5. Rename `clinic_encounters` -> `patient_charts` (capturing & recreating all FKs cleanly).
        if ($this->tableExistsRaw($encTable) && ! $this->tableExistsRaw($chartsTable)) {
            $fks = $this->captureFksFor([$encTable]);
            $this->dropFks($fks);
            $this->execRaw(sprintf(
                'RENAME TABLE %s TO %s',
                $this->db->protectIdentifiers($encTable),
                $this->db->protectIdentifiers($chartsTable)
            ));
            $this->recreateFks($fks, [$encTable => $chartsTable]);
        }

        // Ensure unique keys on patient_charts for composite FKs.
        $this->ensureUniqueKeyRaw($chartsTable, 'uq_pc_branch_id', ['branch_id', 'id']);
        $this->ensureUniqueKeyRaw($chartsTable, 'uq_pc_branch_id_case', ['branch_id', 'id', 'case_id']);

        // Add unit_id, case_id, counsellor_user_id FKs on patient_charts.
        $fkUnit = $this->constraintName('fk_pc_unit');
        if (! $this->constraintExistsRaw($chartsTable, $fkUnit)) {
            $this->execRaw(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (`branch_id`, `unit_id`) REFERENCES %s (`branch_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT',
                $this->db->protectIdentifiers($chartsTable),
                $this->db->protectIdentifiers($fkUnit),
                $this->db->protectIdentifiers($unitsTable)
            ));
        }
        $fkCase = $this->constraintName('fk_pc_case');
        if ($this->tableExistsRaw($casesTable) && ! $this->constraintExistsRaw($chartsTable, $fkCase)) {
            $this->ensureUniqueKeyRaw($casesTable, 'uq_cc_branch_id', ['branch_id', 'id']);
            $this->execRaw(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (`branch_id`, `case_id`) REFERENCES %s (`branch_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT',
                $this->db->protectIdentifiers($chartsTable),
                $this->db->protectIdentifiers($fkCase),
                $this->db->protectIdentifiers($casesTable)
            ));
        }

        // 6. Migrate all `counselling_sessions` rows into `patient_charts`, remap child FKs, and drop `counselling_sessions`.
        if ($this->tableExistsRaw($sessionsTable)) {
            // Drop all FKs referencing counselling_sessions first.
            $sessFks = $this->captureFksFor([$sessionsTable]);
            $this->dropFks($sessFks);

            // Resolve guidance unit_id per branch.
            $guidanceUnitMap = [];
            foreach ($this->db->table('units')->where('code', 'guidance')->get()->getResultArray() as $u) {
                $guidanceUnitMap[(int) $u['branch_id']] = (int) $u['id'];
            }

            $sessions = $this->db->query(
                sprintf(
                    'SELECT s.*, c.person_id AS case_person_id
                     FROM %s s
                     INNER JOIN %s c ON c.id = s.case_id AND c.branch_id = s.branch_id
                     ORDER BY s.id ASC',
                    $this->db->protectIdentifiers($sessionsTable),
                    $this->db->protectIdentifiers($casesTable)
                )
            )->getResultArray();

            $idMap = []; // old counselling_sessions.id => new patient_charts.id
            foreach ($sessions as $s) {
                $oldId = (int) $s['id'];
                $branchId = (int) $s['branch_id'];
                $entryType = (string) ($s['entry_type'] ?? 'session');
                $chartType = $entryType === 'followup' ? 'guidance_followup' : 'counselling_session';

                $this->db->table('patient_charts')->insert([
                    'branch_id'                    => $branchId,
                    'unit_id'                      => $guidanceUnitMap[$branchId] ?? null,
                    'chart_type'                   => $chartType,
                    'entry_type'                   => $entryType,
                    'person_id'                    => (int) $s['case_person_id'],
                    'attending_user_id'            => $s['counsellor_user_id'] !== null ? (int) $s['counsellor_user_id'] : null,
                    'counsellor_user_id'           => $s['counsellor_user_id'] !== null ? (int) $s['counsellor_user_id'] : null,
                    'case_id'                      => (int) $s['case_id'],
                    'appointment_id'               => $s['appointment_id'] !== null ? (int) $s['appointment_id'] : null,
                    'queue_entry_id'               => $s['queue_entry_id'] !== null ? (int) $s['queue_entry_id'] : null,
                    'session_number'               => $s['session_number'] !== null ? (int) $s['session_number'] : null,
                    'session_type'                 => $s['session_type'],
                    'status'                       => (string) $s['status'],
                    'started_at'                   => $s['started_at'],
                    'ended_at'                     => $s['ended_at'],
                    'due_date'                     => $s['due_date'],
                    'action_plan'                  => $s['action_plan'],
                    'completed_at'                 => $s['completed_at'],
                    'completed_by'                 => $s['completed_by'] !== null ? (int) $s['completed_by'] : null,
                    'completion_notes_cipher'      => $s['completion_notes_cipher'],
                    'completion_notes_nonce'       => $s['completion_notes_nonce'],
                    'completion_notes_tag'         => $s['completion_notes_tag'],
                    'completion_notes_key_version' => $s['completion_notes_key_version'] !== null ? (int) $s['completion_notes_key_version'] : null,
                    'created_at'                   => $s['created_at'],
                    'updated_at'                   => $s['updated_at'],
                    'deleted_at'                   => $s['deleted_at'],
                ]);
                $idMap[$oldId] = (int) $this->db->insertID();
            }

            // Remap parent_session_id on newly inserted followup rows.
            foreach ($sessions as $s) {
                if ($s['parent_session_id'] !== null) {
                    $newId = $idMap[(int) $s['id']] ?? null;
                    $newParent = $idMap[(int) $s['parent_session_id']] ?? null;
                    if ($newId !== null && $newParent !== null) {
                        $this->db->table('patient_charts')->where('id', $newId)->update(['parent_session_id' => $newParent]);
                    }
                }
            }

            // Remap child tables referencing old counselling_sessions.id (use positive +1e9 temp offset for BIGINT UNSIGNED).
            $childSessionTables = ['counselling_notes', 'guidance_evaluation_tokens', 'guidance_form_instances'];
            $tmpOffset = 1000000000;
            foreach ($childSessionTables as $childBase) {
                $childFull = $this->db->prefixTable($childBase);
                if (! $this->tableExistsRaw($childFull) || ! $this->columnExistsRaw($childFull, 'session_id')) {
                    continue;
                }
                foreach ($idMap as $oldId => $newId) {
                    $this->db->table($childBase)->where('session_id', $oldId)->update(['session_id' => $newId + $tmpOffset]);
                }
                foreach ($idMap as $newId) {
                    $this->db->table($childBase)->where('session_id', $newId + $tmpOffset)->update(['session_id' => $newId]);
                }
            }

            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($sessionsTable));

            // Re-add incoming FKs from child tables -> patient_charts.
            foreach ($sessFks as $fk) {
                if ($fk['table'] === $sessionsTable) {
                    continue; // old table dropped
                }
                if ($this->constraintExistsRaw($fk['table'], $fk['name'])) {
                    continue;
                }
                $colsSql = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $fk['cols']));
                $refColsSql = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $fk['ref_cols']));
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s',
                    $this->db->protectIdentifiers($fk['table']),
                    $this->db->protectIdentifiers($fk['name']),
                    $colsSql,
                    $this->db->protectIdentifiers($chartsTable),
                    $refColsSql,
                    $fk['delete_rule'],
                    $fk['update_rule']
                ));
            }
        }

        // Add self-FK for parent_session_id on patient_charts.
        $fkParent = $this->constraintName('fk_pc_parent_session');
        if (! $this->constraintExistsRaw($chartsTable, $fkParent)) {
            $this->execRaw(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (`branch_id`, `parent_session_id`) REFERENCES %s (`branch_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT',
                $this->db->protectIdentifiers($chartsTable),
                $this->db->protectIdentifiers($fkParent),
                $this->db->protectIdentifiers($chartsTable)
            ));
        }

        // Auto-sync trigger on patient_charts to populate unit_id from chart_type if omitted.
        $tBi = $this->constraintName('trg_patient_charts_sync_bi');
        $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($tBi));
        $this->execRaw(sprintf(
            "CREATE TRIGGER %s BEFORE INSERT ON %s FOR EACH ROW
             BEGIN
               IF NEW.unit_id IS NULL THEN
                 SET NEW.unit_id = (
                   SELECT id FROM %s
                   WHERE branch_id = NEW.branch_id
                     AND code = IF(NEW.chart_type = 'clinic_encounter', 'clinic', 'guidance')
                   LIMIT 1
                 );
               END IF;
             END",
            $this->db->protectIdentifiers($tBi),
            $this->db->protectIdentifiers($chartsTable),
            $this->db->protectIdentifiers($unitsTable)
        ));
        unset($uaTable);
    }

    private function consolidateClinicCases(): void
    {
        $isoTable = $this->db->prefixTable('clinic_isolation_cases');
        $clrTable = $this->db->prefixTable('clinic_enrollment_clearances');
        $clrLabsTable = $this->db->prefixTable('clinic_enrollment_clearance_labs');
        $casesTable = $this->db->prefixTable('clinic_cases');

        if ($this->tableExistsRaw($isoTable) && ! $this->tableExistsRaw($casesTable)) {
            $fks = $this->captureFksFor([$isoTable]);
            $this->dropFks($fks);
            $this->execRaw(sprintf(
                'RENAME TABLE %s TO %s',
                $this->db->protectIdentifiers($isoTable),
                $this->db->protectIdentifiers($casesTable)
            ));
            $this->recreateFks($fks, [$isoTable => $casesTable]);
        }

        if (! $this->tableExistsRaw($casesTable)) {
            return;
        }

        // Relax isolation-specific NOT NULL fields and add clearance columns.
        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `condition_code` VARCHAR(32) NULL,
             MODIFY COLUMN `isolation_start_date` DATE NULL,
             MODIFY COLUMN `isolation_days` SMALLINT(5) UNSIGNED NULL,
             MODIFY COLUMN `reported_by_user_id` BIGINT(20) UNSIGNED NULL,
             MODIFY COLUMN `clearance_status` ENUM('active_isolation','pending','cleared','hold_followup','hospitalized') NOT NULL DEFAULT 'pending'",
            $this->db->protectIdentifiers($casesTable)
        ));

        $cols = [
            'case_type'          => "ENUM('isolation','enrollment_clearance') NOT NULL DEFAULT 'isolation' AFTER `branch_id`",
            'school_year'        => 'VARCHAR(16) NULL',
            'semester'           => 'VARCHAR(24) NULL',
            'applicant_category' => "ENUM('freshman','transferee','returning','employee') NULL",
            'remarks'            => 'TEXT NULL',
            'labs_json'          => 'LONGTEXT NULL',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($casesTable, $col)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD COLUMN `%s` %s',
                    $this->db->protectIdentifiers($casesTable),
                    $col,
                    $def
                ));
            }
        }

        $labsByClr = [];
        if ($this->tableExistsRaw($clrLabsTable)) {
            foreach ($this->db->table('clinic_enrollment_clearance_labs')->get()->getResultArray() as $lr) {
                $labsByClr[(int) $lr['clearance_id']][(string) $lr['lab_key']] = (bool) $lr['is_completed'];
            }
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($clrLabsTable));
        }

        if ($this->tableExistsRaw($clrTable)) {
            $clrRows = $this->db->table('clinic_enrollment_clearances')->orderBy('id', 'ASC')->get()->getResultArray();
            foreach ($clrRows as $r) {
                $cid = (int) $r['id'];
                $this->db->table('clinic_cases')->insert([
                    'branch_id'          => (int) $r['branch_id'],
                    'case_type'          => 'enrollment_clearance',
                    'person_id'          => (int) $r['person_id'],
                    'school_year'        => $r['school_year'],
                    'semester'           => $r['semester'],
                    'applicant_category' => $r['applicant_category'],
                    'clearance_status'   => $r['clearance_status'],
                    'remarks'            => $r['remarks'],
                    'labs_json'          => isset($labsByClr[$cid]) ? json_encode($labsByClr[$cid]) : null,
                    'cleared_by_user_id' => $r['cleared_by_user_id'] !== null ? (int) $r['cleared_by_user_id'] : null,
                    'cleared_at'         => $r['cleared_at'],
                    'created_at'         => $r['created_at'],
                    'updated_at'         => $r['updated_at'],
                    'deleted_at'         => $r['deleted_at'],
                ]);
            }
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($clrTable));
        }
    }

    private function consolidateClinicStockLedger(): void
    {
        $opTable = $this->db->prefixTable('inventory_operations');
        $movTable = $this->db->prefixTable('stock_movements');
        $ledgerTable = $this->db->prefixTable('clinic_stock_ledger');

        // Drop append-only triggers before renaming/dropping.
        foreach (['inv_inventory_operations_update', 'inv_inventory_operations_delete', 'inv_stock_movements_update', 'inv_stock_movements_delete'] as $trg) {
            $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($this->constraintName($trg)));
        }

        if ($this->tableExistsRaw($movTable)) {
            $movFks = $this->captureFksFor([$movTable]);
            $this->dropFks($movFks);
        }

        if ($this->tableExistsRaw($opTable) && ! $this->tableExistsRaw($ledgerTable)) {
            $opFks = $this->captureFksFor([$opTable]);
            $this->dropFks($opFks);
            $this->execRaw(sprintf(
                'RENAME TABLE %s TO %s',
                $this->db->protectIdentifiers($opTable),
                $this->db->protectIdentifiers($ledgerTable)
            ));
            $this->recreateFks($opFks, [$opTable => $ledgerTable]);
        }

        if (! $this->tableExistsRaw($ledgerTable)) {
            return;
        }

        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `idempotency_key` VARCHAR(128) NULL,
             MODIFY COLUMN `payload_hash` CHAR(64) NULL,
             MODIFY COLUMN `actor_id` BIGINT(20) UNSIGNED NULL",
            $this->db->protectIdentifiers($ledgerTable)
        ));

        $cols = [
            'entry_kind'           => "ENUM('operation','movement') NOT NULL DEFAULT 'operation' AFTER `branch_id`",
            'batch_id'             => 'BIGINT(20) UNSIGNED NULL AFTER `medicine_id`',
            'operation_id'         => 'BIGINT(20) UNSIGNED NULL AFTER `batch_id`',
            'delta'                => 'BIGINT(20) NULL',
            'original_movement_id' => 'BIGINT(20) UNSIGNED NULL',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($ledgerTable, $col)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD COLUMN `%s` %s',
                    $this->db->protectIdentifiers($ledgerTable),
                    $col,
                    $def
                ));
            }
        }

        if ($this->tableExistsRaw($movTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, entry_kind, medicine_id, batch_id, operation_id, actor_id, type, delta, reason, original_movement_id, created_at)
                 SELECT branch_id, 'movement', medicine_id, batch_id, operation_id, actor_id, 'adjustment', delta, reason, original_movement_id, created_at
                 FROM %s",
                $this->db->protectIdentifiers($ledgerTable),
                $this->db->protectIdentifiers($movTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($movTable));
        }

        // Recreate append-only inventory protection triggers on clinic_stock_ledger.
        foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $suffix => $event) {
            $trg = $this->constraintName('inv_clinic_stock_ledger_' . $suffix);
            $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($trg));
            $this->execRaw(sprintf(
                "CREATE TRIGGER %s BEFORE %s ON %s FOR EACH ROW
                 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Inventory history is append-only; use a correction operation'",
                $this->db->protectIdentifiers($trg),
                $event,
                $this->db->protectIdentifiers($ledgerTable)
            ));
        }
    }

    private function foldAvailabilityExceptions(): void
    {
        $paTable = $this->db->prefixTable('provider_availability');
        $aeTable = $this->db->prefixTable('availability_exceptions');
        if (! $this->tableExistsRaw($paTable)) {
            return;
        }

        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `unit` ENUM('clinic','guidance') NULL,
             MODIFY COLUMN `day_of_week` TINYINT(3) UNSIGNED NULL,
             MODIFY COLUMN `start_time` TIME NULL,
             MODIFY COLUMN `end_time` TIME NULL",
            $this->db->protectIdentifiers($paTable)
        ));

        $cols = [
            'entry_type'        => "ENUM('weekly','exception') NOT NULL DEFAULT 'weekly' AFTER `branch_id`",
            'exception_date'    => 'DATE NULL',
            'is_unavailable'    => 'TINYINT(1) NOT NULL DEFAULT 0',
            'custom_start_time' => 'TIME NULL',
            'custom_end_time'   => 'TIME NULL',
            'reason'            => 'VARCHAR(255) NULL',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($paTable, $col)) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s ADD COLUMN `%s` %s',
                    $this->db->protectIdentifiers($paTable),
                    $col,
                    $def
                ));
            }
        }

        if ($this->tableExistsRaw($aeTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, entry_type, provider_user_id, staff_assignment_id, exception_date, is_unavailable, custom_start_time, custom_end_time, reason, is_active, created_at, updated_at)
                 SELECT branch_id, 'exception', provider_user_id, staff_assignment_id, exception_date, is_unavailable, custom_start_time, custom_end_time, reason, 1, created_at, updated_at
                 FROM %s",
                $this->db->protectIdentifiers($paTable),
                $this->db->protectIdentifiers($aeTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($aeTable));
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
            throw new RuntimeException('Phase 3 migration SQL failed: ' . ($err['message'] ?? 'unknown error') . ' | SQL: ' . $sql);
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
