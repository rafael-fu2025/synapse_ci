<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceCaseAssignmentModel extends BranchModel
{
    protected $table = 'guidance_case_assignments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'assignment_scope',
        'case_id',
        'counsellor_user_id',
        'assigned_by_user_id',
        'assignment_type',
        'reason',
        'assigned_at',
        'relinquished_at',
        'created_at',
        'status',
        'from_counsellor_user_id',
        'transfer_type',
        'requested_at',
        'responded_at',
        'response_notes',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = '';

    protected $beforeInsert = ['injectBranchId', 'injectCaseScope'];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function injectCaseScope(array $data): array
    {
        if (isset($data['data']) && is_array($data['data']) && ! isset($data['data']['assignment_scope'])) {
            if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'assignment_scope', $this->table)) {
                $data['data']['assignment_scope'] = 'case';
            }
        }

        return $data;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'assignment_scope', $this->table)) {
            $this->where($this->table . '.assignment_scope', 'case');
        }

        return $this;
    }
}

