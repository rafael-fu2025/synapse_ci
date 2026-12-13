<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Tier 2 Guidance Schema Consolidation (104 -> 100 active application tables, preserving 1NF/3NF):
 * 1. Fold strict 1:1 guidance_form_drafts into guidance_form_instances (draft_* columns).
 * 2. Merge guidance_privacy_notices into guidance_form_definitions (definition_kind = 'privacy_notice')
 *    and repoint guidance_consent_receipts & guidance_form_instances composite FKs.
 * 3. Merge guidance_case_transfers into guidance_case_assignments (unified assignment + transfer lifecycle).
 * 4. Unify guidance_appointments into appointments (unit = 'guidance') and repoint
 *    guidance_form_instances composite FKs.
 */
final class ConsolidateTier2GuidanceTables extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $this->foldGuidanceFormDraftsIntoInstances();
        $this->mergePrivacyNoticesIntoFormDefinitions();
        $this->mergeCaseTransfersIntoCaseAssignments();
        $this->unifyGuidanceAppointmentsIntoAppointments();

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        throw new RuntimeException('Tier 2 Guidance schema consolidation is forward-only.');
    }

    private function foldGuidanceFormDraftsIntoInstances(): void
    {
        if (! $this->db->tableExists('guidance_form_instances')) {
            return;
        }

        $columns = [
            'draft_version'            => 'INT(10) UNSIGNED NULL',
            'draft_cipher'             => 'LONGBLOB NULL',
            'draft_nonce'              => 'VARBINARY(16) NULL',
            'draft_tag'                => 'VARBINARY(16) NULL',
            'draft_key_version'        => 'INT(10) UNSIGNED NULL',
            'draft_schema_version'     => 'VARCHAR(16) NULL',
            'draft_updated_by_user_id' => 'BIGINT(20) UNSIGNED NULL',
            'draft_updated_at'         => 'DATETIME NULL',
        ];

        foreach ($columns as $col => $definition) {
            if (! $this->db->fieldExists($col, 'guidance_form_instances')) {
                $this->sql("ALTER TABLE {guidance_form_instances} ADD COLUMN `{$col}` {$definition}");
            }
        }

        $fkUser = $this->constraintName('fk_gfi_draft_updated_by');
        if ($this->db->tableExists('users') && ! $this->constraintExists('guidance_form_instances', $fkUser)) {
            $this->sql(
                'ALTER TABLE {guidance_form_instances} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkUser) .
                ' FOREIGN KEY (draft_updated_by_user_id) REFERENCES {users}(id) ON DELETE SET NULL ON UPDATE RESTRICT'
            );
        }

        if ($this->db->tableExists('guidance_form_drafts')) {
            $draftCount = (int) $this->db->table('guidance_form_drafts')->countAllResults();
            if ($draftCount > 0) {
                $this->sql(
                    'UPDATE {guidance_form_instances} i
                     INNER JOIN {guidance_form_drafts} d
                       ON d.tenant_id = i.tenant_id AND d.form_instance_id = i.id
                     SET i.draft_version = d.version,
                         i.draft_cipher = d.draft_cipher,
                         i.draft_nonce = d.draft_nonce,
                         i.draft_tag = d.draft_tag,
                         i.draft_key_version = d.draft_key_version,
                         i.draft_schema_version = d.draft_schema_version,
                         i.draft_updated_by_user_id = d.updated_by_user_id,
                         i.draft_updated_at = d.updated_at'
                );

                $backfilled = (int) $this->db->table('guidance_form_instances')
                    ->where('draft_cipher IS NOT NULL', null, false)
                    ->countAllResults();
                if ($backfilled < $draftCount) {
                    throw new RuntimeException("Draft backfill mismatch: expected at least {$draftCount}, got {$backfilled}.");
                }
            }

            $this->sql('DROP TABLE IF EXISTS {guidance_form_drafts}');
        }
    }

    private function mergePrivacyNoticesIntoFormDefinitions(): void
    {
        if (! $this->db->tableExists('guidance_form_definitions')) {
            return;
        }

        $columns = [
            'definition_kind'     => "ENUM('form','privacy_notice') NOT NULL DEFAULT 'form'",
            'notice_version'      => 'VARCHAR(16) NULL',
            'notice_content'      => 'LONGTEXT NULL',
            'notice_content_hash' => 'VARCHAR(64) NULL',
            'effectivity_date'    => 'DATE NULL',
        ];
        foreach ($columns as $col => $definition) {
            if (! $this->db->fieldExists($col, 'guidance_form_definitions')) {
                $this->sql("ALTER TABLE {guidance_form_definitions} ADD COLUMN `{$col}` {$definition}");
            }
        }

        $this->ensureUniqueKey('guidance_form_definitions', 'uq_gfd_tenant_id', ['tenant_id', 'id']);

        if (! $this->db->tableExists('guidance_privacy_notices')) {
            return;
        }

        // Drop incoming FKs pointing to guidance_privacy_notices before remapping & dropping.
        if ($this->db->tableExists('guidance_consent_receipts')) {
            $this->dropFksReferencing('guidance_consent_receipts', 'guidance_privacy_notices');
        }
        if ($this->db->tableExists('guidance_form_instances')) {
            $this->dropFksReferencing('guidance_form_instances', 'guidance_privacy_notices');
        }

        $notices = $this->db->table('guidance_privacy_notices')->orderBy('id', 'ASC')->get()->getResultArray();
        foreach ($notices as $notice) {
            $oldId = (int) $notice['id'];
            $tenantId = (int) $notice['tenant_id'];
            $internalKey = substr('notice:' . (string) $notice['notice_code'] . ':' . (string) $notice['version'], 0, 64);

            $existing = $this->db->table('guidance_form_definitions')
                ->where('tenant_id', $tenantId)
                ->where('internal_key', $internalKey)
                ->get()
                ->getRowArray();

            if ($existing !== null) {
                $newId = (int) $existing['id'];
            } else {
                $this->db->table('guidance_form_definitions')->insert([
                    'tenant_id'           => $tenantId,
                    'internal_key'        => $internalKey,
                    'form_code'           => (string) $notice['notice_code'],
                    'canonical_title'     => (string) $notice['title'],
                    'owner'               => 'Guidance Office',
                    'is_active'           => (int) $notice['is_active'],
                    'definition_kind'     => 'privacy_notice',
                    'notice_version'      => (string) $notice['version'],
                    'notice_content'      => (string) $notice['content'],
                    'notice_content_hash' => (string) $notice['content_hash'],
                    'effectivity_date'    => (string) $notice['effectivity_date'],
                    'created_at'          => (string) $notice['created_at'],
                    'updated_at'          => (string) $notice['created_at'],
                ]);
                $newId = (int) $this->db->insertID();
            }

            if ($this->db->tableExists('guidance_consent_receipts')) {
                $this->db->table('guidance_consent_receipts')
                    ->where('tenant_id', $tenantId)
                    ->where('privacy_notice_id', $oldId)
                    ->update(['privacy_notice_id' => $newId]);
            }
            if ($this->db->tableExists('guidance_form_instances')) {
                $this->db->table('guidance_form_instances')
                    ->where('tenant_id', $tenantId)
                    ->where('privacy_notice_id', $oldId)
                    ->update(['privacy_notice_id' => $newId]);
            }
        }

        if ($this->db->tableExists('guidance_consent_receipts')) {
            $fkGcr = $this->constraintName('fk_gcr_notice_def');
            if (! $this->constraintExists('guidance_consent_receipts', $fkGcr)) {
                $this->sql(
                    'ALTER TABLE {guidance_consent_receipts} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkGcr) .
                    ' FOREIGN KEY (tenant_id, privacy_notice_id) REFERENCES {guidance_form_definitions}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        if ($this->db->tableExists('guidance_form_instances')) {
            $fkGfi = $this->constraintName('fk_gfi_notice_def');
            if (! $this->constraintExists('guidance_form_instances', $fkGfi)) {
                $this->sql(
                    'ALTER TABLE {guidance_form_instances} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkGfi) .
                    ' FOREIGN KEY (tenant_id, privacy_notice_id) REFERENCES {guidance_form_definitions}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        $this->sql('DROP TABLE IF EXISTS {guidance_privacy_notices}');
    }

    private function mergeCaseTransfersIntoCaseAssignments(): void
    {
        if (! $this->db->tableExists('guidance_case_assignments')) {
            return;
        }

        $columns = [
            'status'                  => "ENUM('pending','active','relinquished','declined','cancelled') NOT NULL DEFAULT 'active'",
            'from_counsellor_user_id' => 'BIGINT(20) UNSIGNED NULL',
            'transfer_type'           => "ENUM('consultation','full_transfer') NULL",
            'requested_at'            => 'DATETIME NULL',
            'responded_at'            => 'DATETIME NULL',
            'response_notes'          => 'TEXT NULL',
        ];

        foreach ($columns as $col => $definition) {
            if (! $this->db->fieldExists($col, 'guidance_case_assignments')) {
                $this->sql("ALTER TABLE {guidance_case_assignments} ADD COLUMN `{$col}` {$definition}");
            }
        }

        // Reflect existing relinquished assignments in status.
        $this->sql(
            "UPDATE {guidance_case_assignments}
             SET status = 'relinquished'
             WHERE relinquished_at IS NOT NULL AND status = 'active'"
        );

        $fkFrom = $this->constraintName('fk_gca_from_counsellor');
        if ($this->db->tableExists('users') && ! $this->constraintExists('guidance_case_assignments', $fkFrom)) {
            $this->sql(
                'ALTER TABLE {guidance_case_assignments} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkFrom) .
                ' FOREIGN KEY (from_counsellor_user_id) REFERENCES {users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT'
            );
        }

        $idxTransfer = $this->constraintName('idx_gca_transfer_status');
        if (! $this->hasIndexName('guidance_case_assignments', $idxTransfer)) {
            $this->sql(
                'ALTER TABLE {guidance_case_assignments} ADD INDEX ' . $this->db->protectIdentifiers($idxTransfer) .
                ' (tenant_id, case_id, transfer_type, status)'
            );
        }

        if ($this->db->tableExists('guidance_case_transfers')) {
            $this->sql(
                "INSERT INTO {guidance_case_assignments}
                    (tenant_id, case_id, counsellor_user_id, assigned_by_user_id, assignment_type,
                     reason, assigned_at, relinquished_at, created_at,
                     status, from_counsellor_user_id, transfer_type, requested_at, responded_at, response_notes)
                 SELECT
                    tenant_id, case_id, to_counsellor_user_id, from_counsellor_user_id, 'transfer_accepted',
                    reason, COALESCE(responded_at, requested_at), NULL, created_at,
                    CASE status
                        WHEN 'accepted' THEN 'active'
                        ELSE status
                    END,
                    from_counsellor_user_id, transfer_type, requested_at, responded_at, response_notes
                 FROM {guidance_case_transfers}
                 ORDER BY id ASC"
            );
            $this->sql('DROP TABLE IF EXISTS {guidance_case_transfers}');
        }
    }

    private function unifyGuidanceAppointmentsIntoAppointments(): void
    {
        if (! $this->db->tableExists('appointments')) {
            return;
        }

        // Widen appointments.status to cover Guidance controlled appointment statuses ('attended', 'rescheduled').
        $this->sql(
            "ALTER TABLE {appointments}
             MODIFY COLUMN `status` ENUM('scheduled','confirmed','checked_in','attended','completed','cancelled','rescheduled','no_show') NOT NULL DEFAULT 'scheduled'"
        );

        $columns = [
            'episode_id'         => 'BIGINT(20) UNSIGNED NULL',
            'appointment_number' => 'VARCHAR(64) NULL',
            'purpose'            => "ENUM('routine_interview','counseling','follow_up','intake','inquiry','others') NULL",
            'purpose_other'      => 'VARCHAR(255) NULL',
            'form_instance_id'   => 'BIGINT(20) UNSIGNED NULL',
            'queue_ticket_id'    => 'INT(10) UNSIGNED NULL',
            'notes_cipher'       => 'TEXT NULL',
        ];
        foreach ($columns as $col => $definition) {
            if (! $this->db->fieldExists($col, 'appointments')) {
                $this->sql("ALTER TABLE {appointments} ADD COLUMN `{$col}` {$definition}");
            }
        }

        $this->ensureUniqueKey('appointments', 'uq_appt_tenant_id', ['tenant_id', 'id']);
        $this->ensureUniqueKey('appointments', 'uq_appt_tenant_id_person', ['tenant_id', 'id', 'person_id']);

        $uqNum = $this->constraintName('uq_appt_tenant_number');
        if (! $this->hasIndexName('appointments', $uqNum)) {
            $this->sql(
                'ALTER TABLE {appointments} ADD UNIQUE KEY ' . $this->db->protectIdentifiers($uqNum) .
                ' (tenant_id, appointment_number)'
            );
        }

        if ($this->db->tableExists('guidance_episodes')) {
            $this->ensureUniqueKey('guidance_episodes', 'uq_gep_tenant_id', ['tenant_id', 'id']);
            $fkEp = $this->constraintName('fk_appt_episode');
            if (! $this->constraintExists('appointments', $fkEp)) {
                $this->sql(
                    'ALTER TABLE {appointments} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkEp) .
                    ' FOREIGN KEY (tenant_id, episode_id) REFERENCES {guidance_episodes}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        if ($this->db->tableExists('guidance_form_instances')) {
            $this->ensureUniqueKey('guidance_form_instances', 'uq_gfi_tenant_id', ['tenant_id', 'id']);
            $fkFi = $this->constraintName('fk_appt_form_instance');
            if (! $this->constraintExists('appointments', $fkFi)) {
                $this->sql(
                    'ALTER TABLE {appointments} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkFi) .
                    ' FOREIGN KEY (tenant_id, form_instance_id) REFERENCES {guidance_form_instances}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        if (! $this->db->tableExists('guidance_appointments')) {
            return;
        }

        // Drop incoming FKs from guidance_form_instances pointing to guidance_appointments before remapping.
        if ($this->db->tableExists('guidance_form_instances')) {
            $this->dropFksReferencing('guidance_form_instances', 'guidance_appointments');
        }

        $rows = $this->db->table('guidance_appointments')->orderBy('id', 'ASC')->get()->getResultArray();
        foreach ($rows as $row) {
            $oldId = (int) $row['id'];
            $tenantId = (int) $row['tenant_id'];
            $date = (string) $row['scheduled_date'];
            $time = (string) $row['scheduled_time'];
            $startsAt = $date . ' ' . $time;
            $endsAt = gmdate('Y-m-d H:i:s', strtotime($startsAt . ' +30 minutes') ?: time());

            $this->db->table('appointments')->insert([
                'tenant_id'          => $tenantId,
                'unit'               => 'guidance',
                'person_id'          => (int) $row['person_id'],
                'provider_user_id'   => (int) $row['counselor_user_id'],
                'starts_at'          => $startsAt,
                'ends_at'            => $endsAt,
                'local_date'         => $date,
                'status'             => (string) $row['status'],
                'type'               => 'routine',
                'reason'             => $row['purpose_other'] ?? $row['purpose'],
                'episode_id'         => $row['episode_id'] !== null ? (int) $row['episode_id'] : null,
                'appointment_number' => (string) $row['appointment_number'],
                'purpose'            => (string) $row['purpose'],
                'purpose_other'      => $row['purpose_other'],
                'form_instance_id'   => $row['form_instance_id'] !== null ? (int) $row['form_instance_id'] : null,
                'queue_ticket_id'    => $row['queue_ticket_id'] !== null ? (int) $row['queue_ticket_id'] : null,
                'notes_cipher'       => $row['notes_cipher'],
                'created_at'         => (string) $row['created_at'],
                'updated_at'         => (string) $row['updated_at'],
                'deleted_at'         => $row['deleted_at'],
            ]);
            $newId = (int) $this->db->insertID();

            if ($this->db->tableExists('guidance_form_instances')) {
                $this->db->table('guidance_form_instances')
                    ->where('tenant_id', $tenantId)
                    ->where('appointment_id', $oldId)
                    ->update(['appointment_id' => $newId]);
            }
        }

        // Re-add composite FKs from guidance_form_instances to unified appointments.
        if ($this->db->tableExists('guidance_form_instances')) {
            $fkAppt = $this->constraintName('fk_gfi_appointment');
            if (! $this->constraintExists('guidance_form_instances', $fkAppt)) {
                $this->sql(
                    'ALTER TABLE {guidance_form_instances} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkAppt) .
                    ' FOREIGN KEY (tenant_id, appointment_id) REFERENCES {appointments}(tenant_id, id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
            $fkApptPerson = $this->constraintName('fk_gfi_appt_person_unified');
            if (! $this->constraintExists('guidance_form_instances', $fkApptPerson)) {
                $this->sql(
                    'ALTER TABLE {guidance_form_instances} ADD CONSTRAINT ' . $this->db->protectIdentifiers($fkApptPerson) .
                    ' FOREIGN KEY (tenant_id, appointment_id, person_id) REFERENCES {appointments}(tenant_id, id, person_id)' .
                    ' ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }
        }

        $this->sql('DROP TABLE IF EXISTS {guidance_appointments}');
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
            throw new RuntimeException('Tier 2 Guidance consolidation SQL failed: ' . ($err['message'] ?? 'unknown error'));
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
