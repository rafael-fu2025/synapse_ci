<?php

declare(strict_types=1);

namespace App\Models;

final class ClinicEncounterModel extends BranchModel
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
        'attending_user_id',
        'encoded_by_user_id',
        'appointment_id',
        'queue_entry_id',
        'status',
        'chief_complaint',
        'complaint_category',
        'complaint_qualifier',
        'assessment_notes',
        'disposition',
        'disposition_notes',
        'follow_up_date',
        'started_at',
        'visited_at',
        'completed_at',
        'review_requested_at',
        'review_requested_by_user_id',
        'bp_systolic',
        'bp_diastolic',
        'pulse_bpm',
        'temp_c',
        'spo2_pct',
        'weight_kg',
        'height_cm',
        'bmi',
        'vitals_recorded_by_user_id',
        'vitals_recorded_at',
        'diagnosis',
        'treatment_plan',
        'services_rendered',
        'addenda_json',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    public const ENCRYPTED_COLUMNS = [
        'chief_complaint',
        'assessment_notes',
        'disposition_notes',
        'diagnosis',
        'treatment_plan',
        'services_rendered',
    ];

    protected $beforeInsert = ['injectBranchId', 'encryptFields'];
    protected $beforeUpdate = ['applyBranchScope', 'encryptFields'];
    protected $afterFind    = ['decryptFields'];

    /**
     * @param array<string, mixed> $eventData
     * @return array<string, mixed>
     */
    protected function encryptFields(array $eventData): array
    {
        if (! isset($eventData['data']) || ! is_array($eventData['data'])) {
            return $eventData;
        }
        $data = $eventData['data'];
        $tenantId = isset($data['branch_id']) ? (int) $data['branch_id'] : \App\Services\CurrentBranch::id();
        $personId = isset($data['person_id']) ? (int) $data['person_id'] : null;
        if (($personId === null || $personId <= 0) && ! empty($eventData['id'])) {
            $rowId = is_array($eventData['id']) ? (int) ($eventData['id'][0] ?? 0) : (int) $eventData['id'];
            if ($rowId > 0) {
                $existing = $this->db->table($this->table)->select('branch_id, person_id')
                    ->where('branch_id', $tenantId)->where('id', $rowId)->get()->getRowArray();
                if ($existing !== null) {
                    $personId = (int) ($existing['person_id'] ?? 0) ?: null;
                }
            }
        }
        $data['branch_id'] = $tenantId;
        if ($personId !== null) {
            $data['person_id'] = $personId;
        }
        $encrypted = \App\Services\Crypto\EncryptionService::encryptRowFields(
            $data,
            'patient_charts',
            self::ENCRYPTED_COLUMNS,
            'person_id',
            $tenantId
        );
        foreach (self::ENCRYPTED_COLUMNS as $col) {
            if (array_key_exists($col, $eventData['data'])) {
                $eventData['data'][$col] = $encrypted[$col];
            }
        }

        return $eventData;
    }

    /**
     * @param array<string, mixed> $eventData
     * @return array<string, mixed>
     */
    protected function decryptFields(array $eventData): array
    {
        if (empty($eventData['data']) || ! is_array($eventData['data'])) {
            return $eventData;
        }
        if (! empty($eventData['singleton'])) {
            $eventData['data'] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                $eventData['data'],
                'patient_charts',
                self::ENCRYPTED_COLUMNS,
                'person_id'
            );
        } else {
            foreach ($eventData['data'] as $idx => $row) {
                if (is_array($row)) {
                    $eventData['data'][$idx] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                        $row,
                        'patient_charts',
                        self::ENCRYPTED_COLUMNS,
                        'person_id'
                    );
                }
            }
        }

        return $eventData;
    }

    /**
     * @param array{q?: string, from?: string, to?: string, complaint?: string, disposition?: string} $filters
     * @param array<string, mixed>|null $actor
     */
    public function getListPage(\App\Libraries\TablePage $page, ?string $status = null, ?string $date = null, array $filters = [], ?array $actor = null): array
    {
        $total = $this->listQuery($status === 'archived' ? 'archived' : null, null, [], $actor)->countAllResults();
        $filtered = $this->listQuery($status, $date, $filters, $actor)->countAllResults();
        $pagination = $page->metadata($total, $filtered);
        $encounters = $this->listQuery($status, $date, $filters, $actor)
            ->orderBy('COALESCE(patient_charts.visited_at, patient_charts.started_at)', 'DESC', false)
            ->orderBy('patient_charts.id', 'DESC')
            ->findAll($page->perPage, ($pagination['page'] - 1) * $page->perPage);
        return compact('encounters', 'pagination');
    }

    /**
     * Get encounters list with joined patient information.
     *
     * @param array<string, mixed>|null $actor
     * @return array<int, array<string, mixed>>
     */
    public function getListWithPatients(?string $status = null, ?string $date = null, int $limit = 50, ?array $actor = null): array
    {
        return $this->listQuery($status, $date, [], $actor)
            ->orderBy('COALESCE(patient_charts.visited_at, patient_charts.started_at)', 'DESC', false)
            ->orderBy('patient_charts.id', 'DESC')->findAll($limit);
    }

    /**
     * @param array{q?: string, from?: string, to?: string, complaint?: string, disposition?: string} $filters
     * @param array<string, mixed>|null $actor
     */
    private function listQuery(?string $status = null, ?string $date = null, array $filters = [], ?array $actor = null): self
    {
        $hasReviewCols = \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'review_requested_at', 'patient_charts')
            && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'review_requested_by_user_id', 'patient_charts');
        $select = 'patient_charts.*, p.first_name, p.last_name, p.mis_id, p.kind, u.username as attending_name, enc_u.username as encoder_name, enc_u.role as encoder_role';
        if ($hasReviewCols) {
            $select .= ', rev_u.username as review_requested_by_name';
        }
        $builder = $this->scoped()
            ->select($select)
            ->join('university_users p', 'p.id = patient_charts.person_id AND p.branch_id = patient_charts.branch_id AND p.deleted_at IS NULL')
            ->join('user_accounts u', 'u.id = patient_charts.attending_user_id AND u.branch_id = patient_charts.branch_id', 'left')
            ->join('user_accounts enc_u', 'enc_u.id = patient_charts.encoded_by_user_id AND enc_u.branch_id = patient_charts.branch_id', 'left');
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'chart_type', 'patient_charts')) {
            $builder->where('patient_charts.chart_type', 'clinic_encounter');
        }
        if ($hasReviewCols) {
            $builder->join('user_accounts rev_u', 'rev_u.id = patient_charts.review_requested_by_user_id AND rev_u.branch_id = patient_charts.branch_id', 'left');
        }
        if ($actor !== null) {
            \App\Services\Access\InternRecordGuard::excludeSelf($builder->builder(), $actor, 'patient_charts.person_id');
        }

        if ($status === 'archived') {
            $builder->onlyDeleted();
        } elseif ($status === 'awaiting_seal') {
            $builder->where('patient_charts.status', 'in_progress');
            if ($hasReviewCols) {
                $builder->where('patient_charts.review_requested_at IS NOT NULL', null, false);
            } else {
                $builder->where('enc_u.role', 'clinic_intern');
            }
        } elseif ($status !== null && $status !== '') {
            $builder->where('patient_charts.status', $status);
        }

        // Interpret Manila calendar dates cleanly against UTC-stored timestamps.
        $fromDate = trim((string) ($filters['from'] ?? ''));
        $toDate = trim((string) ($filters['to'] ?? ''));
        if ($date !== null && $date !== '' && $fromDate === '' && $toDate === '') {
            $fromDate = $date;
            $toDate = $date;
        }
        $manilaTz = \App\Services\Scheduling\SchedulingClock::timezone();
        $utcTz = new \DateTimeZone('UTC');
        if ($fromDate !== '' && preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $fromDate)) {
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, $manilaTz);
            if ($start !== false && $start->format('Y-m-d') === $fromDate) {
                $builder->where('COALESCE(patient_charts.visited_at, patient_charts.started_at) >=', $start->setTimezone($utcTz)->format('Y-m-d H:i:s'));
            }
        }
        if ($toDate !== '' && preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $toDate)) {
            $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $toDate, $manilaTz);
            if ($end !== false && $end->format('Y-m-d') === $toDate) {
                $builder->where('COALESCE(patient_charts.visited_at, patient_charts.started_at) <', $end->modify('+1 day')->setTimezone($utcTz)->format('Y-m-d H:i:s'));
            }
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $builder->groupStart();
            \App\Libraries\LikePattern::apply($builder->builder(), 'p.mis_id', $q);
            $tokens = preg_split('/[\s,]+/u', $q, -1, PREG_SPLIT_NO_EMPTY);
            if ($tokens !== []) {
                $builder->orGroupStart();
                foreach ($tokens as $token) {
                    \App\Libraries\LikePattern::applyGroup($builder->builder(), ['p.first_name', 'p.last_name', 'p.middle_name'], $token);
                }
                $builder->groupEnd();
            }
            $builder->groupEnd();
        }

        $complaint = trim((string) ($filters['complaint'] ?? ''));
        if ($complaint !== '') {
            $builder->where('patient_charts.complaint_category', $complaint);
        }

        $disposition = trim((string) ($filters['disposition'] ?? ''));
        if ($disposition !== '') {
            $builder->where('patient_charts.disposition', $disposition);
        }

        return $builder;
    }
}
