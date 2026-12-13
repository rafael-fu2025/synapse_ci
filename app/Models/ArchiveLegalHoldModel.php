<?php

declare(strict_types=1);

namespace App\Models;

final class ArchiveLegalHoldModel extends BranchModel
{
    protected $table            = 'archive_records';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;

    protected $allowedFields = [
        'branch_id',
        'record_kind',
        'module',
        'entity_type',
        'entity_id',
        'record_ref',
        'state',
        'reason',
        'reference_code',
        'placed_by_user_id',
        'placed_at',
        'lifted_by_user_id',
        'lifted_at',
        'lift_reason',
        'is_active',
    ];

    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $beforeInsert = ['injectBranchId', 'injectHoldDefaults'];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function injectHoldDefaults(array $data): array
    {
        if (isset($data['data']) && is_array($data['data'])) {
            $data['data']['record_kind'] ??= 'legal_hold';
            $data['data']['state'] ??= (((int) ($data['data']['is_active'] ?? 1)) === 1) ? 'held' : 'lifted';
        }

        return $data;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'record_kind', $this->table)) {
            $this->where($this->table . '.record_kind', 'legal_hold');
        }

        return $this;
    }
}
