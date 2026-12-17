<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Appends audit-safe adjustment ledger entries for any medicine batch whose
 * remaining stock differs from its sum of ledger deltas (e.g., seeded batches
 * modified outside InventoryService) and syncs cached medicine totals.
 */
final class ReconcileSeededInventoryLedger extends Migration
{
    private const REASON = 'count_correction: reconcile legacy seeded batch balance';

    public function up(): void
    {
        if (
            ! $this->db->tableExists('clinic_medicine_batches')
            || ! $this->db->tableExists('clinic_stock_ledger')
            || ! $this->db->tableExists('clinic_medicines')
        ) {
            return;
        }

        $batchesTable = $this->db->protectIdentifiers($this->db->prefixTable('clinic_medicine_batches'));
        $ledgerTable = $this->db->protectIdentifiers($this->db->prefixTable('clinic_stock_ledger'));
        $medicinesTable = $this->db->protectIdentifiers($this->db->prefixTable('clinic_medicines'));
        $now = date('Y-m-d H:i:s');

        $mismatches = $this->db->query(
            "SELECT b.id, b.branch_id, b.medicine_id, b.remaining_quantity,
                    COUNT(s.id) AS ledger_rows, COALESCE(SUM(s.delta), 0) AS ledger_sum
             FROM {$batchesTable} b
             LEFT JOIN {$ledgerTable} s
               ON s.branch_id = b.branch_id AND s.medicine_id = b.medicine_id AND s.batch_id = b.id
             GROUP BY b.id, b.branch_id, b.medicine_id, b.remaining_quantity
             HAVING COALESCE(SUM(s.delta), 0) <> b.remaining_quantity
                 OR (COUNT(s.id) = 0 AND b.remaining_quantity > 0)
             ORDER BY b.id ASC"
        )->getResultArray();

        $hasUserAccounts = $this->db->tableExists('user_accounts');
        $actorByBranch = [];

        foreach ($mismatches as $row) {
            $batchId = (int) $row['id'];
            $branchId = (int) $row['branch_id'];
            $medicineId = (int) $row['medicine_id'];
            $delta = (int) $row['remaining_quantity'] - (int) $row['ledger_sum'];

            $idempotencyKey = 'reconcile-batch-' . $branchId . '-' . $batchId . '-' . $delta;
            $existing = $this->db->table('clinic_stock_ledger')
                ->select('id')
                ->where('branch_id', $branchId)
                ->where('idempotency_key', $idempotencyKey)
                ->get()
                ->getRowArray();

            if ($existing !== null) {
                continue;
            }

            if (! array_key_exists($branchId, $actorByBranch)) {
                $actorByBranch[$branchId] = null;
                if ($hasUserAccounts) {
                    $actorRow = $this->db->table('user_accounts')
                        ->select('id')
                        ->where('branch_id', $branchId)
                        ->orderBy('id', 'ASC')
                        ->get(1)
                        ->getRowArray();
                    if ($actorRow !== null) {
                        $actorByBranch[$branchId] = (int) $actorRow['id'];
                    }
                }
            }

            $actorId = $actorByBranch[$branchId];
            $payloadHash = hash('sha256', json_encode([
                'type' => 'adjustment',
                'branch_id' => $branchId,
                'medicine_id' => $medicineId,
                'batch_id' => $batchId,
                'delta' => $delta,
                'reason' => self::REASON,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            $this->db->table('clinic_stock_ledger')->insert([
                'branch_id' => $branchId,
                'entry_kind' => 'operation',
                'medicine_id' => $medicineId,
                'actor_id' => $actorId,
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $payloadHash,
                'type' => 'adjustment',
                'reason' => self::REASON,
                'reversal_of' => null,
                'reversal_mode' => null,
                'created_at' => $now,
            ]);
            $operationId = (int) $this->db->insertID();

            $this->db->table('clinic_stock_ledger')->insert([
                'branch_id' => $branchId,
                'entry_kind' => 'movement',
                'medicine_id' => $medicineId,
                'batch_id' => $batchId,
                'operation_id' => $operationId,
                'actor_id' => $actorId,
                'type' => 'adjustment',
                'reason' => self::REASON,
                'delta' => $delta,
                'original_movement_id' => null,
                'reversal_of' => null,
                'reversal_mode' => null,
                'created_at' => $now,
            ]);
        }

        // Keep clinic_medicines.total_stock consistent with summed physical batches.
        $cacheMismatches = $this->db->query(
            "SELECT m.id, m.branch_id, m.total_stock, COALESCE(SUM(b.remaining_quantity), 0) AS physical
             FROM {$medicinesTable} m
             LEFT JOIN {$batchesTable} b
               ON b.branch_id = m.branch_id AND b.medicine_id = m.id
             GROUP BY m.id, m.branch_id, m.total_stock
             HAVING m.total_stock <> COALESCE(SUM(b.remaining_quantity), 0)"
        )->getResultArray();

        foreach ($cacheMismatches as $med) {
            $this->db->table('clinic_medicines')
                ->where('branch_id', (int) $med['branch_id'])
                ->where('id', (int) $med['id'])
                ->update([
                    'total_stock' => (int) $med['physical'],
                    'updated_at' => $now,
                ]);
        }
    }

    public function down(): void
    {
        // Append-only ledger protected by BEFORE UPDATE/DELETE triggers; no-op by design.
    }
}
