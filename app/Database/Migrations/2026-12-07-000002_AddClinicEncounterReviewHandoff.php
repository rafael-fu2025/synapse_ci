<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adds explicit intern-to-attending review handoff tracking columns to `clinic_encounters`
 * so student nurse / intern drafts are distinguishable from active consultations and route
 * cleanly into the sealing clinician's review queue (H1 handoff).
 */
final class AddClinicEncounterReviewHandoff extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('clinic_encounters')) {
            return;
        }

        $fields = [];
        if (! $this->db->fieldExists('review_requested_at', 'clinic_encounters')) {
            $fields['review_requested_at'] = [
                'type' => 'DATETIME',
                'null' => true,
            ];
        }
        if (! $this->db->fieldExists('review_requested_by_user_id', 'clinic_encounters')) {
            $fields['review_requested_by_user_id'] = [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
            ];
        }

        if ($fields !== []) {
            $this->forge->addColumn('clinic_encounters', $fields);
        }

        if (strtolower((string) $this->db->DBDriver) === 'mysqli') {
            $table = $this->db->prefixTable('clinic_encounters');
            $idx = $this->db->query(
                "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_enc_review_queue'"
            )->getResultArray();
            if ($idx === []) {
                $this->db->query(
                    "ALTER TABLE `{$table}` ADD INDEX `idx_enc_review_queue` (`tenant_id`, `status`, `review_requested_at`)"
                );
            }
        }

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        if (! $this->db->tableExists('clinic_encounters')) {
            return;
        }

        if (strtolower((string) $this->db->DBDriver) === 'mysqli') {
            $table = $this->db->prefixTable('clinic_encounters');
            $idx = $this->db->query(
                "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_enc_review_queue'"
            )->getResultArray();
            if ($idx !== []) {
                $this->db->query("ALTER TABLE `{$table}` DROP INDEX `idx_enc_review_queue`");
            }
        }

        $drop = array_values(array_filter(
            ['review_requested_at', 'review_requested_by_user_id'],
            fn (string $col): bool => $this->db->fieldExists($col, 'clinic_encounters')
        ));
        if ($drop !== []) {
            $this->forge->dropColumn('clinic_encounters', $drop);
        }

        $this->db->resetDataCache();
    }
}
