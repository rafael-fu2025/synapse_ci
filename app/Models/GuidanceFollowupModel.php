<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceFollowupModel extends BranchModel
{
    protected $table = 'patient_charts';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'unit_id',
        'chart_type',
        'entry_type',
        'person_id',
        'case_id',
        'parent_session_id',
        'session_type',
        'due_date',
        'action_plan',
        'status',
        'completed_at',
        'completed_by',
        'completion_notes_cipher',
        'completion_notes_nonce',
        'completion_notes_tag',
        'completion_notes_key_version',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    protected $beforeInsert = ['injectBranchId', 'prepareFollowupInsert'];
    protected $afterFind = ['hydrateSessionId'];

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        $this->where($this->table . '.chart_type', 'guidance_followup');

        return $this;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function prepareFollowupInsert(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $row = $data['data'];
        $row['chart_type'] = 'guidance_followup';
        $row['entry_type'] = 'followup';
        $row['session_type'] ??= 'follow_up';
        if (array_key_exists('session_id', $row)) {
            $row['parent_session_id'] = $row['session_id'];
            unset($row['session_id']);
        }
        if (empty($row['person_id']) && ! empty($row['case_id'])) {
            $branchId = isset($row['branch_id']) ? (int) $row['branch_id'] : \App\Services\CurrentBranch::id();
            $case = $this->db->table('counselling_cases')
                ->select('person_id')
                ->where('branch_id', $branchId)
                ->where('id', (int) $row['case_id'])
                ->get()
                ->getRowArray();
            if ($case !== null && ! empty($case['person_id'])) {
                $row['person_id'] = (int) $case['person_id'];
            }
        }
        $data['data'] = $row;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateSessionId(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $map = static function (array $row): array {
            if (! array_key_exists('session_id', $row) && array_key_exists('parent_session_id', $row)) {
                $row['session_id'] = $row['parent_session_id'];
            }

            return $row;
        };
        if ($data['singleton'] ?? false) {
            $data['data'] = $map($data['data']);
        } else {
            foreach ($data['data'] as $idx => $row) {
                if (is_array($row)) {
                    $data['data'][$idx] = $map($row);
                }
            }
        }

        return $data;
    }

    public function getForCase(int $caseId): array
    {
        return $this->scoped()
            ->where('case_id', $caseId)
            ->orderBy('due_date', 'ASC')
            ->findAll();
    }
}
