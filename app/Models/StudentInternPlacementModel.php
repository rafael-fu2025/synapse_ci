<?php

declare(strict_types=1);

namespace App\Models;

/** Time-bounded student internship placement records for Clinic, Guidance, and BMG (stored in unit_staff). */
final class StudentInternPlacementModel extends BranchModel
{
    protected $table = 'unit_staff';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'staff_kind',
        'unit_id',
        'user_id',
        'person_id',
        'unit',
        'intern_role',
        'supervisor_user_id',
        'status',
        'is_active',
        'starts_at',
        'ends_at',
        'academic_term',
        'assignment_reason',
        'granted_capabilities',
        'activated_at',
        'ended_at',
        'revoked_by_user_id',
        'revoke_reason',
        'created_by_user_id',
        'updated_by_user_id',
        'version',
        'created_at',
        'updated_at',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $beforeInsert = ['injectBranchId', 'injectInternDefaults'];
    protected $beforeUpdate = ['applyBranchScope', 'syncInternActive'];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function injectInternDefaults(array $data): array
    {
        if (isset($data['data']) && is_array($data['data'])) {
            $data['data']['staff_kind'] ??= 'intern';
            if (! isset($data['data']['is_active'])) {
                $data['data']['is_active'] = (($data['data']['status'] ?? 'scheduled') === 'active') ? 1 : 0;
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function syncInternActive(array $data): array
    {
        if (isset($data['data']) && is_array($data['data']) && array_key_exists('status', $data['data'])) {
            $data['data']['is_active'] = ($data['data']['status'] === 'active') ? 1 : 0;
        }

        return $data;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'staff_kind', $this->table)) {
            $this->where($this->table . '.staff_kind', 'intern');
        }

        return $this;
    }
}
