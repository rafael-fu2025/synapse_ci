<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adds per-placement dynamic capability grants (`granted_capabilities` JSON) to `unit_staff`
 * so unit admins can grant specific optional capabilities per intern on top of front-desk defaults.
 */
final class AddGrantedCapabilitiesToUnitStaff extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('unit_staff')) {
            return;
        }

        if (! $this->db->fieldExists('granted_capabilities', 'unit_staff')) {
            $this->forge->addColumn('unit_staff', [
                'granted_capabilities' => [
                    'type'  => 'TEXT',
                    'null'  => true,
                    'after' => 'assignment_reason',
                ],
            ]);
        }
    }

    public function down(): void
    {
        if ($this->db->tableExists('unit_staff') && $this->db->fieldExists('granted_capabilities', 'unit_staff')) {
            $this->forge->dropColumn('unit_staff', 'granted_capabilities');
        }
    }
}
