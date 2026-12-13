<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Phase 5 Panel Alignment (BMG, Unified audit_logs & Platform Consolidation: -11 tables):
 * 1. Drop unused empty `bmg_process_logs`.
 * 2. Fold `bmg_rotation_schedule_slots` -> `bmg_rotation_schedules` (`slots_json`).
 * 3. Merge `bmg_rotation_commands` + `bmg_rotation_runs` -> `bmg_device_records` (`record_type`).
 * 4. Rename `audit_events` -> `audit_logs` (preserving SHA-256 hash chain & append-only triggers).
 * 5. Merge `engagement_target_year_levels` + `engagement_target_categories` -> `engagement_targets`.
 * 6. Merge `team_chat_message_mentions` + `team_chat_message_tasks` -> `team_chat_references`.
 * 7. Fold `archive_legal_holds` -> `archive_records` (`record_kind`).
 * 8. Fold `ai_dispatch_attempts` + `ai_snapshots` -> `ai_jobs` (`record_kind`).
 * 9. Fold `ai_reviews` + `ai_releases` -> `ai_insights` (`record_kind`).
 * 10. Fold `background_jobs_failed` -> `background_jobs`.
 */
final class ConsolidateBmgAuditLogsAndPlatformTables extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $this->consolidateBmg();
        $this->renameAuditEventsToAuditLogs();
        $this->consolidateEngagementTargets();
        $this->consolidateTeamChatReferences();
        $this->consolidateArchiveLegalHolds();
        $this->consolidateAiJobsAndInsights();
        $this->consolidateBackgroundJobsFailed();

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        throw new RuntimeException('Phase 5 BMG/audit/platform consolidation is forward-only.');
    }

    private function consolidateBmg(): void
    {
        // 1. Drop unused empty bmg_process_logs.
        $plTable = $this->db->prefixTable('bmg_process_logs');
        if ($this->tableExistsRaw($plTable)) {
            $fks = $this->captureFksFor([$plTable]);
            $this->dropFks($fks);
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($plTable));
        }

        // 2. Fold bmg_rotation_schedule_slots -> bmg_rotation_schedules.slots_json.
        $schedTable = $this->db->prefixTable('bmg_rotation_schedules');
        $slotsTable = $this->db->prefixTable('bmg_rotation_schedule_slots');
        if ($this->tableExistsRaw($schedTable)) {
            if (! $this->columnExistsRaw($schedTable, 'slots_json')) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `slots_json` TEXT NULL AFTER `pwm`', $this->db->protectIdentifiers($schedTable)));
            }
            if ($this->tableExistsRaw($slotsTable)) {
                $slotRows = $this->db->table('bmg_rotation_schedule_slots')
                    ->orderBy('branch_id', 'ASC')
                    ->orderBy('schedule_id', 'ASC')
                    ->orderBy('slot_order', 'ASC')
                    ->get()->getResultArray();
                $bySched = [];
                foreach ($slotRows as $sr) {
                    $key = (int) $sr['branch_id'] . ':' . (int) $sr['schedule_id'];
                    $bySched[$key][] = (string) $sr['run_time'];
                }
                foreach ($bySched as $key => $times) {
                    [$bid, $sid] = array_map('intval', explode(':', $key));
                    $this->db->table('bmg_rotation_schedules')
                        ->where('branch_id', $bid)
                        ->where('id', $sid)
                        ->update(['slots_json' => json_encode($times, JSON_UNESCAPED_SLASHES)]);
                }
                $fks = $this->captureFksFor([$slotsTable]);
                $this->dropFks($fks);
                $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($slotsTable));
            }
        }

        // 3. Merge bmg_rotation_commands + bmg_rotation_runs -> bmg_device_records.
        $cmdTable = $this->db->prefixTable('bmg_rotation_commands');
        $runTable = $this->db->prefixTable('bmg_rotation_runs');
        $recTable = $this->db->prefixTable('bmg_device_records');

        if ($this->tableExistsRaw($cmdTable) && ! $this->tableExistsRaw($recTable)) {
            $fks = $this->captureFksFor([$cmdTable]);
            $this->dropFks($fks);
            $this->execRaw(sprintf('RENAME TABLE %s TO %s', $this->db->protectIdentifiers($cmdTable), $this->db->protectIdentifiers($recTable)));
            $this->recreateFks($fks, [$cmdTable => $recTable]);
        }

        if ($this->tableExistsRaw($recTable)) {
            $this->execRaw(sprintf(
                "ALTER TABLE %s
                 MODIFY COLUMN `command` VARCHAR(16) NULL,
                 MODIFY COLUMN `status` VARCHAR(32) NOT NULL DEFAULT 'pending',
                 MODIFY COLUMN `created_by_user_id` BIGINT(20) UNSIGNED NULL,
                 MODIFY COLUMN `expires_at` DATETIME NULL",
                $this->db->protectIdentifiers($recTable)
            ));
            $cols = [
                'record_type' => "ENUM('command','run') NOT NULL DEFAULT 'command' AFTER `branch_id`",
                'run_uid'     => 'VARCHAR(64) NULL AFTER `device_id`',
                'motor_state' => 'VARCHAR(32) NULL AFTER `command`',
                'occurred_at' => 'DATETIME NULL AFTER `acknowledged_at`',
            ];
            foreach ($cols as $col => $def) {
                if (! $this->columnExistsRaw($recTable, $col)) {
                    $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($recTable), $col, $def));
                }
            }
            $uqRun = $this->constraintName('uniq_bmg_dev_rec_run');
            if (! $this->indexExistsRaw($recTable, $uqRun)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD UNIQUE KEY %s (`branch_id`, `device_id`, `run_uid`)', $this->db->protectIdentifiers($recTable), $this->db->protectIdentifiers($uqRun)));
            }
            $idxType = $this->constraintName('idx_bmg_dev_rec_type_unit');
            if (! $this->indexExistsRaw($recTable, $idxType)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD KEY %s (`branch_id`, `record_type`, `unit_id`, `occurred_at`)', $this->db->protectIdentifiers($recTable), $this->db->protectIdentifiers($idxType)));
            }

            if ($this->tableExistsRaw($runTable)) {
                $this->execRaw(sprintf(
                    "INSERT INTO %s (branch_id, record_type, unit_id, device_id, run_uid, motor_state, rotations, status, occurred_at, created_at)
                     SELECT branch_id, 'run', unit_id, device_id, run_uid, motor_state, rotations, motor_state, occurred_at, created_at
                     FROM %s",
                    $this->db->protectIdentifiers($recTable),
                    $this->db->protectIdentifiers($runTable)
                ));
                $fks = $this->captureFksFor([$runTable]);
                $this->dropFks($fks);
                $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($runTable));
            }
        }
    }

    private function renameAuditEventsToAuditLogs(): void
    {
        $oldTable = $this->db->prefixTable('audit_events');
        $newTable = $this->db->prefixTable('audit_logs');

        if (! $this->tableExistsRaw($oldTable) || $this->tableExistsRaw($newTable)) {
            return;
        }

        // Drop append-only triggers on audit_events before rename.
        $trigs = $this->db->query(
            'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ?',
            [$oldTable]
        )->getResultArray();
        foreach ($trigs as $tr) {
            $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers((string) $tr['TRIGGER_NAME']));
        }

        $fks = $this->captureFksFor([$oldTable]);
        $this->dropFks($fks);
        $this->execRaw(sprintf('RENAME TABLE %s TO %s', $this->db->protectIdentifiers($oldTable), $this->db->protectIdentifiers($newTable)));
        $this->recreateFks($fks, [$oldTable => $newTable]);

        // Recreate exact append-only triggers on audit_logs.
        $insTrig = $this->constraintName('audit_audit_logs_insert');
        $updTrig = $this->constraintName('audit_audit_logs_update');
        $delTrig = $this->constraintName('audit_audit_logs_delete');

        $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($insTrig));
        $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($updTrig));
        $this->execRaw('DROP TRIGGER IF EXISTS ' . $this->db->protectIdentifiers($delTrig));

        $this->execRaw(sprintf(
            "CREATE TRIGGER %s BEFORE INSERT ON %s FOR EACH ROW
             BEGIN
               IF NEW.hash_version IS NULL OR NEW.hash_version <> 2 THEN
                 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='New audit events require hash_version 2';
               END IF;
             END",
            $this->db->protectIdentifiers($insTrig),
            $this->db->protectIdentifiers($newTable)
        ));
        $this->execRaw(sprintf(
            "CREATE TRIGGER %s BEFORE UPDATE ON %s FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Audit history is append-only'",
            $this->db->protectIdentifiers($updTrig),
            $this->db->protectIdentifiers($newTable)
        ));
        $this->execRaw(sprintf(
            "CREATE TRIGGER %s BEFORE DELETE ON %s FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Audit history is append-only'",
            $this->db->protectIdentifiers($delTrig),
            $this->db->protectIdentifiers($newTable)
        ));
    }

    private function consolidateEngagementTargets(): void
    {
        $catTable = $this->db->prefixTable('engagement_target_categories');
        $yrTable  = $this->db->prefixTable('engagement_target_year_levels');
        $tgtTable = $this->db->prefixTable('engagement_targets');
        $annTable = $this->db->prefixTable('announcements');
        $srvTable = $this->db->prefixTable('surveys');

        if (! $this->tableExistsRaw($tgtTable)) {
            $this->execRaw(sprintf(
                "CREATE TABLE %s (
                    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `branch_id` INT(10) UNSIGNED NOT NULL,
                    `target_kind` ENUM('year_level','category') NOT NULL,
                    `announcement_id` BIGINT(20) UNSIGNED NULL,
                    `survey_id` BIGINT(20) UNSIGNED NULL,
                    `year_level` TINYINT(3) UNSIGNED NULL,
                    `student_category` VARCHAR(32) NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_et_ann_yr` (`branch_id`, `announcement_id`, `year_level`),
                    UNIQUE KEY `uq_et_srv_yr` (`branch_id`, `survey_id`, `year_level`),
                    UNIQUE KEY `uq_et_ann_cat` (`branch_id`, `announcement_id`, `student_category`),
                    UNIQUE KEY `uq_et_srv_cat` (`branch_id`, `survey_id`, `student_category`),
                    KEY `idx_et_ann` (`branch_id`, `announcement_id`, `target_kind`),
                    KEY `idx_et_srv` (`branch_id`, `survey_id`, `target_kind`),
                    CONSTRAINT `fk_et_announcement` FOREIGN KEY (`branch_id`, `announcement_id`) REFERENCES %s (`branch_id`, `id`) ON DELETE CASCADE,
                    CONSTRAINT `fk_et_survey` FOREIGN KEY (`branch_id`, `survey_id`) REFERENCES %s (`branch_id`, `id`) ON DELETE CASCADE,
                    CONSTRAINT `chk_et_single_parent` CHECK ((`announcement_id` IS NOT NULL) <> (`survey_id` IS NOT NULL))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                $this->db->protectIdentifiers($tgtTable),
                $this->db->protectIdentifiers($annTable),
                $this->db->protectIdentifiers($srvTable)
            ));
        }

        if ($this->tableExistsRaw($yrTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, target_kind, announcement_id, survey_id, year_level)
                 SELECT branch_id, 'year_level', announcement_id, survey_id, year_level FROM %s",
                $this->db->protectIdentifiers($tgtTable),
                $this->db->protectIdentifiers($yrTable)
            ));
            $fks = $this->captureFksFor([$yrTable]);
            $this->dropFks($fks);
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($yrTable));
        }

        if ($this->tableExistsRaw($catTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, target_kind, announcement_id, survey_id, student_category)
                 SELECT branch_id, 'category', announcement_id, survey_id, student_category FROM %s",
                $this->db->protectIdentifiers($tgtTable),
                $this->db->protectIdentifiers($catTable)
            ));
            $fks = $this->captureFksFor([$catTable]);
            $this->dropFks($fks);
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($catTable));
        }
    }

    private function consolidateTeamChatReferences(): void
    {
        $menTable  = $this->db->prefixTable('team_chat_message_mentions');
        $tskTable  = $this->db->prefixTable('team_chat_message_tasks');
        $refTable  = $this->db->prefixTable('team_chat_references');
        $msgTable  = $this->db->prefixTable('team_chat_messages');
        $usrTable  = $this->db->prefixTable('user_accounts');
        $taskTable = $this->db->prefixTable('team_tasks');

        if (! $this->tableExistsRaw($refTable)) {
            $this->execRaw(sprintf(
                "CREATE TABLE %s (
                    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `branch_id` INT(10) UNSIGNED NOT NULL,
                    `unit` VARCHAR(16) NOT NULL,
                    `message_id` BIGINT(20) UNSIGNED NOT NULL,
                    `ref_kind` ENUM('mention','task') NOT NULL,
                    `user_id` BIGINT(20) UNSIGNED NULL,
                    `start_offset` SMALLINT(5) UNSIGNED NULL,
                    `length` SMALLINT(5) UNSIGNED NULL,
                    `task_id` BIGINT(20) UNSIGNED NULL,
                    `position` SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_tcr_mention` (`branch_id`, `unit`, `message_id`, `ref_kind`, `start_offset`),
                    UNIQUE KEY `uq_tcr_task` (`branch_id`, `unit`, `message_id`, `ref_kind`, `task_id`),
                    KEY `idx_tcr_user` (`branch_id`, `user_id`, `message_id`),
                    KEY `idx_tcr_order` (`branch_id`, `unit`, `message_id`, `ref_kind`, `position`),
                    KEY `fk_tcr_task` (`branch_id`, `unit`, `task_id`),
                    CONSTRAINT `fk_tcr_message` FOREIGN KEY (`branch_id`, `unit`, `message_id`) REFERENCES %s (`branch_id`, `unit`, `id`) ON DELETE CASCADE,
                    CONSTRAINT `fk_tcr_user` FOREIGN KEY (`branch_id`, `user_id`) REFERENCES %s (`branch_id`, `id`),
                    CONSTRAINT `fk_tcr_task` FOREIGN KEY (`branch_id`, `unit`, `task_id`) REFERENCES %s (`branch_id`, `unit`, `id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                $this->db->protectIdentifiers($refTable),
                $this->db->protectIdentifiers($msgTable),
                $this->db->protectIdentifiers($usrTable),
                $this->db->protectIdentifiers($taskTable)
            ));
        }

        if ($this->tableExistsRaw($menTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, unit, message_id, ref_kind, user_id, start_offset, length)
                 SELECT branch_id, unit, message_id, 'mention', user_id, start_offset, length FROM %s",
                $this->db->protectIdentifiers($refTable),
                $this->db->protectIdentifiers($menTable)
            ));
            $fks = $this->captureFksFor([$menTable]);
            $this->dropFks($fks);
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($menTable));
        }

        if ($this->tableExistsRaw($tskTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, unit, message_id, ref_kind, task_id, position)
                 SELECT branch_id, unit, message_id, 'task', task_id, position FROM %s",
                $this->db->protectIdentifiers($refTable),
                $this->db->protectIdentifiers($tskTable)
            ));
            $fks = $this->captureFksFor([$tskTable]);
            $this->dropFks($fks);
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($tskTable));
        }
    }

    private function consolidateArchiveLegalHolds(): void
    {
        $recTable  = $this->db->prefixTable('archive_records');
        $holdTable = $this->db->prefixTable('archive_legal_holds');

        if (! $this->tableExistsRaw($recTable)) {
            return;
        }

        $this->execRaw(sprintf(
            "ALTER TABLE %s
             MODIFY COLUMN `reason` VARCHAR(1000) NOT NULL,
             MODIFY COLUMN `archived_at` DATETIME NULL",
            $this->db->protectIdentifiers($recTable)
        ));

        $cols = [
            'record_kind'       => "ENUM('archive','legal_hold') NOT NULL DEFAULT 'archive' AFTER `branch_id`",
            'reference_code'    => 'VARCHAR(64) NULL AFTER `reason`',
            'placed_by_user_id' => 'BIGINT(20) UNSIGNED NULL AFTER `reference_code`',
            'placed_at'         => 'DATETIME NULL AFTER `placed_by_user_id`',
            'lifted_by_user_id' => 'BIGINT(20) UNSIGNED NULL AFTER `placed_at`',
            'lifted_at'         => 'DATETIME NULL AFTER `lifted_by_user_id`',
            'lift_reason'       => 'VARCHAR(500) NULL AFTER `lifted_at`',
            'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `lift_reason`',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($recTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($recTable), $col, $def));
            }
        }

        $idxHold = $this->constraintName('idx_archive_hold_lookup');
        if (! $this->indexExistsRaw($recTable, $idxHold)) {
            $this->execRaw(sprintf('ALTER TABLE %s ADD KEY %s (`branch_id`, `record_kind`, `entity_type`, `entity_id`, `is_active`)', $this->db->protectIdentifiers($recTable), $this->db->protectIdentifiers($idxHold)));
        }

        if ($this->tableExistsRaw($holdTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, record_kind, module, entity_type, entity_id, record_ref, state, reason, reference_code, placed_by_user_id, placed_at, lifted_by_user_id, lifted_at, lift_reason, is_active, created_at, updated_at)
                 SELECT branch_id, 'legal_hold', module, entity_type, entity_id, record_ref, IF(is_active = 1, 'held', 'lifted'), reason, reference_code, placed_by_user_id, placed_at, lifted_by_user_id, lifted_at, lift_reason, is_active, created_at, updated_at
                 FROM %s",
                $this->db->protectIdentifiers($recTable),
                $this->db->protectIdentifiers($holdTable)
            ));
            $fks = $this->captureFksFor([$holdTable]);
            $this->dropFks($fks);
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($holdTable));
        }
    }

    private function consolidateAiJobsAndInsights(): void
    {
        $jobsTable = $this->db->prefixTable('ai_jobs');
        $dispTable = $this->db->prefixTable('ai_dispatch_attempts');
        $snapTable = $this->db->prefixTable('ai_snapshots');
        $insTable  = $this->db->prefixTable('ai_insights');
        $revTable  = $this->db->prefixTable('ai_reviews');
        $relTable  = $this->db->prefixTable('ai_releases');

        // A. Fold ai_snapshots + ai_dispatch_attempts -> ai_jobs.
        if ($this->tableExistsRaw($jobsTable)) {
            // Drop FKs touching ai_snapshots and ai_dispatch_attempts first.
            $dropTargets = array_values(array_filter([$snapTable, $dispTable], fn (string $t): bool => $this->tableExistsRaw($t)));
            if ($dropTargets !== []) {
                $fks = $this->captureFksFor($dropTargets);
                $this->dropFks($fks);
            }

            $this->execRaw(sprintf(
                "ALTER TABLE %s
                 MODIFY COLUMN `snapshot_id` BIGINT(20) UNSIGNED NULL,
                 MODIFY COLUMN `actor_id` BIGINT(20) UNSIGNED NULL,
                 MODIFY COLUMN `profile_revision` VARCHAR(64) NULL,
                 MODIFY COLUMN `model` VARCHAR(191) NULL,
                 MODIFY COLUMN `dedupe_key` VARCHAR(64) NULL,
                 MODIFY COLUMN `budget_key` VARCHAR(64) NULL,
                 MODIFY COLUMN `status` VARCHAR(24) NULL,
                 MODIFY COLUMN `created_at` DATETIME NULL,
                 MODIFY COLUMN `updated_at` DATETIME NULL,
                 MODIFY COLUMN `expires_at` DATETIME NULL",
                $this->db->protectIdentifiers($jobsTable)
            ));

            $jobCols = [
                'record_kind'                => "ENUM('job','snapshot','dispatch_attempt') NOT NULL DEFAULT 'job' AFTER `branch_id`",
                // Snapshot fields
                'period'                     => 'VARCHAR(7) NULL',
                'analysis_code'              => 'VARCHAR(64) NULL',
                'schema_version'             => 'VARCHAR(32) NULL',
                'disclosure_version'         => 'VARCHAR(32) NULL',
                'fingerprint'                => 'VARCHAR(64) NULL',
                'payload'                    => 'TEXT NULL',
                'materialization_generation' => 'BIGINT(20) UNSIGNED NULL',
                // Dispatch attempt fields
                'job_id'                     => 'BIGINT(20) UNSIGNED NULL',
                'day'                        => 'DATE NULL',
                'slot'                       => 'INT(10) UNSIGNED NULL',
                'reserved_at'                => 'DATETIME NULL',
            ];
            foreach ($jobCols as $col => $def) {
                if (! $this->columnExistsRaw($jobsTable, $col)) {
                    $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($jobsTable), $col, $def));
                }
            }

            // Add unique keys for snapshot and dispatch rows (NULLs do not collide in MariaDB).
            $indexes = [
                'ai_snapshot_analysis_release' => 'ADD UNIQUE KEY `ai_snapshot_analysis_release` (`branch_id`, `unit`, `analysis_code`, `period`)',
                'ai_dispatch_day_slot'         => 'ADD UNIQUE KEY `ai_dispatch_day_slot` (`branch_id`, `day`, `slot`)',
                'ai_dispatch_job'              => 'ADD UNIQUE KEY `ai_dispatch_job` (`branch_id`, `unit`, `job_id`)',
                'idx_ai_jobs_kind_unit_exp'    => 'ADD KEY `idx_ai_jobs_kind_unit_exp` (`branch_id`, `record_kind`, `unit`, `expires_at`)',
            ];
            foreach ($indexes as $idxName => $ddl) {
                if (! $this->indexExistsRaw($jobsTable, $idxName)) {
                    $this->execRaw(sprintf('ALTER TABLE %s %s', $this->db->protectIdentifiers($jobsTable), $ddl));
                }
            }

            // Copy ai_snapshots -> ai_jobs (remapping snapshot_id on ai_jobs & ai_insights).
            if ($this->tableExistsRaw($snapTable)) {
                $snaps = $this->db->table('ai_snapshots')->orderBy('id', 'ASC')->get()->getResultArray();
                $snapIdMap = [];
                foreach ($snaps as $s) {
                    $oldId = (int) $s['id'];
                    $this->db->table('ai_jobs')->insert([
                        'branch_id'                  => (int) $s['branch_id'],
                        'record_kind'                => 'snapshot',
                        'unit'                       => (string) $s['unit'],
                        'period'                     => $s['period'],
                        'analysis_code'              => $s['analysis_code'] ?? 'clinic.activity',
                        'schema_version'             => $s['schema_version'],
                        'disclosure_version'         => $s['disclosure_version'],
                        'fingerprint'                => $s['fingerprint'],
                        'payload'                    => $s['payload'],
                        'materialization_generation' => $s['materialization_generation'] ?? 1,
                        'created_at'                 => $s['created_at'],
                        'updated_at'                 => $s['created_at'],
                        'expires_at'                 => $s['expires_at'],
                    ]);
                    $snapIdMap[$oldId] = (int) $this->db->insertID();
                }

                if ($snapIdMap !== []) {
                    $offset = 1000000000;
                    foreach ($snapIdMap as $oldId => $newId) {
                        $this->db->query(sprintf('UPDATE %s SET snapshot_id = ? WHERE record_kind = \'job\' AND snapshot_id = ?', $this->db->protectIdentifiers($jobsTable)), [$newId + $offset, $oldId]);
                        if ($this->tableExistsRaw($insTable)) {
                            $this->db->query(sprintf('UPDATE %s SET snapshot_id = ? WHERE snapshot_id = ?', $this->db->protectIdentifiers($insTable)), [$newId + $offset, $oldId]);
                        }
                    }
                    $this->db->query(sprintf('UPDATE %s SET snapshot_id = snapshot_id - ? WHERE record_kind = \'job\' AND snapshot_id >= ?', $this->db->protectIdentifiers($jobsTable)), [$offset, $offset]);
                    if ($this->tableExistsRaw($insTable)) {
                        $this->db->query(sprintf('UPDATE %s SET snapshot_id = snapshot_id - ? WHERE snapshot_id >= ?', $this->db->protectIdentifiers($insTable)), [$offset, $offset]);
                    }
                }

                $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($snapTable));
            }

            // Copy ai_dispatch_attempts -> ai_jobs.
            if ($this->tableExistsRaw($dispTable)) {
                $this->execRaw(sprintf(
                    "INSERT INTO %s (branch_id, record_kind, unit, job_id, day, slot, reserved_at, created_at)
                     SELECT branch_id, 'dispatch_attempt', unit, job_id, day, slot, reserved_at, reserved_at
                     FROM %s",
                    $this->db->protectIdentifiers($jobsTable),
                    $this->db->protectIdentifiers($dispTable)
                ));
                $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($dispTable));
            }
        }

        // B. Fold ai_reviews + ai_releases -> ai_insights.
        if ($this->tableExistsRaw($insTable)) {
            $dropInsTargets = array_values(array_filter([$revTable, $relTable], fn (string $t): bool => $this->tableExistsRaw($t)));
            if ($dropInsTargets !== []) {
                $fks = $this->captureFksFor($dropInsTargets);
                $this->dropFks($fks);
            }

            $this->execRaw(sprintf(
                "ALTER TABLE %s
                 MODIFY COLUMN `job_id` BIGINT(20) UNSIGNED NULL,
                 MODIFY COLUMN `snapshot_id` BIGINT(20) UNSIGNED NULL,
                 MODIFY COLUMN `status` VARCHAR(24) NULL DEFAULT 'draft',
                 MODIFY COLUMN `version` INT(10) UNSIGNED NULL DEFAULT 1,
                 MODIFY COLUMN `updated_at` DATETIME NULL,
                 MODIFY COLUMN `expires_at` DATETIME NULL",
                $this->db->protectIdentifiers($insTable)
            ));

            $insCols = [
                'record_kind' => "ENUM('insight','review','release') NOT NULL DEFAULT 'insight' AFTER `branch_id`",
                // Review fields
                'insight_id'  => 'BIGINT(20) UNSIGNED NULL',
                'actor_id'    => 'BIGINT(20) UNSIGNED NULL',
                'decision'    => 'VARCHAR(16) NULL',
                'reason'      => 'VARCHAR(32) NULL',
                // Release fields
                'metric_code' => 'VARCHAR(64) NULL',
                'month'       => 'VARCHAR(7) NULL',
                'fingerprint' => 'VARCHAR(64) NULL',
            ];
            foreach ($insCols as $col => $def) {
                if (! $this->columnExistsRaw($insTable, $col)) {
                    $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($insTable), $col, $def));
                }
            }

            $insIndexes = [
                'ai_review_version'  => 'ADD UNIQUE KEY `ai_review_version` (`branch_id`, `unit`, `insight_id`, `version`)',
                'ai_monthly_release' => 'ADD UNIQUE KEY `ai_monthly_release` (`branch_id`, `unit`, `metric_code`, `month`)',
                'idx_ai_ins_kind'    => 'ADD KEY `idx_ai_ins_kind` (`branch_id`, `record_kind`, `unit`, `id`)',
            ];
            foreach ($insIndexes as $idxName => $ddl) {
                if (! $this->indexExistsRaw($insTable, $idxName)) {
                    $this->execRaw(sprintf('ALTER TABLE %s %s', $this->db->protectIdentifiers($insTable), $ddl));
                }
            }

            if ($this->tableExistsRaw($revTable)) {
                $this->execRaw(sprintf(
                    "INSERT INTO %s (branch_id, record_kind, unit, insight_id, actor_id, version, decision, reason, created_at)
                     SELECT branch_id, 'review', unit, insight_id, actor_id, version, decision, reason, created_at
                     FROM %s",
                    $this->db->protectIdentifiers($insTable),
                    $this->db->protectIdentifiers($revTable)
                ));
                $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($revTable));
            }

            if ($this->tableExistsRaw($relTable)) {
                $this->execRaw(sprintf(
                    "INSERT INTO %s (branch_id, record_kind, unit, metric_code, month, fingerprint, created_at)
                     SELECT branch_id, 'release', unit, metric_code, month, fingerprint, created_at
                     FROM %s",
                    $this->db->protectIdentifiers($insTable),
                    $this->db->protectIdentifiers($relTable)
                ));
                $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($relTable));
            }
        }
    }

    private function consolidateBackgroundJobsFailed(): void
    {
        $bgTable     = $this->db->prefixTable('background_jobs');
        $failedTable = $this->db->prefixTable('background_jobs_failed');

        if (! $this->tableExistsRaw($bgTable)) {
            return;
        }

        $cols = [
            'source_job_id' => 'BIGINT(20) UNSIGNED NULL AFTER `branch_id`',
            'error_class'   => 'VARCHAR(191) NULL AFTER `last_error`',
            'error_summary' => 'VARCHAR(512) NULL AFTER `error_class`',
            'failed_at'     => 'DATETIME NULL AFTER `error_summary`',
        ];
        foreach ($cols as $col => $def) {
            if (! $this->columnExistsRaw($bgTable, $col)) {
                $this->execRaw(sprintf('ALTER TABLE %s ADD COLUMN `%s` %s', $this->db->protectIdentifiers($bgTable), $col, $def));
            }
        }

        $idxFailed = $this->constraintName('idx_bgj_tenant_failed');
        if (! $this->indexExistsRaw($bgTable, $idxFailed)) {
            $this->execRaw(sprintf('ALTER TABLE %s ADD KEY %s (`branch_id`, `status`, `failed_at`)', $this->db->protectIdentifiers($bgTable), $this->db->protectIdentifiers($idxFailed)));
        }

        if ($this->tableExistsRaw($failedTable)) {
            $this->execRaw(sprintf(
                "INSERT INTO %s (branch_id, source_job_id, queue, job_class, payload_json, status, attempts, max_attempts, available_at, last_error, error_class, error_summary, failed_at, created_at, updated_at)
                 SELECT branch_id, source_job_id, queue, job_class, payload_json, 'failed_dlq', attempts, attempts, failed_at, error_summary, error_class, error_summary, failed_at, failed_at, failed_at
                 FROM %s",
                $this->db->protectIdentifiers($bgTable),
                $this->db->protectIdentifiers($failedTable)
            ));
            $this->execRaw('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers($failedTable));
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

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

    private function indexExistsRaw(string $table, string $index): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $index]
        )->getRowArray();

        return $row !== null;
    }

    private function constraintName(string $base): string
    {
        $prefix = $this->db->getPrefix();

        return $prefix !== '' ? $prefix . $base : $base;
    }

    /**
     * @param list<string> $tables
     * @return list<array<string, mixed>>
     */
    private function captureFksFor(array $tables): array
    {
        if ($tables === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($tables), '?'));
        $rows = $this->db->query(
            "SELECT kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.COLUMN_NAME, kcu.ORDINAL_POSITION,
                    kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME,
                    rc.UPDATE_RULE, rc.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE kcu
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA
              AND rc.TABLE_NAME = kcu.TABLE_NAME
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE kcu.TABLE_SCHEMA = DATABASE()
               AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
               AND (kcu.TABLE_NAME IN ({$placeholders}) OR kcu.REFERENCED_TABLE_NAME IN ({$placeholders}))
             ORDER BY kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION",
            array_merge($tables, $tables)
        )->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $key = $row['TABLE_NAME'] . '::' . $row['CONSTRAINT_NAME'];
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'table'      => (string) $row['TABLE_NAME'],
                    'name'       => (string) $row['CONSTRAINT_NAME'],
                    'cols'       => [],
                    'ref_table'  => (string) $row['REFERENCED_TABLE_NAME'],
                    'ref_cols'   => [],
                    'on_update'  => (string) $row['UPDATE_RULE'],
                    'on_delete'  => (string) $row['DELETE_RULE'],
                ];
            }
            $grouped[$key]['cols'][] = (string) $row['COLUMN_NAME'];
            $grouped[$key]['ref_cols'][] = (string) $row['REFERENCED_COLUMN_NAME'];
        }

        return array_values($grouped);
    }

    /** @param list<array<string, mixed>> $fks */
    private function dropFks(array $fks): void
    {
        foreach ($fks as $fk) {
            $exists = $this->db->query(
                "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY' LIMIT 1",
                [$fk['table'], $fk['name']]
            )->getRowArray();
            if ($exists !== null) {
                $this->execRaw(sprintf(
                    'ALTER TABLE %s DROP FOREIGN KEY %s',
                    $this->db->protectIdentifiers($fk['table']),
                    $this->db->protectIdentifiers($fk['name'])
                ));
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $fks
     * @param array<string, string> $tableRenames
     */
    private function recreateFks(array $fks, array $tableRenames = []): void
    {
        foreach ($fks as $fk) {
            $table    = $tableRenames[$fk['table']] ?? $fk['table'];
            $refTable = $tableRenames[$fk['ref_table']] ?? $fk['ref_table'];
            if (! $this->tableExistsRaw($table) || ! $this->tableExistsRaw($refTable)) {
                continue;
            }
            $cols = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $fk['cols']));
            $refCols = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $fk['ref_cols']));
            $sql = sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s)',
                $this->db->protectIdentifiers($table),
                $this->db->protectIdentifiers($fk['name']),
                $cols,
                $this->db->protectIdentifiers($refTable),
                $refCols
            );
            if ($fk['on_delete'] !== '' && $fk['on_delete'] !== 'RESTRICT') {
                $sql .= ' ON DELETE ' . $fk['on_delete'];
            }
            if ($fk['on_update'] !== '' && $fk['on_update'] !== 'RESTRICT') {
                $sql .= ' ON UPDATE ' . $fk['on_update'];
            }
            $this->execRaw($sql);
        }
    }

    private function execRaw(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            $err = $this->db->error();
            throw new RuntimeException('Phase 5 SQL error: ' . ($err['message'] ?? 'unknown') . ' | SQL: ' . $sql);
        }
    }
}
