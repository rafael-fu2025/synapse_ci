<?php

declare(strict_types=1);

namespace App\Models;

final class DepartmentStaffModel extends BranchModel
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
        'person_id',
        'user_id',
        'unit',
        'status',
        'enrolled_by_user_id',
        'is_active',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $beforeInsert = ['injectBranchId', 'injectStaffKind'];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function injectStaffKind(array $data): array
    {
        if (isset($data['data']) && is_array($data['data']) && ! isset($data['data']['staff_kind'])) {
            $data['data']['staff_kind'] = 'staff';
        }

        return $data;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'staff_kind', $this->table)) {
            $this->where($this->table . '.staff_kind', 'staff');
        }

        return $this;
    }
}
