<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Libraries\LikePattern;
use App\Libraries\TablePage;
use App\Models\ClinicIsolationModel;
use App\Services\Access\InternRecordGuard;
use App\Services\Audit\AuditService;
use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use App\Services\Database\SchemaCapabilities;
use App\Services\Logging\SafeExceptionLogger;
use App\Services\Scheduling\SchedulingClock;
use App\Services\WorkflowNotifications;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Security\Exceptions\SecurityException;
use Config\Database;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Communicable disease monitoring and isolation calendar (Clinic RBAC only for patient rows; anonymized threshold alerts for leadership). */
final class IsolationTrackingService
{
    public const REDACTED_CONDITION_PLACEHOLDER = 'redacted';

    public const CONDITIONS = [
        'chickenpox' => 'Chickenpox (Varicella)',
        'measles'    => 'Measles (Rubeola)',
        'dengue'     => 'Dengue Fever',
        'covid19'    => 'COVID-19',
        'influenza'  => 'Influenza / ILI',
        'ptb'        => 'Pulmonary Tuberculosis (PTB)',
        'mumps'      => 'Mumps',
        'other'      => 'Other Communicable Illness',
    ];

    public const DEFAULT_ISOLATION_DAYS = [
        'chickenpox' => 7,
        'measles'    => 7,
        'dengue'     => 5,
        'covid19'    => 5,
        'influenza'  => 5,
        'ptb'        => 14,
        'mumps'      => 5,
        'other'      => 5,
    ];

    private BaseConnection $db;
    private ClinicIsolationModel $model;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
        $this->model = new ClinicIsolationModel($this->db);
    }

    /**
     * Monthly/filtered isolation calendar data + paginated roster + condition totals + anonymized threshold alerts.
     *
     * Pass `$actor` to apply the shared intern self-record rule; `$excludePersonId` remains for
     * callers that have already resolved an id.
     *
     * @param array<string, mixed>|null $actor
     */
    public function listing(array $filters = [], ?int $excludePersonId = null, ?array $actor = null): array
    {
        $tenantId = CurrentBranch::id();
        $manila = SchedulingClock::timezone();
        $today = SchedulingClock::today();

        $month = trim((string) ($filters['month'] ?? ''));
        if ($month === '' || ! preg_match('/\A\d{4}-\d{2}\z/D', $month)) {
            $month = substr($today, 0, 7);
        }
        $monthStart = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', $manila);
        if ($monthStart === false) {
            $month = substr($today, 0, 7);
            $monthStart = new DateTimeImmutable($month . '-01', $manila);
        }
        $monthEnd = $monthStart->modify('last day of this month');
        $monthStartIso = $monthStart->format('Y-m-d');
        $monthEndIso = $monthEnd->format('Y-m-d');

        $condition = trim((string) ($filters['condition'] ?? 'all'));
        if ($condition !== 'all' && ! isset(self::CONDITIONS[$condition])) {
            $condition = 'all';
        }
        $status = trim((string) ($filters['status'] ?? 'all'));
        if (! in_array($status, ['all', 'active_isolation', 'awaiting_clearance', 'hospitalized', 'cleared', 'archived'], true)) {
            $status = 'all';
        }
        $rawQ = is_string($filters['q'] ?? null)
            ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $filters['q']) ?? '')
            : '';
        $q = mb_substr($rawQ, 0, 120);
        $page = TablePage::forList($filters, 'page', 'per_page', 25);

        $hasCaseType = $this->hasCaseTypeColumn();
        $encryptedSchema = $this->hasEncryptedColumns();

        $baseQuery = function (bool $includeMonthScope, bool $includeSearch) use (
            $tenantId,
            $actor,
            $excludePersonId,
            $status,
            $condition,
            $today,
            $monthStartIso,
            $monthEndIso,
            $q,
            $hasCaseType,
            $encryptedSchema
        ): BaseBuilder {
            $builder = $this->db->table('clinic_cases c')
                ->select('c.*, p.mis_id, p.first_name, p.last_name, p.kind, p.program, p.year_level, p.department AS emp_dept, rep.username AS reported_by_name, clr.username AS cleared_by_name')
                ->join('university_users p', 'p.id = c.person_id AND p.branch_id = c.branch_id AND p.deleted_at IS NULL')
                ->join('user_accounts rep', 'rep.id = c.reported_by_user_id AND rep.branch_id = c.branch_id', 'left')
                ->join('user_accounts clr', 'clr.id = c.cleared_by_user_id AND clr.branch_id = c.branch_id', 'left')
                ->where('c.branch_id', $tenantId);

            if ($hasCaseType) {
                $builder->where('c.case_type', 'isolation');
            }
            if ($actor !== null) {
                // Interns must never see their own isolation case in the staff registry.
                InternRecordGuard::excludeSelf($builder, $actor, 'c.person_id');
            } elseif ($excludePersonId !== null && $excludePersonId > 0) {
                // Interns must never see their own isolation case in the staff registry.
                $builder->where('c.person_id !=', $excludePersonId);
            }
            if ($status === 'archived') {
                $builder->where('c.deleted_at !=', null);
            } else {
                $builder->where('c.deleted_at', null);
            }
            if ($condition !== 'all' && isset(self::CONDITIONS[$condition])) {
                $this->applyConditionFilter($builder, $tenantId, $condition, $encryptedSchema);
            }
            if ($status === 'awaiting_clearance') {
                $builder->where('c.clearance_status', 'active_isolation')
                    ->where('c.isolation_end_date <', $today);
            } elseif (in_array($status, ['active_isolation', 'cleared', 'hospitalized'], true)) {
                $builder->where('c.clearance_status', $status);
            }
            if ($includeMonthScope) {
                $builder->where('c.isolation_start_date <=', $monthEndIso)
                    ->where('c.isolation_end_date >=', $monthStartIso);
            }
            if ($includeSearch && $q !== '') {
                LikePattern::applyGroup($builder, ['p.first_name', 'p.last_name', 'p.mis_id', 'p.program', 'p.department'], $q);
            }

            return $builder;
        };

        // Calendar grid always receives all matching cases overlapping the selected month (unpaginated).
        $calendarCases = array_map(
            static fn (array $row): array => self::decryptRow($row, $tenantId),
            $baseQuery(true, true)
                ->orderBy('c.isolation_start_date', 'ASC')
                ->orderBy('c.id', 'DESC')
                ->get()->getResultArray()
        );

        // Roster shows cross-month active/overdue items when viewing Active or Awaiting Clearance so
        // unresolved cases never vanish on the 1st of the next month.
        $rosterIncludeMonth = ! in_array($status, ['active_isolation', 'awaiting_clearance'], true);
        $rosterTotal = (int) $baseQuery($rosterIncludeMonth, false)->countAllResults();
        $rosterFiltered = $q === ''
            ? $rosterTotal
            : (int) $baseQuery($rosterIncludeMonth, true)->countAllResults();
        $pagination = $page->metadata($rosterTotal, $rosterFiltered);

        $rosterBuilder = $baseQuery($rosterIncludeMonth, true);
        if (in_array($status, ['active_isolation', 'awaiting_clearance'], true)) {
            $rosterBuilder->orderBy('c.isolation_end_date', 'ASC')->orderBy('c.id', 'DESC');
        } else {
            $rosterBuilder->orderBy('c.isolation_start_date', 'ASC')->orderBy('c.id', 'DESC');
        }
        $rosterCases = array_map(
            static fn (array $row): array => self::decryptRow($row, $tenantId),
            $rosterBuilder
                ->limit($page->perPage, ($pagination['page'] - 1) * $page->perPage)
                ->get()->getResultArray()
        );

        // Aggregate outbreak counters strictly reflect isolation cases (no enrollment clearances,
        // no PII/person rows), while $rosterCases/$calendarCases exclude the intern's own record.
        $activeBuilder = $this->db->table('clinic_cases')
            ->where('branch_id', $tenantId)
            ->where('deleted_at', null)
            ->where('clearance_status', 'active_isolation');
        if ($hasCaseType) {
            $activeBuilder->where('case_type', 'isolation');
        }
        $allActiveCount = (int) $activeBuilder->countAllResults();

        $overdueBuilder = $this->db->table('clinic_cases')
            ->where('branch_id', $tenantId)
            ->where('deleted_at', null)
            ->where('clearance_status', 'active_isolation')
            ->where('isolation_end_date <', $today);
        if ($hasCaseType) {
            $overdueBuilder->where('case_type', 'isolation');
        }
        $overdueCount = (int) $overdueBuilder->countAllResults();

        $crossMonthBuilder = $this->db->table('clinic_cases')
            ->where('branch_id', $tenantId)
            ->where('deleted_at', null)
            ->whereIn('clearance_status', ['active_isolation', 'hospitalized'])
            ->groupStart()
                ->where('isolation_end_date <', $monthStartIso)
                ->orWhere('isolation_start_date >', $monthEndIso)
            ->groupEnd();
        if ($hasCaseType) {
            $crossMonthBuilder->where('case_type', 'isolation');
        }
        $crossMonthUnresolvedCount = (int) $crossMonthBuilder->countAllResults();

        $conditionCounts = array_fill_keys(array_keys(self::CONDITIONS), ['active' => 0, 'total' => 0]);
        $aggBuilder = $this->db->table('clinic_cases')
            ->select($encryptedSchema ? 'condition_code, condition_code_hmac, clearance_status, COUNT(*) AS cnt' : 'condition_code, clearance_status, COUNT(*) AS cnt')
            ->where('branch_id', $tenantId)
            ->where('deleted_at', null);
        if ($hasCaseType) {
            $aggBuilder->where('case_type', 'isolation');
        }
        $aggBuilder->groupBy($encryptedSchema ? ['condition_code', 'condition_code_hmac', 'clearance_status'] : ['condition_code', 'clearance_status']);
        foreach ($aggBuilder->get()->getResultArray() as $row) {
            $code = self::resolveConditionCode($row, $tenantId);
            if (! isset($conditionCounts[$code])) {
                continue;
            }
            $conditionCounts[$code]['total'] += (int) $row['cnt'];
            if ($row['clearance_status'] === 'active_isolation') {
                $conditionCounts[$code]['active'] += (int) $row['cnt'];
            }
        }

        // Fail-closed metadata-only read audit for isolation roster access (RA 10173).
        $auditActor = $actor ?? (new \App\Services\AuthenticatedUser())->current();
        if ($auditActor !== null) {
            (new \App\Services\Audit\AuditService(null, $this->db))->log(
                'clinic.isolation.list_read',
                'clinic_case',
                'list',
                'read',
                ['result_count' => count($rosterCases), 'status_filter' => $status],
                $auditActor['id'] ?? null,
                isset($auditActor['role']) ? (string) $auditActor['role'] : null
            );
        }

        return [
            'month'                     => $month,
            'monthLabel'                => $monthStart->format('F Y'),
            'prevMonth'                 => $monthStart->modify('-1 month')->format('Y-m'),
            'nextMonth'                 => $monthStart->modify('+1 month')->format('Y-m'),
            'monthStart'                => $monthStartIso,
            'monthEnd'                  => $monthEndIso,
            'today'                     => $today,
            'cases'                     => $rosterCases,
            'calendarCases'             => $calendarCases,
            'pagination'                => $pagination,
            'activeCount'               => $allActiveCount,
            'overdueCount'              => $overdueCount,
            'crossMonthUnresolvedCount' => $crossMonthUnresolvedCount,
            'conditionCounts'           => $conditionCounts,
            'alerts'                    => $this->anonymizedThresholdAlerts(),
            'filters'                   => [
                'month'     => $month,
                'condition' => $condition,
                'status'    => $status,
                'q'         => $q,
                'per_page'  => $page->perPage,
            ],
        ];
    }

    public function logCase(array $input, int $actorId, ?string $actorRole = null): array
    {
        if ($actorId < 1) {
            throw new InvalidArgumentException('Authenticated clinician is required.', 422);
        }
        $tenantId = CurrentBranch::id();
        $personId = filter_var($input['person_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($personId === false) {
            throw new InvalidArgumentException('Please select a patient.', 422);
        }
        $person = $this->db->table('university_users')
            ->where('branch_id', $tenantId)
            ->where('id', $personId)
            ->where('deleted_at', null)
            ->get()->getRowArray();
        if ($person === null) {
            throw new InvalidArgumentException('Patient not found.', 404);
        }

        $condition = trim((string) ($input['condition_code'] ?? ''));
        if (! isset(self::CONDITIONS[$condition])) {
            throw new InvalidArgumentException('Select a valid communicable disease category.', 422);
        }
        $conditionOther = trim((string) ($input['condition_other'] ?? ''));
        if ($condition === 'other' && $conditionOther === '') {
            throw new InvalidArgumentException('Please specify the illness when selecting Other.', 422);
        }

        $startRaw = trim((string) ($input['isolation_start_date'] ?? SchedulingClock::today()));
        $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $startRaw, SchedulingClock::timezone());
        if ($startDate === false || $startDate->format('Y-m-d') !== $startRaw) {
            throw new InvalidArgumentException('Provide a valid isolation start date (YYYY-MM-DD).', 422);
        }

        $daysRaw = $input['isolation_days'] ?? (self::DEFAULT_ISOLATION_DAYS[$condition] ?? 7);
        $days = filter_var($daysRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 90]]);
        if ($days === false) {
            throw new InvalidArgumentException('Isolation duration must be between 1 and 90 days.', 422);
        }
        $endDate = $startDate->modify('+' . ($days - 1) . ' days');

        $encounterId = null;
        if (! empty($input['encounter_id'])) {
            $encId = filter_var($input['encounter_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($encId !== false) {
                $encBuilder = $this->db->table('patient_charts')
                    ->where('branch_id', $tenantId)
                    ->where('id', $encId)
                    ->where('person_id', $personId)
                    ->where('deleted_at', null);
                if (SchemaCapabilities::fieldExists($this->db, 'chart_type', 'patient_charts')) {
                    $encBuilder->where('chart_type', 'clinic_encounter');
                }
                if ($encBuilder->get()->getRowArray() !== null) {
                    $encounterId = $encId;
                }
            }
        }

        $notes = trim((string) ($input['notes'] ?? ''));
        if (mb_strlen($notes) > 2000) {
            throw new InvalidArgumentException('Isolation notes must be at most 2000 characters.', 422);
        }

        $status = trim((string) ($input['clearance_status'] ?? 'active_isolation'));
        if (! in_array($status, ['active_isolation', 'hospitalized', 'cleared'], true)) {
            $status = 'active_isolation';
        }

        $hasCaseType = $this->hasCaseTypeColumn();
        $encryptedSchema = $this->hasEncryptedColumns();

        // Duplicate/overlap guard for open isolation cases with the same patient & condition.
        if (in_array($status, ['active_isolation', 'hospitalized'], true)) {
            $dupBuilder = $this->db->table('clinic_cases c')
                ->select('c.id')
                ->where('c.branch_id', $tenantId)
                ->where('c.person_id', $personId)
                ->where('c.deleted_at', null)
                ->whereIn('c.clearance_status', ['active_isolation', 'hospitalized']);
            if ($hasCaseType) {
                $dupBuilder->where('c.case_type', 'isolation');
            }
            $this->applyConditionFilter($dupBuilder, $tenantId, $condition, $encryptedSchema);
            if ($dupBuilder->get(1)->getRowArray() !== null) {
                throw new InvalidArgumentException(
                    'This patient already has an open isolation case for this condition. Extend or update the existing case instead.',
                    409
                );
            }
        }

        $trimmedOther = $conditionOther !== '' ? mb_substr($conditionOther, 0, 100) : null;
        $trimmedNotes = $notes !== '' ? $notes : null;

        $row = [
            'branch_id'            => $tenantId,
            'person_id'            => $personId,
            'encounter_id'         => $encounterId,
            'condition_code'       => $condition,
            'condition_other'      => $trimmedOther,
            'isolation_start_date' => $startDate->format('Y-m-d'),
            'isolation_days'       => $days,
            'clearance_status'     => $status,
            'notes'                => $trimmedNotes,
            'reported_by_user_id'  => $actorId,
        ];
        if ($hasCaseType) {
            $row['case_type'] = 'isolation';
        }

        if ($encryptedSchema) {
            $crypto = new EncryptionService();
            $row['condition_code'] = self::REDACTED_CONDITION_PLACEHOLDER;
            $row['condition_code_cipher'] = $crypto->encryptEnvelope(
                $condition,
                EncryptionService::contextAad($tenantId, 'clinic_cases', 'condition_code', (int) $personId)
            );
            $row['condition_code_hmac'] = self::conditionHmac($tenantId, $condition);
            $row['condition_other'] = null;
            $row['condition_other_cipher'] = $trimmedOther !== null
                ? $crypto->encryptEnvelope(
                    $trimmedOther,
                    EncryptionService::contextAad($tenantId, 'clinic_cases', 'condition_other', (int) $personId)
                )
                : null;
            $row['notes'] = null;
            $row['notes_cipher'] = $trimmedNotes !== null
                ? $crypto->encryptEnvelope(
                    $trimmedNotes,
                    EncryptionService::contextAad($tenantId, 'clinic_cases', 'notes', (int) $personId)
                )
                : null;
        }

        if ($this->db->DBDriver !== 'MySQLi') {
            $row['isolation_end_date'] = $endDate->format('Y-m-d');
        }

        $resolvedRole = $this->resolveActorRole($actorId, $actorRole, $tenantId);
        $workflowRecorded = false;
        $stored = $this->inTransaction(function () use (
            $row,
            $tenantId,
            $actorId,
            $resolvedRole,
            $condition,
            $startDate,
            $days,
            $status,
            $encounterId,
            &$workflowRecorded
        ): array {
            $id = $this->model->insert($row);
            if ($id === false) {
                throw new RuntimeException('Could not log communicable isolation case.');
            }
            $caseId = (int) $id;

            $this->recordAudit('isolation.logged', $caseId, 'create', [
                'case_type'            => 'isolation',
                'isolation_start_date' => $startDate->format('Y-m-d'),
                'isolation_days'       => $days,
                'clearance_status'     => $status,
                'encounter_id'         => $encounterId,
            ], $actorId, $resolvedRole);

            if (WorkflowNotifications::available($this->db)) {
                $distinctCount = $this->distinctRecentCaseCount($condition, 14);
                $today = SchedulingClock::today();
                if ($distinctCount >= 5) {
                    WorkflowNotifications::record(
                        $this->db,
                        'clinic_isolation_threshold',
                        'clinic',
                        $caseId,
                        'threshold_' . $condition . '_danger_' . $today,
                        $actorId
                    );
                    $workflowRecorded = true;
                } elseif ($distinctCount >= 2) {
                    WorkflowNotifications::record(
                        $this->db,
                        'clinic_isolation_threshold',
                        'clinic',
                        $caseId,
                        'threshold_' . $condition . '_warning_' . $today,
                        $actorId
                    );
                    $workflowRecorded = true;
                }
            }

            $fetched = $this->model->scoped()->find($caseId);

            return is_array($fetched) ? self::decryptRow($fetched, $tenantId) : [];
        }, $workflowRecorded);

        return $stored;
    }

    public function clearCase(int $caseId, int $actorId, string $status = 'cleared', ?string $notes = null, ?string $actorRole = null): array
    {
        if (! in_array($status, ['cleared', 'hospitalized', 'active_isolation'], true)) {
            throw new InvalidArgumentException('Invalid clearance status.', 422);
        }
        $tenantId = CurrentBranch::id();
        $query = $this->model->scoped();
        if ($this->hasCaseTypeColumn()) {
            $query->where('case_type', 'isolation');
        }
        $existing = $query->find($caseId);
        if ($existing === null) {
            throw new InvalidArgumentException('Isolation case not found.', 404);
        }

        $previousStatus = (string) ($existing['clearance_status'] ?? 'active_isolation');
        $existingDecrypted = self::decryptRow($existing, $tenantId);
        $update = [
            'clearance_status'   => $status,
            'cleared_at'         => $status === 'active_isolation' ? null : gmdate('Y-m-d H:i:s'),
            'cleared_by_user_id' => $status === 'active_isolation' ? null : $actorId,
        ];
        if ($notes !== null && trim($notes) !== '') {
            $existingNotes = trim((string) ($existingDecrypted['notes'] ?? ''));
            $combinedNotes = trim(($existingNotes !== '' ? $existingNotes . "\n" : '') . 'Clearance note: ' . trim($notes));
            if ($this->hasEncryptedColumns()) {
                $crypto = new EncryptionService();
                $update['notes'] = null;
                $update['notes_cipher'] = $crypto->encryptEnvelope(
                    $combinedNotes,
                    EncryptionService::contextAad($tenantId, 'clinic_cases', 'notes', (int) ($existing['person_id'] ?? 0))
                );
            } else {
                $update['notes'] = $combinedNotes;
            }
        }

        $resolvedRole = $this->resolveActorRole($actorId, $actorRole, $tenantId);
        $workflowRecorded = false;

        return $this->inTransaction(function () use (
            $caseId,
            $update,
            $status,
            $previousStatus,
            $actorId,
            $resolvedRole,
            $tenantId,
            &$workflowRecorded
        ): array {
            $this->model->scoped()->update($caseId, $update);

            $eventType = $status === 'cleared' ? 'isolation.cleared' : 'isolation.updated';
            $this->recordAudit($eventType, $caseId, $status, [
                'from_status' => $previousStatus,
                'to_status'   => $status,
            ], $actorId, $resolvedRole);

            if ($status === 'cleared' && WorkflowNotifications::available($this->db)) {
                WorkflowNotifications::record(
                    $this->db,
                    'clinic_isolation_cleared',
                    'clinic',
                    $caseId,
                    'cleared_' . $caseId . '_' . gmdate('YmdHis'),
                    $actorId
                );
                $workflowRecorded = true;
            }

            $updated = $this->model->scoped()->find($caseId);

            return is_array($updated) ? self::decryptRow($updated, $tenantId) : [];
        }, $workflowRecorded);
    }

    public function extendCase(int $caseId, int $actorId, int $isolationDays, ?string $notes = null, ?string $actorRole = null): array
    {
        if ($isolationDays < 1 || $isolationDays > 90) {
            throw new InvalidArgumentException('Isolation duration must be between 1 and 90 days.', 422);
        }
        $tenantId = CurrentBranch::id();
        $query = $this->model->scoped();
        if ($this->hasCaseTypeColumn()) {
            $query->where('case_type', 'isolation');
        }
        $existing = $query->find($caseId);
        if ($existing === null) {
            throw new InvalidArgumentException('Isolation case not found.', 404);
        }
        $currentStatus = (string) ($existing['clearance_status'] ?? 'active_isolation');
        if (! in_array($currentStatus, ['active_isolation', 'hospitalized'], true)) {
            throw new RuntimeException('Only active or hospitalized isolation cases can be extended.', 409);
        }

        $oldDays = (int) ($existing['isolation_days'] ?? 1);
        $startRaw = (string) ($existing['isolation_start_date'] ?? SchedulingClock::today());
        $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $startRaw, SchedulingClock::timezone())
            ?: SchedulingClock::now();
        $newEndDate = $startDate->modify('+' . ($isolationDays - 1) . ' days');

        $update = [
            'isolation_days' => $isolationDays,
        ];
        if ($this->db->DBDriver !== 'MySQLi') {
            $update['isolation_end_date'] = $newEndDate->format('Y-m-d');
        }
        if ($notes !== null && trim($notes) !== '') {
            $existingDecrypted = self::decryptRow($existing, $tenantId);
            $existingNotes = trim((string) ($existingDecrypted['notes'] ?? ''));
            $combinedNotes = trim(($existingNotes !== '' ? $existingNotes . "\n" : '') . 'Extension note: ' . trim($notes));
            if ($this->hasEncryptedColumns()) {
                $crypto = new EncryptionService();
                $update['notes'] = null;
                $update['notes_cipher'] = $crypto->encryptEnvelope(
                    $combinedNotes,
                    EncryptionService::contextAad($tenantId, 'clinic_cases', 'notes', (int) ($existing['person_id'] ?? 0))
                );
            } else {
                $update['notes'] = $combinedNotes;
            }
        }

        $resolvedRole = $this->resolveActorRole($actorId, $actorRole, $tenantId);
        $workflowRecorded = false;

        return $this->inTransaction(function () use (
            $caseId,
            $update,
            $oldDays,
            $isolationDays,
            $actorId,
            $resolvedRole,
            $tenantId
        ): array {
            $this->model->scoped()->update($caseId, $update);
            $this->recordAudit('isolation.extended', $caseId, 'extend', [
                'from_days' => $oldDays,
                'to_days'   => $isolationDays,
            ], $actorId, $resolvedRole);

            $updated = $this->model->scoped()->find($caseId);

            return is_array($updated) ? self::decryptRow($updated, $tenantId) : [];
        }, $workflowRecorded);
    }

    /**
     * Batch-loads open (active_isolation / hospitalized) isolation cases keyed by person_id
     * for Queue Board and Encounter Header warnings in a single query.
     *
     * @param list<int> $personIds
     * @return array<int, array{id: int, condition_code: string, condition_label: string, clearance_status: string, isolation_start_date: string, isolation_end_date: string, isolation_days: int}>
     */
    public function activeCasesForPersons(array $personIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $personIds), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || ! SchemaCapabilities::tableExists($this->db, 'clinic_cases')) {
            return [];
        }
        $tenantId = CurrentBranch::id();
        $builder = $this->db->table('clinic_cases c')
            ->where('c.branch_id', $tenantId)
            ->where('c.deleted_at', null)
            ->whereIn('c.person_id', $ids)
            ->whereIn('c.clearance_status', ['active_isolation', 'hospitalized'])
            ->orderBy('c.isolation_end_date', 'DESC')
            ->orderBy('c.id', 'DESC');
        if ($this->hasCaseTypeColumn()) {
            $builder->where('c.case_type', 'isolation');
        }

        $map = [];
        foreach ($builder->get()->getResultArray() as $row) {
            $pid = (int) ($row['person_id'] ?? 0);
            if ($pid < 1 || isset($map[$pid])) {
                continue;
            }
            $dec = self::decryptRow($row, $tenantId);
            $code = (string) ($dec['condition_code'] ?? 'other');
            $isUnreadable = ! empty($dec['decryption_failed']) || $code === self::REDACTED_CONDITION_PLACEHOLDER;
            $label = $isUnreadable
                ? 'Communicable illness'
                : (self::CONDITIONS[$code] ?? ucfirst($code));
            if ($code === 'other' && ! $isUnreadable && ! empty($dec['condition_other'])) {
                $label = (string) $dec['condition_other'];
            }
            $map[$pid] = [
                'id'                   => (int) $dec['id'],
                'condition_code'       => $code,
                'condition_label'      => $label,
                'clearance_status'     => (string) ($dec['clearance_status'] ?? 'active_isolation'),
                'isolation_start_date' => (string) ($dec['isolation_start_date'] ?? ''),
                'isolation_end_date'   => (string) ($dec['isolation_end_date'] ?? ''),
                'isolation_days'       => (int) ($dec['isolation_days'] ?? 0),
            ];
        }

        return $map;
    }

    /**
     * Computes anonymized cluster/threshold alerts over the trailing N days using distinct patients.
     * Contains strictly condition name, count, unit/department aggregate, and window — NEVER patient PII.
     *
     * @return list<array{condition_code: string, condition_label: string, case_count: int, window_days: int, cohort_summary: string, severity: string}>
     */
    public function anonymizedThresholdAlerts(int $windowDays = 14, int $threshold = 2): array
    {
        $tenantId = CurrentBranch::id();
        $since = SchedulingClock::now()->modify('-' . ($windowDays - 1) . ' days')->format('Y-m-d');
        $encryptedSchema = $this->hasEncryptedColumns();

        $select = $encryptedSchema
            ? "c.person_id, c.condition_code, c.condition_code_hmac, COALESCE(p.department, p.program, 'General Campus') AS unit_group"
            : "c.person_id, c.condition_code, COALESCE(p.department, p.program, 'General Campus') AS unit_group";

        $builder = $this->db->table('clinic_cases c')
            ->select($select, false)
            ->join('university_users p', 'p.id = c.person_id AND p.branch_id = c.branch_id AND p.deleted_at IS NULL')
            ->where('c.branch_id', $tenantId)
            ->where('c.deleted_at', null)
            ->where('c.isolation_start_date >=', $since);
        if ($this->hasCaseTypeColumn()) {
            $builder->where('c.case_type', 'isolation');
        }

        /** @var array<string, array<int, true>> $personsByCode */
        $personsByCode = [];
        /** @var array<string, array<string, array<int, true>>> $cohortPersons */
        $cohortPersons = [];
        foreach ($builder->get()->getResultArray() as $row) {
            $code = self::resolveConditionCode($row, $tenantId);
            $pid = (int) ($row['person_id'] ?? 0);
            if ($pid < 1) {
                continue;
            }
            $unit = trim((string) ($row['unit_group'] ?? ''));
            if ($unit === '') {
                $unit = 'General Campus';
            }
            $personsByCode[$code][$pid] = true;
            $cohortPersons[$code][$unit][$pid] = true;
        }

        $totalsByCode = [];
        foreach ($personsByCode as $code => $personSet) {
            $totalsByCode[$code] = count($personSet);
        }
        arsort($totalsByCode);

        $alerts = [];
        foreach ($totalsByCode as $code => $count) {
            if ($count < $threshold) {
                continue;
            }
            $unitCounts = [];
            foreach ($cohortPersons[$code] ?? [] as $unit => $set) {
                $unitCounts[$unit] = count($set);
            }
            arsort($unitCounts);
            $topCohorts = array_slice($unitCounts, 0, 3, true);
            $cohortSummaryParts = [];
            foreach ($topCohorts as $unitName => $unitCnt) {
                $cohortSummaryParts[] = $unitName . ' (' . $unitCnt . ')';
            }

            $alerts[] = [
                'condition_code'  => $code,
                'condition_label' => self::CONDITIONS[$code] ?? ucfirst($code),
                'case_count'      => $count,
                'window_days'     => $windowDays,
                'cohort_summary'  => implode(', ', $cohortSummaryParts),
                'severity'        => $count >= 5 ? 'danger' : 'warning',
            ];
        }

        return $alerts;
    }

    /**
     * Computes a tenant-scoped, HKDF-keyed blind index for communicable-disease SQL aggregation/filtering
     * without storing plaintext diagnosis codes at rest.
     */
    public static function conditionHmac(int $tenantId, string $conditionCode): string
    {
        $master = null;
        foreach (['CLINIC_ISOLATION_KEY', 'COUNSELLING_KEY', 'encryption.key'] as $var) {
            $raw = env($var);
            if (is_string($raw) && trim($raw) !== '') {
                $master = $raw;
                break;
            }
        }
        if ($master === null) {
            throw new SecurityException('Encryption key is not configured for isolation diagnosis protection.');
        }

        $key = hash_hkdf('sha256', $master, 32, 'humus:clinic:isolation-condition:v1');

        return hash_hmac('sha256', $tenantId . ':' . $conditionCode, $key);
    }

    private static function matchConditionHmac(array $row, int $tenantId): ?string
    {
        $hmac = trim((string) ($row['condition_code_hmac'] ?? ''));
        if ($hmac === '') {
            return null;
        }
        foreach (array_keys(self::CONDITIONS) as $candidate) {
            if (hash_equals(self::conditionHmac($tenantId, $candidate), $hmac)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Resolves the canonical condition code from either a tenant-keyed HMAC blind index or a legacy
     * plaintext row.
     *
     * @param array<string, mixed> $row
     */
    public static function resolveConditionCode(array $row, int $tenantId): string
    {
        $matched = self::matchConditionHmac($row, $tenantId);
        if ($matched !== null) {
            return $matched;
        }

        $plain = trim((string) ($row['condition_code'] ?? ''));
        if ($plain !== '' && $plain !== self::REDACTED_CONDITION_PLACEHOLDER) {
            return $plain;
        }

        return 'other';
    }

    /**
     * Decrypts AAD-bound diagnosis fields (`condition_code`, `condition_other`, `notes`) onto a row
     * while stripping raw ciphertext columns from caller-facing arrays.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function decryptRow(array $row, int $tenantId): array
    {
        $row['decryption_failed'] = false;
        $hasCipher = ! empty($row['condition_code_cipher'])
            || ! empty($row['condition_other_cipher'])
            || ! empty($row['notes_cipher']);
        if (! $hasCipher) {
            if (! empty($row['condition_code_hmac'])) {
                $matched = self::matchConditionHmac($row, $tenantId);
                if ($matched !== null) {
                    $row['condition_code'] = $matched;
                } elseif (trim((string) ($row['condition_code'] ?? '')) === self::REDACTED_CONDITION_PLACEHOLDER) {
                    $row['decryption_failed'] = true;
                }
            } elseif (trim((string) ($row['condition_code'] ?? '')) === self::REDACTED_CONDITION_PLACEHOLDER) {
                $row['decryption_failed'] = true;
            }

            return $row;
        }

        $personId = isset($row['person_id']) ? (int) $row['person_id'] : null;
        try {
            $crypto = new EncryptionService();
            if (! empty($row['condition_code_cipher'])) {
                $row['condition_code'] = $crypto->decryptEnvelope(
                    (string) $row['condition_code_cipher'],
                    EncryptionService::contextAad($tenantId, 'clinic_cases', 'condition_code', $personId)
                );
            }
            if (! empty($row['condition_other_cipher'])) {
                $row['condition_other'] = $crypto->decryptEnvelope(
                    (string) $row['condition_other_cipher'],
                    EncryptionService::contextAad($tenantId, 'clinic_cases', 'condition_other', $personId)
                );
            }
            if (! empty($row['notes_cipher'])) {
                $row['notes'] = $crypto->decryptEnvelope(
                    (string) $row['notes_cipher'],
                    EncryptionService::contextAad($tenantId, 'clinic_cases', 'notes', $personId)
                );
            }
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'clinic.isolation.decrypt', [
                'case_id' => isset($row['id']) ? (int) $row['id'] : null,
            ], 'error');
            $row['decryption_failed'] = true;
            try {
                $matched = self::matchConditionHmac($row, $tenantId);
                $row['condition_code'] = $matched ?? self::REDACTED_CONDITION_PLACEHOLDER;
            } catch (Throwable) {
                $row['condition_code'] = self::REDACTED_CONDITION_PLACEHOLDER;
            }
        }

        unset($row['condition_code_cipher'], $row['condition_other_cipher'], $row['notes_cipher']);

        return $row;
    }

    private function applyConditionFilter(BaseBuilder $builder, int $tenantId, string $condition, bool $encryptedSchema): void
    {
        if ($encryptedSchema) {
            $condHmac = self::conditionHmac($tenantId, $condition);
            $builder->groupStart()
                ->where('c.condition_code_hmac', $condHmac)
                ->orWhere('c.condition_code', $condition)
                ->groupEnd();
        } else {
            $builder->where('c.condition_code', $condition);
        }
    }

    private function distinctRecentCaseCount(string $condition, int $windowDays = 14): int
    {
        $tenantId = CurrentBranch::id();
        $since = SchedulingClock::now()->modify('-' . ($windowDays - 1) . ' days')->format('Y-m-d');
        $builder = $this->db->table('clinic_cases c')
            ->select('COUNT(DISTINCT c.person_id) AS cnt', false)
            ->where('c.branch_id', $tenantId)
            ->where('c.deleted_at', null)
            ->where('c.isolation_start_date >=', $since);
        if ($this->hasCaseTypeColumn()) {
            $builder->where('c.case_type', 'isolation');
        }
        $this->applyConditionFilter($builder, $tenantId, $condition, $this->hasEncryptedColumns());
        $row = $builder->get()->getRowArray();

        return (int) ($row['cnt'] ?? 0);
    }

    private function resolveActorRole(int $actorId, ?string $actorRole, int $tenantId): string
    {
        if ($actorRole !== null && trim($actorRole) !== '') {
            return trim($actorRole);
        }
        $row = $this->db->table('user_accounts')
            ->select('role')
            ->where('branch_id', $tenantId)
            ->where('id', $actorId)
            ->get(1)
            ->getRowArray();

        return is_array($row) && ! empty($row['role']) ? (string) $row['role'] : 'clinic_staff';
    }

    /** @param array<string, mixed> $payload */
    private function recordAudit(string $eventType, int $caseId, string $action, array $payload, int $actorId, string $actorRole): void
    {
        if (! SchemaCapabilities::tableExists($this->db, 'audit_logs')) {
            return;
        }
        (new AuditService(db: $this->db))->log(
            $eventType,
            'clinic_isolation_cases',
            (string) $caseId,
            $action,
            $payload,
            $actorId,
            $actorRole
        );
    }

    private function inTransaction(callable $operation, bool &$workflowRecorded): mixed
    {
        $ownsTransaction = $this->db->transDepth === 0;
        if ($ownsTransaction) {
            $this->db->resetTransStatus();
            if (! $this->db->transBegin()) {
                throw new RuntimeException('Could not begin isolation transaction.');
            }
        }
        try {
            $result = $operation();
            if ($ownsTransaction && (! $this->db->transStatus() || ! $this->db->transCommit())) {
                throw new RuntimeException('Could not commit isolation changes.');
            }
        } catch (Throwable $e) {
            if ($ownsTransaction) {
                try {
                    $this->db->transRollback();
                } finally {
                    $this->db->resetTransStatus();
                }
            }
            throw $e;
        }

        if ($ownsTransaction && $workflowRecorded) {
            WorkflowNotifications::dispatchBestEffort(20, $this->db);
        }

        return $result;
    }

    private function hasCaseTypeColumn(): bool
    {
        return SchemaCapabilities::fieldExists($this->db, 'case_type', 'clinic_cases');
    }

    private function hasEncryptedColumns(): bool
    {
        return SchemaCapabilities::hasColumns($this->db, 'clinic_cases', [
            'condition_code_cipher',
            'condition_code_hmac',
            'condition_other_cipher',
            'notes_cipher',
        ]);
    }
}
