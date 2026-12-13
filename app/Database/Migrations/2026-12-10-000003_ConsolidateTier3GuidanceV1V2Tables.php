<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Tier 3 Guidance V1/V2 Consolidation (100 -> 98 active application tables, preserving 1NF/3NF & encryption):
 * 1. Unify guidance_episodes into counselling_cases (adding intake_referral_id, closure_reason,
 *    closure_notes_cipher, 'transferred' status) and repoint all episode_id composite FKs.
 * 2. Fold guidance_followups into counselling_sessions (entry_type = 'session' | 'followup'),
 *    preserving AES-GCM encrypted completion_notes_* columns and case_id composite FK.
 */
final class ConsolidateTier3GuidanceV1V2Tables extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $this->unifyGuidanceEpisodesIntoCounsellingCases();
        $this->foldGuidanceFollowupsIntoCounsellingSessions();

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        throw new RuntimeException('Tier 3 Guidance consolidation is forward-only.');
    }

    private function unifyGuidanceEpisodesIntoCounsellingCases(): void
    {
        if (! $this->db->tableExists('counselling_cases')) {
            return;
        }

        $this->sql(
            "ALTER TABLE {counselling_cases}
             MODIFY COLUMN `status` ENUM('open','active','monitoring','closed','transferred') NOT NULL DEFAULT 'open'"
        );

        $columns = [
            'intake_referral_id'   => 'BIGINT(20) UNSIGNED NULL',
            'closure_reason'       => 'VARCHAR(255) NULL',
            'closure_notes_cipher' => 'TEXT NULL',
        ];
        foreach ($columns as $col => $definition) {
            if (! $this->db->fieldExists($col, 'counselling_cases')) {
                $this->sql("ALTER TABLE {counselling_cases} ADD COLUMN `{$col}` {$definition}");
            }
        }

        $this->ensureUniqueKey('counselling_cases', 'uq_cc_tenant_id', ['tenant_id', 'id']);
        $this->ensureUniqueKey('counselling_cases', 'uq_cc_tenant_id_person', ['tenant_id', 'id', 'person_id']);

        if ($this->db->tableExists('guidance_intake_referrals')) {
            $this->ensureUniqueKey('guidance_intake_referrals', 'uq_gir_tenant_id', ['tenant_id', 'id']);
            $fkIntake = $this->constraintName('fk_cc_intake_referral');
            if (! $this->constraintExists('counselling_cases', $fkIntake)) {
                $this->sql(
                    'ALTER TABLE {counselling_cases} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkIntake) .
                    ' FOREIGN KEY (tenant_id, intake_referral_id) REFERENCES {guidance_intake_referrals}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        if (! $this->db->tableExists('guidance_episodes')) {
            return;
        }

        $childTables = [
            'appointments',
            'guidance_call_slips',
            'guidance_evaluation_tokens',
            'guidance_form_instances',
        ];
        foreach ($childTables as $child) {
            if ($this->db->tableExists($child)) {
                $this->dropFksReferencing($child, 'guidance_episodes');
            }
        }

        $episodes = $this->db->table('guidance_episodes')->orderBy('id', 'ASC')->get()->getResultArray();
        foreach ($episodes as $ep) {
            $oldEpId = (int) $ep['id'];
            $tenantId = (int) $ep['tenant_id'];
            $linkedCaseId = $ep['case_id'] !== null ? (int) $ep['case_id'] : null;

            if ($linkedCaseId !== null && $linkedCaseId > 0) {
                $this->db->table('counselling_cases')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $linkedCaseId)
                    ->update([
                        'intake_referral_id'   => $ep['intake_referral_id'],
                        'closure_reason'       => $ep['closure_reason'],
                        'closure_notes_cipher' => $ep['closure_notes_cipher'],
                    ]);
                $newCaseId = $linkedCaseId;
            } else {
                $counsellorId = $ep['primary_counselor_user_id'] !== null ? (int) $ep['primary_counselor_user_id'] : 1;
                $caseNum = sprintf('CASE-EP-%06d', $oldEpId);
                $this->db->table('counselling_cases')->insert([
                    'tenant_id'            => $tenantId,
                    'person_id'            => (int) $ep['person_id'],
                    'counsellor_user_id'   => $counsellorId,
                    'case_number'          => $caseNum,
                    'title'                => 'Guidance Episode #' . $oldEpId,
                    'category'             => 'personal',
                    'status'               => (string) $ep['status'],
                    'opened_at'            => (string) $ep['opened_at'],
                    'closed_at'            => $ep['closed_at'],
                    'intake_referral_id'   => $ep['intake_referral_id'],
                    'closure_reason'       => $ep['closure_reason'],
                    'closure_notes_cipher' => $ep['closure_notes_cipher'],
                    'created_at'           => (string) $ep['created_at'],
                    'updated_at'           => (string) $ep['updated_at'],
                    'deleted_at'           => $ep['deleted_at'],
                ]);
                $newCaseId = (int) $this->db->insertID();
            }

            foreach ($childTables as $child) {
                if ($this->db->tableExists($child) && $this->db->fieldExists('episode_id', $child)) {
                    $this->db->table($child)
                        ->where('tenant_id', $tenantId)
                        ->where('episode_id', $oldEpId)
                        ->update(['episode_id' => $newCaseId]);
                }
            }
        }

        // Re-add composite FKs pointing to counselling_cases(tenant_id, id) / (tenant_id, id, person_id).
        if ($this->db->tableExists('appointments') && $this->db->fieldExists('episode_id', 'appointments')) {
            $fk = $this->constraintName('fk_appt_episode_case');
            if (! $this->constraintExists('appointments', $fk)) {
                $this->sql(
                    'ALTER TABLE {appointments} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fk) .
                    ' FOREIGN KEY (tenant_id, episode_id) REFERENCES {counselling_cases}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        if ($this->db->tableExists('guidance_call_slips') && $this->db->fieldExists('episode_id', 'guidance_call_slips')) {
            $fk1 = $this->constraintName('fk_gcs_episode_case');
            if (! $this->constraintExists('guidance_call_slips', $fk1)) {
                $this->sql(
                    'ALTER TABLE {guidance_call_slips} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fk1) .
                    ' FOREIGN KEY (tenant_id, episode_id) REFERENCES {counselling_cases}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
            $fk2 = $this->constraintName('fk_gcs_episode_case_person');
            if (! $this->constraintExists('guidance_call_slips', $fk2)) {
                $this->sql(
                    'ALTER TABLE {guidance_call_slips} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fk2) .
                    ' FOREIGN KEY (tenant_id, episode_id, person_id) REFERENCES {counselling_cases}(tenant_id, id, person_id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        if ($this->db->tableExists('guidance_evaluation_tokens') && $this->db->fieldExists('episode_id', 'guidance_evaluation_tokens')) {
            $fk = $this->constraintName('fk_gevt_episode_case');
            if (! $this->constraintExists('guidance_evaluation_tokens', $fk)) {
                $this->sql(
                    'ALTER TABLE {guidance_evaluation_tokens} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fk) .
                    ' FOREIGN KEY (tenant_id, episode_id) REFERENCES {counselling_cases}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        if ($this->db->tableExists('guidance_form_instances') && $this->db->fieldExists('episode_id', 'guidance_form_instances')) {
            $fk1 = $this->constraintName('fk_gfi_episode_case');
            if (! $this->constraintExists('guidance_form_instances', $fk1)) {
                $this->sql(
                    'ALTER TABLE {guidance_form_instances} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fk1) .
                    ' FOREIGN KEY (tenant_id, episode_id) REFERENCES {counselling_cases}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
            $fk2 = $this->constraintName('fk_gfi_episode_case_person');
            if (! $this->constraintExists('guidance_form_instances', $fk2)) {
                $this->sql(
                    'ALTER TABLE {guidance_form_instances} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fk2) .
                    ' FOREIGN KEY (tenant_id, episode_id, person_id) REFERENCES {counselling_cases}(tenant_id, id, person_id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        $this->sql('DROP TABLE IF EXISTS {guidance_episodes}');
    }

    private function foldGuidanceFollowupsIntoCounsellingSessions(): void
    {
        if (! $this->db->tableExists('counselling_sessions')) {
            return;
        }

        $this->sql(
            "ALTER TABLE {counselling_sessions}
             MODIFY COLUMN `session_number` INT(10) UNSIGNED NULL,
             MODIFY COLUMN `counsellor_user_id` BIGINT(20) UNSIGNED NULL,
             MODIFY COLUMN `started_at` DATETIME NULL,
             MODIFY COLUMN `status` ENUM('scheduled','in_progress','pending','completed','missed','cancelled') NOT NULL DEFAULT 'scheduled'"
        );

        $columns = [
            'entry_type'                   => "ENUM('session','followup') NOT NULL DEFAULT 'session'",
            'parent_session_id'            => 'BIGINT(20) UNSIGNED NULL',
            'due_date'                     => 'DATE NULL',
            'action_plan'                  => 'TEXT NULL',
            'completed_at'                 => 'DATETIME NULL',
            'completed_by'                 => 'BIGINT(20) UNSIGNED NULL',
            'completion_notes_cipher'      => 'VARBINARY(8000) NULL',
            'completion_notes_nonce'       => 'BINARY(12) NULL',
            'completion_notes_tag'         => 'BINARY(16) NULL',
            'completion_notes_key_version' => 'INT(10) UNSIGNED NULL',
        ];
        foreach ($columns as $col => $definition) {
            if (! $this->db->fieldExists($col, 'counselling_sessions')) {
                $this->sql("ALTER TABLE {counselling_sessions} ADD COLUMN `{$col}` {$definition}");
            }
        }

        $this->ensureUniqueKey('counselling_sessions', 'uq_cs_tenant_id', ['tenant_id', 'id']);

        $fkParent = $this->constraintName('fk_cs_parent_session');
        if (! $this->constraintExists('counselling_sessions', $fkParent)) {
            $this->sql(
                'ALTER TABLE {counselling_sessions} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkParent) .
                ' FOREIGN KEY (tenant_id, parent_session_id) REFERENCES {counselling_sessions}(tenant_id, id)' .
                ' ON DELETE RESTRICT ON UPDATE RESTRICT'
            );
        }

        $fkCompletedBy = $this->constraintName('fk_cs_completed_by');
        if ($this->db->tableExists('users') && ! $this->constraintExists('counselling_sessions', $fkCompletedBy)) {
            $this->sql(
                'ALTER TABLE {counselling_sessions} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkCompletedBy) .
                ' FOREIGN KEY (completed_by) REFERENCES {users}(id) ON DELETE SET NULL ON UPDATE RESTRICT'
            );
        }

        $idxFollowup = $this->constraintName('idx_cs_case_entry_status');
        if (! $this->hasIndexName('counselling_sessions', $idxFollowup)) {
            $this->sql(
                'ALTER TABLE {counselling_sessions} ADD INDEX ' . $this->db->protectIdentifiers($idxFollowup) .
                ' (tenant_id, case_id, entry_type, status, due_date)'
            );
        }

        if ($this->db->tableExists('guidance_followups')) {
            $origCount = (int) $this->db->table('guidance_followups')->countAllResults();
            if ($origCount > 0) {
                $this->sql(
                    "INSERT INTO {counselling_sessions}
                        (tenant_id, case_id, entry_type, parent_session_id, session_number, session_type,
                         counsellor_user_id, status, started_at, due_date, action_plan, completed_at, completed_by,
                         completion_notes_cipher, completion_notes_nonce, completion_notes_tag, completion_notes_key_version,
                         created_at, updated_at)
                     SELECT
                        tenant_id, case_id, 'followup', session_id, NULL, 'follow_up',
                        NULL, status, NULL, due_date, action_plan, completed_at, completed_by,
                        completion_notes_cipher, completion_notes_nonce, completion_notes_tag, completion_notes_key_version,
                        created_at, updated_at
                     FROM {guidance_followups}
                     ORDER BY id ASC"
                );

                $migrated = (int) $this->db->table('counselling_sessions')
                    ->where('entry_type', 'followup')
                    ->countAllResults();
                if ($migrated < $origCount) {
                    throw new RuntimeException("Follow-up backfill mismatch: expected {$origCount}, got {$migrated}.");
                }
            }

            $this->sql('DROP TABLE IF EXISTS {guidance_followups}');
        }
    }

    private function sql(string $sql, array $binds = []): void
    {
        $resolved = preg_replace_callback(
            '/\{([a-zA-Z0-9_]+)\}/',
            fn (array $m): string => $this->db->protectIdentifiers($this->db->prefixTable($m[1])),
            $sql
        );
        if ($this->db->query((string) $resolved, $binds) === false) {
            $err = $this->db->error();
            throw new RuntimeException('Tier 3 Guidance consolidation SQL failed: ' . ($err['message'] ?? 'unknown error'));
        }
    }

    private function constraintName(string $base): string
    {
        $prefix = $this->db->getPrefix();
        $name = $prefix !== '' ? $prefix . $base : $base;
        return substr($name, 0, 64);
    }

    /** @param list<string> $columns */
    private function ensureUniqueKey(string $table, string $keyName, array $columns): void
    {
        $prefixed = $this->db->prefixTable($table);
        $expected = implode(',', $columns);
        $rows = $this->db->query(
            'SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR \',\') AS cols
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0
             GROUP BY INDEX_NAME',
            [$prefixed]
        )->getResultArray();
        foreach ($rows as $row) {
            if (($row['cols'] ?? '') === $expected) {
                return;
            }
        }
        $quotedCols = implode(', ', array_map(fn (string $c): string => $this->db->protectIdentifiers($c), $columns));
        $this->sql(
            'ALTER TABLE {' . $table . '} ADD UNIQUE KEY ' . $this->db->protectIdentifiers($this->constraintName($keyName)) .
            " ({$quotedCols})"
        );
    }

    private function constraintExists(string $table, string $constraintName): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1',
            [$this->db->prefixTable($table), $constraintName]
        )->getRowArray();
        return $row !== null;
    }

    private function hasIndexName(string $table, string $indexName): bool
    {
        $row = $this->db->query(
            'SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$this->db->prefixTable($table), $indexName]
        )->getRowArray();
        return $row !== null;
    }

    private function dropFksReferencing(string $table, string $refTable): void
    {
        $rows = $this->db->query(
            'SELECT DISTINCT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME = ?',
            [$this->db->prefixTable($table), $this->db->prefixTable($refTable)]
        )->getResultArray();
        foreach ($rows as $row) {
            $name = (string) ($row['CONSTRAINT_NAME'] ?? '');
            if ($name !== '') {
                $this->sql('ALTER TABLE {' . $table . '} DROP FOREIGN KEY ' . $this->db->protectIdentifiers($name));
            }
        }
    }
}
