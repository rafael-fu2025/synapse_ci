<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * PRV-01: Moves the student portal's "already evaluated" appointment badge off
 * `guidance_evaluation_tokens.person_id` onto `appointments.evaluation_completed`,
 * allowing `guidance_evaluation_tokens.person_id` to be purged to NULL on redemption.
 */
final class AddEvaluationCompletedToAppointments extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('appointments')) {
            return;
        }

        if (! $this->db->fieldExists('evaluation_completed', 'appointments')) {
            $this->forge->addColumn('appointments', [
                'evaluation_completed' => [
                    'type'       => 'TINYINT',
                    'constraint' => 1,
                    'unsigned'   => true,
                    'null'       => false,
                    'default'    => 0,
                ],
            ]);
        }

        if (strtolower((string) $this->db->DBDriver) === 'mysqli') {
            $table = $this->db->prefixTable('appointments');
            $idx = $this->db->query(
                "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_appointments_tenant_person_eval'"
            )->getResultArray();
            if ($idx === []) {
                $this->db->query(
                    "ALTER TABLE `{$table}` ADD INDEX `idx_appointments_tenant_person_eval` (`tenant_id`, `person_id`, `evaluation_completed`)"
                );
            }
        }

        $this->db->resetDataCache();
    }

    public function down(): void
    {
        if (! $this->db->tableExists('appointments')) {
            return;
        }

        if (strtolower((string) $this->db->DBDriver) === 'mysqli') {
            $table = $this->db->prefixTable('appointments');
            $idx = $this->db->query(
                "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_appointments_tenant_person_eval'"
            )->getResultArray();
            if ($idx !== []) {
                $this->db->query("ALTER TABLE `{$table}` DROP INDEX `idx_appointments_tenant_person_eval`");
            }
        }

        if ($this->db->fieldExists('evaluation_completed', 'appointments')) {
            $this->forge->dropColumn('appointments', 'evaluation_completed');
        }

        $this->db->resetDataCache();
    }
}
