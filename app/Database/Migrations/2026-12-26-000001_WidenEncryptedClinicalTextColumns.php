<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Services\Database\SchemaCapabilities;
use CodeIgniter\Database\Migration;

final class WidenEncryptedClinicalTextColumns extends Migration
{
    public function up(): void
    {
        if (! SchemaCapabilities::tableExists($this->db, 'patient_charts')) {
            return;
        }
        $fields = [];
        foreach (['chief_complaint', 'diagnosis'] as $col) {
            if (SchemaCapabilities::fieldExists($this->db, $col, 'patient_charts')) {
                $fields[$col] = [
                    'type' => 'TEXT',
                    'null' => true,
                ];
            }
        }
        if ($fields !== []) {
            $this->forge->modifyColumn('patient_charts', $fields);
        }
    }

    public function down(): void
    {
        if (! SchemaCapabilities::tableExists($this->db, 'patient_charts')) {
            return;
        }
        $fields = [];
        foreach (['chief_complaint', 'diagnosis'] as $col) {
            if (SchemaCapabilities::fieldExists($this->db, $col, 'patient_charts')) {
                $fields[$col] = [
                    'type'       => 'VARCHAR',
                    'constraint' => 255,
                    'null'       => true,
                ];
            }
        }
        if ($fields !== []) {
            $this->forge->modifyColumn('patient_charts', $fields);
        }
    }
}
