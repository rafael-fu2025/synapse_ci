<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Removes personal emergency contact columns from `university_users` on MySQL.
 */
final class DropEmergencyContactColumns extends Migration
{
    private const COLUMNS = [
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_relationship',
    ];

    public function up(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }
        if (! $this->db->tableExists('university_users')) {
            return;
        }

        $table = $this->db->prefixTable('university_users');
        foreach (self::COLUMNS as $column) {
            if ($this->db->fieldExists($column, 'university_users')) {
                $this->db->query("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
            }
        }
    }

    public function down(): void
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return;
        }
        if (! $this->db->tableExists('university_users')) {
            return;
        }

        $table = $this->db->prefixTable('university_users');
        $definitions = [
            'emergency_contact_name'         => 'VARCHAR(150) NULL',
            'emergency_contact_phone'        => 'VARCHAR(50) NULL',
            'emergency_contact_relationship' => 'VARCHAR(50) NULL',
        ];
        foreach ($definitions as $column => $type) {
            if (! $this->db->fieldExists($column, 'university_users')) {
                $this->db->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$type}");
            }
        }
    }
}
