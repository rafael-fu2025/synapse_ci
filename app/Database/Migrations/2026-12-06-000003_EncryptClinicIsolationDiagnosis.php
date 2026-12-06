<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Appendix A (RA 10173): Eliminates plaintext communicable-disease diagnoses and free-text clinical
 * notes at rest on `clinic_isolation_cases` by adding AAD-bound ciphertext columns and a tenant-scoped
 * keyed HMAC blind index for SQL outbreak aggregation and filtering.
 */
final class EncryptClinicIsolationDiagnosis extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('clinic_isolation_cases')) {
            return;
        }

        $table = $this->db->prefixTable('clinic_isolation_cases');
        $fields = [];

        if (! $this->db->fieldExists('condition_code_cipher', 'clinic_isolation_cases')) {
            $fields['condition_code_cipher'] = [
                'type' => 'TEXT',
                'null' => true,
            ];
        }
        if (! $this->db->fieldExists('condition_code_hmac', 'clinic_isolation_cases')) {
            $fields['condition_code_hmac'] = [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
            ];
        }
        if (! $this->db->fieldExists('condition_other_cipher', 'clinic_isolation_cases')) {
            $fields['condition_other_cipher'] = [
                'type' => 'TEXT',
                'null' => true,
            ];
        }
        if (! $this->db->fieldExists('notes_cipher', 'clinic_isolation_cases')) {
            $fields['notes_cipher'] = [
                'type' => 'TEXT',
                'null' => true,
            ];
        }

        if ($fields !== []) {
            $this->forge->addColumn('clinic_isolation_cases', $fields);
        }

        if (strtolower((string) $this->db->DBDriver) === 'mysqli') {
            $this->db->query(
                "ALTER TABLE `{$table}` MODIFY COLUMN `condition_code` VARCHAR(32) NOT NULL DEFAULT 'redacted'"
            );

            $idx = $this->db->query(
                "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_clinic_iso_cond_hmac'"
            )->getResultArray();
            if ($idx === []) {
                $this->db->query(
                    "ALTER TABLE `{$table}` ADD INDEX `idx_clinic_iso_cond_hmac` (`tenant_id`, `condition_code_hmac`, `clearance_status`)"
                );
            }
        }

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        if (! $this->db->tableExists('clinic_isolation_cases')) {
            return;
        }

        $table = $this->db->prefixTable('clinic_isolation_cases');
        if (strtolower((string) $this->db->DBDriver) === 'mysqli') {
            $idx = $this->db->query(
                "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_clinic_iso_cond_hmac'"
            )->getResultArray();
            if ($idx !== []) {
                $this->db->query("ALTER TABLE `{$table}` DROP INDEX `idx_clinic_iso_cond_hmac`");
            }
        }

        $drop = array_values(array_filter(
            ['condition_code_cipher', 'condition_code_hmac', 'condition_other_cipher', 'notes_cipher'],
            fn (string $col): bool => $this->db->fieldExists($col, 'clinic_isolation_cases')
        ));
        if ($drop !== []) {
            $this->forge->dropColumn('clinic_isolation_cases', $drop);
        }

        $this->db->resetDataCache();
    }
}
