<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Retires the unused Rollout Activation Gates tables (`guidance_activation_gate_signoffs`
 * and `guidance_activation_gates`).
 *
 * Signer capacity enforcement (rejecting unverified guardian digital attestations in v1)
 * now lives directly in `App\Services\Guidance\FormAttestationService`.
 */
final class DropGuidanceActivationGateTables extends Migration
{
    private const TABLES = [
        'guidance_activation_gate_signoffs',
        'guidance_activation_gates',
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
        // Historical schema is defined in 2026-11-13-000008_CreateGuidanceActivationGatesKernel
        // and 2026-11-27-000006_NormalizeOperational1nfChildTables.
    }
}
