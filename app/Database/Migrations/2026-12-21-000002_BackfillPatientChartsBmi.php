<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class BackfillPatientChartsBmi extends Migration
{
    public function up(): void
    {
        if (!$this->db->tableExists('patient_charts')) {
            return;
        }
        $fields = array_map('strtolower', $this->db->getFieldNames('patient_charts'));
        foreach (['weight_kg', 'height_cm', 'bmi'] as $col) {
            if (!in_array($col, $fields, true)) {
                return;
            }
        }

        $table = $this->db->prefixTable('patient_charts');
        if ($this->db->DBDriver === 'MySQLi') {
            $meta = $this->db->query(
                'SELECT EXTRA FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, 'bmi']
            )->getRowArray();
            if ($meta !== null && stripos((string) ($meta['EXTRA'] ?? ''), 'GENERATED') !== false) {
                return;
            }
        }

        $protected = $this->db->protectIdentifiers($table);
        $this->db->query(
            "UPDATE {$protected}
             SET bmi = ROUND(weight_kg / ((height_cm / 100.0) * (height_cm / 100.0)), 2)
             WHERE weight_kg IS NOT NULL
               AND height_cm IS NOT NULL
               AND height_cm > 0
               AND bmi IS NULL
               AND ROUND(weight_kg / ((height_cm / 100.0) * (height_cm / 100.0)), 2) <= 999.99"
        );
    }

    public function down(): void
    {
        // Data backfill only; no destructive rollback.
    }
}
