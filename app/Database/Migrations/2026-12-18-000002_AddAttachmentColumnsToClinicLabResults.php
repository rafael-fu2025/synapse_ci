<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adds file attachment metadata columns to `clinic_lab_results` for PDF/image lab uploads.
 */
final class AddAttachmentColumnsToClinicLabResults extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('clinic_lab_results')) {
            return;
        }

        $isMySql = $this->db->DBDriver === 'MySQLi';
        $fields = [
            'attachment_disk_path'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'default' => null],
            'attachment_original_name' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'default' => null],
            'attachment_mime'          => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true, 'default' => null],
            'attachment_size_bytes'    => $isMySql
                ? ['type' => 'INT', 'unsigned' => true, 'null' => true, 'default' => null]
                : ['type' => 'INTEGER', 'null' => true, 'default' => null],
            'attachment_sha256'        => ['type' => 'CHAR', 'constraint' => 64, 'null' => true, 'default' => null],
        ];

        $toAdd = [];
        foreach ($fields as $name => $definition) {
            if (! $this->db->fieldExists($name, 'clinic_lab_results')) {
                $toAdd[$name] = $definition;
            }
        }

        if ($toAdd !== []) {
            $this->forge->addColumn('clinic_lab_results', $toAdd);
        }
    }

    public function down(): void
    {
        if (! $this->db->tableExists('clinic_lab_results')) {
            return;
        }

        foreach ([
            'attachment_sha256',
            'attachment_size_bytes',
            'attachment_mime',
            'attachment_original_name',
            'attachment_disk_path',
        ] as $column) {
            if ($this->db->fieldExists($column, 'clinic_lab_results')) {
                $this->forge->dropColumn('clinic_lab_results', $column);
            }
        }
    }
}
