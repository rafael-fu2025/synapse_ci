<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\CurrentBranch;

final class CounsellingSessionModel extends BranchModel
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
        'person_id',
        'case_id',
        'appointment_id',
        'queue_entry_id',
        'session_number',
        'session_type',
        'counsellor_user_id',
        'attending_user_id',
        'status',
        'started_at',
        'ended_at',
        'entry_type',
        'parent_session_id',
        'due_date',
        'action_plan',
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

    public function insert($row = null, bool $returnID = true)
    {
        if (is_array($row)) {
            $entry = (string) ($row['entry_type'] ?? 'session');
            $row['entry_type'] = $entry;
            $row['chart_type'] ??= ($entry === 'followup' ? 'guidance_followup' : 'counselling_session');
            if (! isset($row['person_id']) && ! empty($row['case_id'])) {
                $case = $this->db->table('counselling_cases')->select('person_id')
                    ->where('branch_id', CurrentBranch::id())
                    ->where('id', (int) $row['case_id'])->get()->getRowArray();
                if ($case !== null) {
                    $row['person_id'] = (int) $case['person_id'];
                }
            }
        }
        return parent::insert($row, $returnID);
    }

    /**
     * Get all sessions under a case ordered chronologically.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getForCase(int $caseId): array
    {
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'entry_type', 'patient_charts')) {
            $this->where('patient_charts.entry_type', 'session');
        }
        return $this->scoped()
            ->select('patient_charts.*, u.username as counsellor_name')
            ->join('user_accounts u', 'u.id = patient_charts.counsellor_user_id AND u.branch_id = patient_charts.branch_id')
            ->where('patient_charts.case_id', $caseId)
            ->orderBy('patient_charts.session_number', 'ASC')
            ->findAll();
    }
}
