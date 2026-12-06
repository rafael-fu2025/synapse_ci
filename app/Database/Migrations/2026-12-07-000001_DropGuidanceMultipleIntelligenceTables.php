<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Retires the built-in Multiple Intelligences (MI) Assessment tables.
 * External authorized assessment links remain supported via the general Surveys module (`surveys.external_url`).
 */
final class DropGuidanceMultipleIntelligenceTables extends Migration
{
    private const TABLES = [
        'guidance_mi_scores',
        'guidance_mi_responses',
        'guidance_mi_submissions',
        'guidance_mi_assignments',
        'guidance_mi_items',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if ($this->db->tableExists($table)) {
                $this->forge->dropTable($table, true);
            }
        }
    }

    public function down(): void
    {
        // Historical schema is defined in 2026-11-13-000006_CreateGuidanceMultipleIntelligenceKernel.
    }
}
