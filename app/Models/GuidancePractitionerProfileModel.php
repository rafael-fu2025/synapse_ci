<?php

declare(strict_types=1);

namespace App\Models;

final class GuidancePractitionerProfileModel extends BranchModel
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
        'unit',
        'person_id',
        'user_id',
        'status',
        'credential_tier',
        'license_number',
        'credential_expiry',
        'professional_standing',
        'service_scope_json',
        'is_active',
        'created_at',
        'updated_at',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $beforeInsert = ['injectBranchId', 'injectPractitionerDefaults'];
    protected $beforeUpdate = ['applyBranchScope', 'syncPractitionerStatus'];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function injectPractitionerDefaults(array $data): array
    {
        if (isset($data['data']) && is_array($data['data'])) {
            $data['data']['staff_kind'] ??= 'practitioner';
            $data['data']['unit'] ??= 'guidance';
            if (! isset($data['data']['status'])) {
                $active = (int) ($data['data']['is_active'] ?? 1);
                $data['data']['status'] = $active === 1 ? 'active' : 'inactive';
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function syncPractitionerStatus(array $data): array
    {
        if (isset($data['data']) && is_array($data['data']) && array_key_exists('is_active', $data['data']) && ! isset($data['data']['status'])) {
            $data['data']['status'] = ((int) $data['data']['is_active']) === 1 ? 'active' : 'inactive';
        }

        return $data;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'staff_kind', $this->table)) {
            $this->where($this->table . '.staff_kind', 'practitioner');
        }

        return $this;
    }
}
