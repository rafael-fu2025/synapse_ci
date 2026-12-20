<?php

declare(strict_types=1);

namespace App\Models;

final class CounsellingCaseModel extends BranchModel
{
    protected $table = 'counselling_cases';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'person_id',
        'counsellor_user_id',
        'case_number',
        'title',
        'category',
        'status',
        'opened_at',
        'closed_at',
        'closed_by',
        'summary_notes',
        'closure_disposition_cipher',
        'closure_disposition_nonce',
        'closure_disposition_tag',
        'closure_disposition_key_version',
        'intake_referral_id',
        'closure_reason',
        'closure_notes_cipher',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    /**
     * Get list of cases with student demographics and counsellor info.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getListWithPatients(?string $status = null, ?string $category = null, int $limit = 50, ?int $page = null, ?string $search = null): array
    {
        $builder = $this->scoped()
            ->select('counselling_cases.*, p.first_name, p.last_name, p.mis_id, p.kind, u.username as counsellor_name, sp.program, sp.year_level, ep.department as emp_dept, ep.position as emp_position')
            ->join('university_users p', 'p.id = counselling_cases.person_id AND p.branch_id = counselling_cases.branch_id')
            ->join('user_accounts u', 'u.id = counselling_cases.counsellor_user_id AND u.branch_id = counselling_cases.branch_id')
            ->join('university_users sp', 'sp.id = p.id AND sp.branch_id = counselling_cases.branch_id', 'left')
            ->join('university_users ep', 'ep.id = p.id AND ep.branch_id = counselling_cases.branch_id', 'left')
            ->where('p.deleted_at', null)
            ->orderBy('counselling_cases.opened_at', 'DESC')
            ->orderBy('counselling_cases.id', 'DESC');

        if ($status === 'archived') {
            $builder->onlyDeleted();
        } elseif ($status !== null && $status !== '') {
            $builder->where('counselling_cases.status', $status);
        }
        if ($category !== null && $category !== '') {
            $builder->where('counselling_cases.category', $category);
        }
        if ($search !== null && trim($search) !== '') {
            \App\Libraries\LikePattern::applyGroup(
                $builder->builder(),
                ['counselling_cases.case_number', 'counselling_cases.title', 'p.first_name', 'p.last_name', 'p.mis_id'],
                trim($search)
            );
        }

        return $page === null ? $builder->findAll($limit) : $builder->paginate($limit, 'default', max(1, $page));
    }

    /**
     * Generate the next sequential case number (e.g. GC-2026-001).
     */
    public function nextCaseNumber(): string
    {
        $db = $this->db;
        if ($db->transDepth < 1 || !$db->transStatus()) {
            throw new \RuntimeException('Case numbering requires an active transaction.', 409);
        }
        // Ordinary case creation and referral handoff must hold the same tenant mutex until insert commits.
        $tenantTable = $db->protectIdentifiers($db->prefixTable('branches'));
        $tenant = \App\Services\CurrentBranch::id();
        if ($db->query("SELECT id FROM {$tenantTable} WHERE id = ? FOR UPDATE", [$tenant])->getRowArray() === null) {
            throw new \RuntimeException('Case tenant not found.', 409);
        }
        $year = \App\Services\Scheduling\SchedulingClock::now()->format('Y');
        $prefix = "GC-{$year}-";
        $table = $db->protectIdentifiers($db->prefixTable('counselling_cases'));
        // Current read, including deleted rows: compute the true maximum numeric sequence so
        // non-numeric seeded suffixes (e.g. GC-2026-AI001) never reset the sequence to 001.
        $rows = $db->query(
            "SELECT case_number FROM {$table} WHERE branch_id = ? AND case_number LIKE ? FOR UPDATE",
            [$tenant, $prefix . '%']
        )->getResultArray();

        $maxSeq = 0;
        $prefixLen = strlen($prefix);
        foreach ($rows as $row) {
            $suffix = substr((string) ($row['case_number'] ?? ''), $prefixLen);
            if ($suffix !== '' && ctype_digit($suffix)) {
                $seq = (int) $suffix;
                if ($seq > $maxSeq) {
                    $maxSeq = $seq;
                }
            }
        }

        return sprintf('%s%03d', $prefix, $maxSeq + 1);
    }
}
