<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Restores 'requested' to appointments.status ENUM after the Tier 2 consolidation
 * omitted it while adding 'attended' and 'rescheduled'.
 */
final class RestoreRequestedAppointmentStatus extends Migration
{
    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }
        if (! $this->db->tableExists('appointments')) {
            return;
        }
        $table = $this->db->prefixTable('appointments');
        $this->db->query(
            "ALTER TABLE `{$table}` MODIFY COLUMN `status` "
            . "ENUM('requested','scheduled','confirmed','checked_in','attended','completed','cancelled','rescheduled','no_show') "
            . "NOT NULL DEFAULT 'scheduled'"
        );
    }

    public function down(): void
    {
        // Intentional no-op: removing 'requested' would break student portal appointment requests.
    }
}
