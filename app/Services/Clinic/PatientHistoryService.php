<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Libraries\TablePage;
use App\Models\AppointmentModel;
use App\Models\ClinicEncounterAddendumModel;
use App\Models\ClinicEncounterModel;
use App\Models\ClinicEnrollmentClearanceModel;
use App\Models\ClinicIsolationModel;
use App\Models\ClinicLabResultModel;
use App\Models\ClinicVitalsModel;
use App\Models\EmployeeProfileModel;
use App\Models\HealthProfileModel;
use App\Models\PersonModel;
use App\Models\StudentProfileModel;
use App\Services\CurrentBranch;
use App\Services\Scheduling\SchedulingClock;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

final class PatientHistoryService
{
    private const PORTAL_ACTIVE_STATUSES = ['requested', 'scheduled', 'confirmed', 'checked_in'];
    public const VALID_BLOOD_TYPES = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
    public const MAX_HEALTH_TEXT_LENGTH = 2000;

    private PersonModel $personModel;
    private StudentProfileModel $studentModel;
    private EmployeeProfileModel $employeeModel;
    private HealthProfileModel $healthModel;
    private ClinicEncounterModel $encounterModel;
    private ClinicVitalsModel $vitalsModel;
    private AppointmentModel $appointmentModel;
    private ?BaseConnection $db = null;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db;
        $this->personModel = new PersonModel($db);
        $this->studentModel = new StudentProfileModel($db);
        $this->employeeModel = new EmployeeProfileModel($db);
        $this->healthModel = new HealthProfileModel($db);
        $this->encounterModel = new ClinicEncounterModel($db);
        $this->vitalsModel = new ClinicVitalsModel($db);
        $this->appointmentModel = new AppointmentModel($db);
    }

    /**
     * Builds a comprehensive patient health chart. Portal and print callers retain
     * complete history unless the authorized staff route opts into named pages.
     *
     * @param array<string, mixed>|null $historyQuery Null retains the legacy full-history contract.
     * @return array<string, mixed>
     */
    public function getPatientChart(int $personId, bool $includeAppointments = true, ?array $historyQuery = null): array
    {
        $person = $this->personModel->scoped()->find($personId);
        if ($person === null) {
            throw new \InvalidArgumentException("Person ID {$personId} not found.");
        }
        if (empty($person['email']) && !empty($person['first_name']) && !empty($person['last_name'])) {
            $person['email'] = \App\Services\UniversityEmail::derive(
                (string) $person['first_name'],
                (string) $person['last_name']
            );
        }

        $studentProfile = ($person['kind'] === 'student') ? $this->studentModel->select('program, year_level, section, department')->findByPersonId($personId) : null;
        $employeeProfile = ($person['kind'] === 'employee') ? $this->employeeModel->select('department, position, employment_status, is_teaching')->findByPersonId($personId) : null;
        $healthProfile = $this->healthModel->findByPersonId($personId);

        $db = $this->db ?? \Config\Database::connect();
        $tenant = CurrentBranch::id();
        $historyPages = [];
        $historyPagination = [];
        if ($historyQuery !== null) {
            foreach (['visits', 'labs', 'clearances', 'isolation'] as $list) {
                $historyPages[$list] = TablePage::forList($historyQuery, $list . '_page');
                if (!in_array($historyPages[$list]->perPage, [25, 50, 100], true)) {
                    throw new \InvalidArgumentException('Per page must be 25, 50 or 100.', 422);
                }
                $historyPagination[$list] = $historyPages[$list]->metadata(0, 0);
            }
        }

        $encounterQuery = $db->table('patient_charts')
            ->where('patient_charts.branch_id', $tenant)
            ->where('patient_charts.chart_type', 'clinic_encounter')
            ->where('patient_charts.person_id', $personId)
            ->where('patient_charts.deleted_at', null);
        $encounterPage = $this->chartHistoryPage((clone $encounterQuery)
            ->select('patient_charts.*, u.username as attending_name, enc_u.username as encoder_name')
            ->join('user_accounts u', 'u.id = patient_charts.attending_user_id AND u.branch_id = patient_charts.branch_id', 'left')
            ->join('user_accounts enc_u', 'enc_u.id = patient_charts.encoded_by_user_id AND enc_u.branch_id = patient_charts.branch_id', 'left')
            ->orderBy('COALESCE(patient_charts.visited_at, patient_charts.started_at)', 'DESC', false)
            ->orderBy('patient_charts.id', 'DESC'), $historyPages['visits'] ?? null);
        $encounters = array_map(
            static fn (array $row): array => \App\Services\Crypto\EncryptionService::decryptRowFields(
                $row,
                'patient_charts',
                \App\Models\ClinicEncounterModel::ENCRYPTED_COLUMNS,
                'person_id',
                $tenant
            ),
            $encounterPage['rows']
        );
        $openVisit = null;
        if ($historyQuery !== null) {
            $historyPagination['visits'] = $encounterPage['pagination'];
            // An older unfinished encounter must never disappear behind a history page.
            $rawOpenVisit = (clone $encounterQuery)->where('patient_charts.status', 'in_progress')
                ->orderBy('COALESCE(patient_charts.visited_at, patient_charts.started_at)', 'DESC', false)
                ->orderBy('patient_charts.id', 'DESC')->get(1)->getRowArray();
            $openVisit = $rawOpenVisit !== null
                ? \App\Services\Crypto\EncryptionService::decryptRowFields(
                    $rawOpenVisit,
                    'patient_charts',
                    \App\Models\ClinicEncounterModel::ENCRYPTED_COLUMNS,
                    'person_id',
                    $tenant
                )
                : null;
        }

        // Recent vitals trend
        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'clinic_vitals')) {
            $vitalsHistory = $db->table('clinic_vitals')
                ->select('clinic_vitals.*, e.started_at')
                ->join('patient_charts e', 'e.id = clinic_vitals.encounter_id AND e.branch_id = clinic_vitals.branch_id AND e.deleted_at IS NULL')
                ->where('clinic_vitals.branch_id', $tenant)
                ->where('e.person_id', $personId)
                ->orderBy('clinic_vitals.recorded_at', 'DESC')
                ->get(10)
                ->getResultArray();
        } else {
            $vitalsHistory = $db->table('patient_charts e')
                ->select('e.id, e.id AS encounter_id, e.branch_id, e.bp_systolic, e.bp_diastolic, e.pulse_bpm, e.temp_c, e.spo2_pct, e.weight_kg, e.height_cm, e.bmi, e.vitals_recorded_by_user_id AS recorded_by_user_id, COALESCE(e.vitals_recorded_at, e.started_at) AS recorded_at, e.started_at', false)
                ->where('e.branch_id', $tenant)
                ->where('e.chart_type', 'clinic_encounter')
                ->where('e.person_id', $personId)
                ->where('e.deleted_at', null)
                ->groupStart()
                    ->where('e.bp_systolic IS NOT NULL', null, false)
                    ->orWhere('e.bp_diastolic IS NOT NULL', null, false)
                    ->orWhere('e.pulse_bpm IS NOT NULL', null, false)
                    ->orWhere('e.temp_c IS NOT NULL', null, false)
                    ->orWhere('e.spo2_pct IS NOT NULL', null, false)
                    ->orWhere('e.weight_kg IS NOT NULL', null, false)
                    ->orWhere('e.height_cm IS NOT NULL', null, false)
                ->groupEnd()
                ->orderBy('COALESCE(e.vitals_recorded_at, e.started_at)', 'DESC', false)
                ->orderBy('e.id', 'DESC')
                ->get(10)
                ->getResultArray();
        }
        foreach ($vitalsHistory as &$v) {
            if (($v['bmi'] ?? null) === null || $v['bmi'] === '') {
                $computedBmi = \App\Models\ClinicVitalsModel::computeBmi($v['weight_kg'] ?? null, $v['height_cm'] ?? null);
                if ($computedBmi !== null) {
                    $v['bmi'] = number_format($computedBmi, 2, '.', '');
                }
            }
        }
        unset($v);

        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'clinic_treatments')) {
            $treatments = $db->table('clinic_treatments t')
                ->select('t.encounter_id, t.diagnosis, t.treatment_plan, t.services_rendered')
                ->join('patient_charts e', 'e.id = t.encounter_id AND e.branch_id = t.branch_id AND e.deleted_at IS NULL')
                ->where('t.branch_id', $tenant)->where('e.person_id', $personId)
                ->orderBy('e.started_at', 'DESC')->get()->getResultArray();
        } else {
            $treatments = $db->table('patient_charts e')
                ->select('e.id AS encounter_id, e.diagnosis, e.treatment_plan, e.services_rendered')
                ->where('e.branch_id', $tenant)
                ->where('e.chart_type', 'clinic_encounter')
                ->where('e.person_id', $personId)
                ->where('e.deleted_at', null)
                ->groupStart()
                    ->where('e.diagnosis IS NOT NULL', null, false)
                    ->orWhere('e.treatment_plan IS NOT NULL', null, false)
                    ->orWhere('e.services_rendered IS NOT NULL', null, false)
                ->groupEnd()
                ->orderBy('e.started_at', 'DESC')
                ->orderBy('e.id', 'DESC')
                ->get()
                ->getResultArray();
            $treatments = array_map(
                static fn (array $row): array => \App\Services\Crypto\EncryptionService::decryptRowFields(
                    $row,
                    'patient_charts',
                    \App\Models\ClinicEncounterModel::ENCRYPTED_COLUMNS,
                    'person_id',
                    $tenant
                ),
                $treatments
            );
        }
        $dispensations = $db->table('clinic_dispensations d')
            ->select('d.encounter_id, d.quantity, d.instructions, d.created_at')
            ->join('patient_charts e', 'e.id = d.encounter_id AND e.branch_id = d.branch_id AND e.deleted_at IS NULL')
            ->join('clinic_medicines m', 'm.id = d.medicine_id AND m.branch_id = d.branch_id')
            ->join('clinic_medicine_batches b', 'b.id = d.batch_id AND b.medicine_id = d.medicine_id AND b.branch_id = d.branch_id')
            ->where('d.branch_id', $tenant)->where('e.person_id', $personId);
        if ((new InventoryService($db))->isInstalled()) {
            $dispensations->select('COALESCE(d.snapshot_name, m.name) AS medicine_name, COALESCE(d.snapshot_strength, m.strength) AS strength, COALESCE(d.snapshot_unit, m.unit_of_measure) AS unit_of_measure, COALESCE(d.snapshot_batch_number, b.batch_number) AS batch_number, COALESCE(d.snapshot_expiration_date, b.expiration_date) AS expiration_date, correction.id AS reversed_by_operation_id, correction.reversal_mode AS correction_mode', false)
                ->join('clinic_stock_ledger correction', 'correction.reversal_of = d.operation_id AND correction.branch_id = d.branch_id', 'left');
        } else {
            $dispensations->select('m.name AS medicine_name, m.strength, m.unit_of_measure, b.batch_number, b.expiration_date');
        }
        $dispensations = $dispensations->orderBy('d.created_at', 'DESC')->orderBy('d.id', 'DESC')->get()->getResultArray();

        $appointments = [];
        if ($includeAppointments) {
            // Never hide an actionable request behind the capped history list.
            $activeAppointments = $this->appointmentModel->scoped()
                ->select('appointments.*')
                ->select("COALESCE(NULLIF(TRIM(CONCAT_WS(' ', provider.first_name, provider.last_name)), ''), u.username) AS provider_name", false)
                ->join('unit_staff staff', 'staff.id = appointments.staff_assignment_id AND staff.branch_id = appointments.branch_id AND staff.unit = appointments.unit', 'left')
                ->join('university_users provider', 'provider.id = staff.person_id AND provider.branch_id = staff.branch_id', 'left')
                ->join('user_accounts u', 'u.id = appointments.provider_user_id AND u.branch_id = appointments.branch_id', 'left')
                ->where('appointments.person_id', $personId)
                ->whereIn('appointments.status', ['requested', 'scheduled', 'confirmed', 'checked_in'])
                ->orderBy('appointments.starts_at', 'ASC')
                ->findAll();
            $recentAppointments = $this->appointmentModel->scoped()
                ->select('appointments.*')
                ->select("COALESCE(NULLIF(TRIM(CONCAT_WS(' ', provider.first_name, provider.last_name)), ''), u.username) AS provider_name", false)
                ->join('unit_staff staff', 'staff.id = appointments.staff_assignment_id AND staff.branch_id = appointments.branch_id AND staff.unit = appointments.unit', 'left')
                ->join('university_users provider', 'provider.id = staff.person_id AND provider.branch_id = staff.branch_id', 'left')
                ->join('user_accounts u', 'u.id = appointments.provider_user_id AND u.branch_id = appointments.branch_id', 'left')
                ->where('appointments.person_id', $personId)
                ->whereIn('appointments.status', ['completed', 'cancelled', 'no_show'])
                ->orderBy('appointments.starts_at', 'DESC')
                ->findAll(10);
            $appointments = array_merge($activeAppointments, $recentAppointments);
        }

        $currentSy = self::currentSchoolYear();
        $syWindow = self::schoolYearUtcBounds($currentSy);
        $syVisits = 0;
        $topComplaints = [];
        $totalVisits = count($encounters);
        $lastVisitAt = $encounters[0]['visited_at'] ?? ($encounters[0]['started_at'] ?? null);
        if ($historyQuery !== null) {
            $visitAt = 'COALESCE(' . $db->protectIdentifiers('patient_charts.visited_at') . ', '
                . $db->protectIdentifiers('patient_charts.started_at') . ')';
            $summary = (clone $encounterQuery)
                ->select('COUNT(*) AS total_visits, MAX(' . $visitAt . ') AS last_visit_at, '
                    . 'SUM(CASE WHEN ' . $visitAt . ' >= ' . $db->escape($syWindow[0])
                    . ' AND ' . $visitAt . ' < ' . $db->escape($syWindow[1])
                    . ' THEN 1 ELSE 0 END) AS current_sy_visits', false)
                ->get()->getRowArray();
            $totalVisits = (int) ($summary['total_visits'] ?? 0);
            $syVisits = (int) ($summary['current_sy_visits'] ?? 0);
            $lastVisitAt = $summary['last_visit_at'] ?? null;
            // chief_complaint is encrypted at rest; aggregate in PHP after decryption.
            $complaintRows = (clone $encounterQuery)
                ->select('patient_charts.person_id, patient_charts.chief_complaint')
                ->where('patient_charts.chief_complaint IS NOT NULL', null, false)
                ->orderBy($visitAt, 'DESC', false)
                ->orderBy('patient_charts.id', 'DESC')
                ->get()->getResultArray();
            $complaintCounts = [];
            foreach ($complaintRows as $row) {
                $dec = \App\Services\Crypto\EncryptionService::decryptRowFields(
                    $row,
                    'patient_charts',
                    ['chief_complaint'],
                    'person_id',
                    $tenant
                );
                $label = trim((string) ($dec['chief_complaint'] ?? ''));
                if ($label !== '') {
                    $complaintCounts[$label] = ($complaintCounts[$label] ?? 0) + 1;
                }
            }
            arsort($complaintCounts);
            foreach (array_slice($complaintCounts, 0, 5, true) as $label => $cnt) {
                $topComplaints[] = ['label' => $label, 'count' => $cnt];
            }
        } else {
            $complaintCounts = [];
            foreach ($encounters as $enc) {
                $ts = (string) ($enc['visited_at'] ?? $enc['started_at'] ?? '');
                if ($ts >= $syWindow[0] && $ts < $syWindow[1]) {
                    $syVisits++;
                }
                $label = trim((string) ($enc['chief_complaint'] ?? ''));
                if ($label !== '') {
                    $complaintCounts[$label] = ($complaintCounts[$label] ?? 0) + 1;
                }
            }
            arsort($complaintCounts);
            foreach (array_slice($complaintCounts, 0, 5, true) as $label => $cnt) {
                $topComplaints[] = ['label' => $label, 'count' => $cnt];
            }
        }
        $visitSummary = [
            'total_visits'        => $totalVisits,
            'current_sy_visits'   => $syVisits,
            'current_school_year' => $currentSy,
            'last_visit_at'       => $lastVisitAt,
            'top_complaints'      => $topComplaints,
        ];

        $labResults = [];
        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'clinic_lab_results')) {
            $labPage = $this->chartHistoryPage($db->table('clinic_lab_results l')
                ->select('l.*, u.username AS recorded_by_name')
                ->join('user_accounts u', 'u.id = l.recorded_by_user_id AND u.branch_id = l.branch_id', 'left')
                ->where('l.branch_id', $tenant)->where('l.person_id', $personId)->where('l.deleted_at', null)
                ->orderBy('COALESCE(l.submitted_at, l.created_at)', 'DESC', false)->orderBy('l.id', 'DESC'),
                $historyPages['labs'] ?? null);
            $labResults = array_map(
                static fn (array $row): array => \App\Services\Crypto\EncryptionService::decryptRowFields(
                    $row,
                    'clinic_lab_results',
                    \App\Models\ClinicLabResultModel::ENCRYPTED_COLUMNS,
                    'person_id',
                    $tenant
                ),
                $labPage['rows']
            );
            if ($historyQuery !== null) {
                $historyPagination['labs'] = $labPage['pagination'];
            }
        }
        $enrollmentClearances = [];
        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'clinic_cases')) {
            $clearancePage = $this->chartHistoryPage($db->table('clinic_cases c')
                ->select('c.*, u.username AS cleared_by_name')
                ->join('user_accounts u', 'u.id = c.cleared_by_user_id AND u.branch_id = c.branch_id', 'left')
                ->where('c.branch_id', $tenant)->where('c.case_type', 'enrollment_clearance')->where('c.person_id', $personId)->where('c.deleted_at', null)
                ->orderBy('c.school_year', 'DESC')->orderBy('c.id', 'DESC'), $historyPages['clearances'] ?? null);
            $enrollmentClearances = $this->hydrateClearanceLabs($db, $tenant, $clearancePage['rows']);
            if ($historyQuery !== null) {
                $historyPagination['clearances'] = $clearancePage['pagination'];
            }
        }
        $isolationCases = [];
        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'clinic_cases')) {
            $isolationPage = $this->chartHistoryPage($db->table('clinic_cases i')
                ->select('i.*, rep.username AS reported_by_name, clr.username AS cleared_by_name')
                ->join('user_accounts rep', 'rep.id = i.reported_by_user_id AND rep.branch_id = i.branch_id', 'left')
                ->join('user_accounts clr', 'clr.id = i.cleared_by_user_id AND clr.branch_id = i.branch_id', 'left')
                ->where('i.branch_id', $tenant)->where('i.case_type', 'isolation')->where('i.person_id', $personId)->where('i.deleted_at', null)
                ->orderBy('i.isolation_start_date', 'DESC')->orderBy('i.id', 'DESC'), $historyPages['isolation'] ?? null);
            $isolationCases = array_map(
                static fn (array $row): array => IsolationTrackingService::decryptRow($row, $tenant),
                $isolationPage['rows']
            );
            if ($historyQuery !== null) {
                $historyPagination['isolation'] = $isolationPage['pagination'];
            }
        }

        $historyState = [];
        if ($historyQuery !== null) {
            $historyState = ['history_pagination' => $historyPagination, 'open_visit' => $openVisit];
        }

        // Fail-closed metadata-only read audit for non-self clinical chart views (RA 10173).
        $actor = (new \App\Services\AuthenticatedUser())->current();
        $isSelfView = $actor !== null
            && in_array((string) ($actor['role'] ?? ''), ['student', 'employee'], true)
            && (int) ($actor['person_id'] ?? 0) === $personId;
        if ($actor !== null && ! $isSelfView) {
            (new \App\Services\Audit\AuditService(null, $db))->log(
                'clinic.patient.read',
                'patient',
                (string) $personId,
                'read',
                ['person_id' => $personId, 'encounter_count' => $totalVisits],
                $actor['id'] ?? null,
                isset($actor['role']) ? (string) $actor['role'] : null
            );
        }

        return $historyState + [
            'person'                => $person,
            'student_profile'       => $studentProfile,
            'employee_profile'      => $employeeProfile,
            'health_profile'        => $healthProfile,
            'encounters'            => $encounters,
            'visit_summary'         => $visitSummary,
            'vitals_history'        => $vitalsHistory,
            'appointments'          => $appointments,
            'treatment_history'     => $treatments,
            'dispensation_history'  => $dispensations,
            'lab_results'           => $labResults,
            'enrollment_clearances' => $enrollmentClearances,
            'isolation_cases'       => $isolationCases,
        ];
    }

    /** Counts the full scoped history before applying a staff cursor. */
    private function chartHistoryPage(BaseBuilder $builder, ?TablePage $page): array
    {
        if ($page === null) {
            return ['rows' => $builder->get()->getResultArray()];
        }
        $total = (clone $builder)->countAllResults();
        $pagination = $page->metadata($total, $total);
        $rows = $builder->get($page->perPage, ($pagination['page'] - 1) * $page->perPage)->getResultArray();
        return compact('rows', 'pagination');
    }

    /**
     * Returns the signed-in person's appointments with portal filters applied.
     *
     * @param array{service?: string, status?: string, sort?: string} $filters
     * @return array<int, array<string, mixed>>
     */
    public function getPortalAppointments(int $personId, array $filters = []): array
    {
        return $this->orderedPortalAppointments($personId, $filters)->findAll();
    }

    /**
     * Returns a counted, bounded page without changing the mobile API's list contract.
     *
     * @param array{service?: string, status?: string, sort?: string, page?: int|string, per_page?: int|string} $filters
     * @return array{appointments: array, pagination: array}
     */
    public function getPortalAppointmentsPage(int $personId, array $filters = []): array
    {
        $perPage = filter_var($filters['per_page'] ?? 25, FILTER_VALIDATE_INT);
        $perPage = in_array($perPage, [20, 25, 50, 100], true) ? $perPage : 25;
        $page = max(1, (int) filter_var($filters['page'] ?? 1, FILTER_VALIDATE_INT));
        $total = $this->portalAppointmentQuery($personId)->countAllResults();
        $filtered = $this->portalAppointmentQuery($personId, $filters)->countAllResults();
        $pages = max(1, (int) ceil($filtered / $perPage));
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;

        return [
            'appointments' => $this->orderedPortalAppointments($personId, $filters)->findAll($perPage, $offset),
            'pagination' => [
                'page' => $page, 'pages' => $pages, 'per_page' => $perPage,
                'total' => $total, 'filtered' => $filtered,
                'from' => $filtered === 0 ? 0 : $offset + 1,
                'to' => min($offset + $perPage, $filtered),
            ],
        ];
    }

    private function portalAppointmentQuery(int $personId, array $filters = []): AppointmentModel
    {
        $service = (string) ($filters['service'] ?? 'all');
        if (!in_array($service, ['all', 'clinic', 'guidance'], true)) {
            $service = 'all';
        }

        $status = (string) ($filters['status'] ?? 'all');
        $statuses = match ($status) {
            'active' => self::PORTAL_ACTIVE_STATUSES,
            'requested' => ['requested'],
            'confirmed' => ['scheduled', 'confirmed'],
            'checked_in' => ['checked_in'],
            'completed' => ['completed'],
            'cancelled' => ['cancelled'],
            'no_show' => ['no_show'],
            default => [],
        };

        $builder = $this->appointmentModel->scoped()->where('appointments.person_id', $personId);

        if ($service !== 'all') {
            $builder->where('appointments.unit', $service);
        }
        if ($statuses !== []) {
            $builder->whereIn('appointments.status', $statuses);
        }

        return $builder;
    }

    private function orderedPortalAppointments(int $personId, array $filters): AppointmentModel
    {
        $builder = $this->portalAppointmentQuery($personId, $filters)
            ->select('appointments.*')
            ->select("COALESCE(NULLIF(TRIM(CONCAT_WS(' ', provider.first_name, provider.last_name)), ''), u.username) AS provider_name", false)
            ->join('unit_staff staff', 'staff.id = appointments.staff_assignment_id AND staff.branch_id = appointments.branch_id AND staff.unit = appointments.unit', 'left')
            ->join('university_users provider', 'provider.id = staff.person_id AND provider.branch_id = staff.branch_id', 'left')
            ->join('user_accounts u', 'u.id = appointments.provider_user_id AND u.branch_id = appointments.branch_id', 'left');
        $db = $builder->builder()->db();
        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'queue_entries')) {
            $queueTable = $db->protectIdentifiers($db->prefixTable('queue_entries'));
            $builder->select("(SELECT qe.status FROM {$queueTable} qe WHERE qe.branch_id = appointments.branch_id AND qe.appointment_id = appointments.id ORDER BY qe.id DESC LIMIT 1) AS queue_status", false);
        }
        $sort = $filters['sort'] ?? 'upcoming';
        if (in_array($sort, ['date_asc', 'date_desc'], true)) {
            $direction = $sort === 'date_asc' ? 'ASC' : 'DESC';
            return $builder->orderBy('appointments.starts_at', $direction)->orderBy('appointments.id', $direction);
        }

        // Match the portal's active-first order, including deterministic ties across pages.
        $status = $db->protectIdentifiers('appointments.status');
        $startsAt = $db->protectIdentifiers('appointments.starts_at');
        $id = $db->protectIdentifiers('appointments.id');
        $active = "{$status} IN ('requested', 'scheduled', 'confirmed', 'checked_in')";
        return $builder->orderBy("CASE WHEN {$active} THEN 0 ELSE 1 END", 'ASC', false)
            ->orderBy("CASE WHEN {$active} THEN {$startsAt} END", 'ASC', false)
            ->orderBy("CASE WHEN {$active} THEN {$id} END", 'ASC', false)
            ->orderBy('appointments.starts_at', 'DESC')
            ->orderBy('appointments.id', 'DESC');
    }

    /** Returns one appointment only when it belongs to the given person. */
    public function getPortalAppointment(int $personId, int $appointmentId): ?array
    {
        $builder = $this->appointmentModel->scoped()
            ->select('appointments.*')
            ->select("COALESCE(NULLIF(TRIM(CONCAT_WS(' ', provider.first_name, provider.last_name)), ''), u.username) AS provider_name", false)
            ->join('unit_staff staff', 'staff.id = appointments.staff_assignment_id AND staff.branch_id = appointments.branch_id AND staff.unit = appointments.unit', 'left')
            ->join('university_users provider', 'provider.id = staff.person_id AND provider.branch_id = staff.branch_id', 'left')
            ->join('user_accounts u', 'u.id = appointments.provider_user_id AND u.branch_id = appointments.branch_id', 'left');
        $db = $builder->builder()->db();
        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'queue_entries')) {
            $queueTable = $db->protectIdentifiers($db->prefixTable('queue_entries'));
            $builder->select("(SELECT qe.status FROM {$queueTable} qe WHERE qe.branch_id = appointments.branch_id AND qe.appointment_id = appointments.id ORDER BY qe.id DESC LIMIT 1) AS queue_status", false);
        }
        return $builder
            ->where('appointments.person_id', $personId)
            ->where('appointments.id', $appointmentId)
            ->first();
    }

    /**
     * Update health profile (allergies, chronic conditions, blood type).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateHealthProfile(int $personId, array $data): array
    {
        // Subject access must be enforced here, not only by the route filter: without this the
        // method would create or overwrite a health profile for any person_id the caller supplied,
        // including a person in another tenant or a soft-deleted one, because the only lookup below
        // scopes `health_profiles` rather than `university_users`. Matches recordLabResult() and
        // upsertEnrollmentClearance().
        $person = $this->personModel->scoped()->find($personId);
        if ($person === null) {
            throw new \InvalidArgumentException("Person ID {$personId} not found.", 404);
        }

        $existing = $this->healthModel->findByPersonId($personId);
        $clean = static fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $pick = static fn (string $k) => array_key_exists($k, $data) ? $clean($data[$k]) : ($existing[$k] ?? null);

        $bloodType = $clean($data['blood_type'] ?? null);
        if ($bloodType !== null) {
            $bloodType = strtoupper($bloodType);
            if (!in_array($bloodType, self::VALID_BLOOD_TYPES, true)) {
                throw new \InvalidArgumentException(
                    'Invalid blood type. Allowed values: ' . implode(', ', self::VALID_BLOOD_TYPES) . '.',
                    422
                );
            }
        }

        $textFields = [
            'allergies'             => $clean($data['allergies'] ?? null),
            'chronic_conditions'    => $clean($data['chronic_conditions'] ?? null),
            'medical_history_notes' => $pick('medical_history_notes'),
            'surgical_history'      => $pick('surgical_history'),
            'immunization_notes'    => $pick('immunization_notes'),
            'family_history'        => $pick('family_history'),
        ];
        foreach ($textFields as $field => $val) {
            if (is_string($val) && mb_strlen($val) > self::MAX_HEALTH_TEXT_LENGTH) {
                throw new \InvalidArgumentException(
                    "Health profile field '{$field}' must not exceed " . self::MAX_HEALTH_TEXT_LENGTH . ' characters.',
                    422
                );
            }
        }

        $payload = [
            'branch_id'  => CurrentBranch::id(),
            'person_id'  => $personId,
            'blood_type' => $bloodType,
        ] + $textFields;

        if ($existing !== null) {
            $this->healthModel->update($existing['id'], $payload);
        } else {
            $this->healthModel->insert($payload);
        }

        return $this->healthModel->findByPersonId($personId);
    }

    /**
     * Record a diagnostic / laboratory result (for enrollment exam or next-day encounter follow-up).
     * Automatically appends a signed addendum if linked to a sealed encounter.
     */
    public function recordLabResult(int $personId, array $data, int $actorUserId): array
    {
        if ($actorUserId < 1) {
            throw new \InvalidArgumentException('Authenticated clinician is required.', 422);
        }
        $person = $this->personModel->scoped()->find($personId);
        if ($person === null) {
            throw new \InvalidArgumentException("Person ID {$personId} not found.", 404);
        }
        $testName = trim((string) ($data['test_name'] ?? ''));
        if ($testName === '' || mb_strlen($testName) > 100) {
            throw new \InvalidArgumentException('Laboratory test name is required (1 to 100 characters).', 422);
        }
        $resultStatus = trim((string) ($data['result_status'] ?? 'pending'));
        if (!in_array($resultStatus, ['pending', 'normal', 'abnormal', 'inconclusive'], true)) {
            throw new \InvalidArgumentException('Invalid lab result status.', 422);
        }
        $contextType = trim((string) ($data['context_type'] ?? 'encounter_followup'));
        if (!in_array($contextType, ['encounter_followup', 'enrollment_annual', 'other'], true)) {
            throw new \InvalidArgumentException('Invalid laboratory context type.', 422);
        }
        $schoolYear = trim((string) ($data['school_year'] ?? self::currentSchoolYear()));
        if (!preg_match('/\A\d{4}-\d{4}\z/D', $schoolYear)) {
            throw new \InvalidArgumentException('School year must follow YYYY-YYYY format.', 422);
        }
        $summary = trim((string) ($data['result_summary'] ?? ''));
        $notes = trim((string) ($data['clinical_notes'] ?? ''));
        $encounterId = null;
        if (!empty($data['encounter_id'])) {
            $encId = filter_var($data['encounter_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($encId === false) {
                throw new \InvalidArgumentException('Invalid encounter reference.', 422);
            }
            $enc = $this->encounterModel->scoped()->where('person_id', $personId)->find($encId);
            if ($enc === null) {
                throw new \InvalidArgumentException('Linked encounter not found for this patient.', 404);
            }
            $encounterId = $encId;
        }

        $nowUtc = gmdate('Y-m-d H:i:s');
        $submittedAt = $resultStatus !== 'pending' ? $nowUtc : null;
        $requestedAt = !empty($data['requested_date']) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', (string) $data['requested_date'])
            ? trim((string) $data['requested_date']) . ' 00:00:00'
            : $nowUtc;

        $db = \Config\Database::connect();
        $model = new ClinicLabResultModel($db);
        $insertData = [
            'branch_id'           => CurrentBranch::id(),
            'person_id'           => $personId,
            'encounter_id'        => $encounterId,
            'school_year'         => $schoolYear,
            'context_type'        => $contextType,
            'test_name'           => $testName,
            'result_status'       => $resultStatus,
            'result_summary'      => $summary !== '' ? $summary : null,
            'clinical_notes'      => $notes !== '' ? $notes : null,
            'requested_at'        => $requestedAt,
            'submitted_at'        => $submittedAt,
            'recorded_by_user_id' => $actorUserId,
        ];
        if (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'attachment_disk_path', 'clinic_lab_results')) {
            foreach ([
                'attachment_disk_path',
                'attachment_original_name',
                'attachment_mime',
                'attachment_size_bytes',
                'attachment_sha256',
            ] as $attachCol) {
                if (array_key_exists($attachCol, $data)) {
                    $insertData[$attachCol] = $data[$attachCol];
                }
            }
        }
        $labId = $model->insert($insertData);
        if ($labId === false) {
            throw new \RuntimeException('Could not save laboratory result.');
        }

        if ($encounterId !== null) {
            $enc = $this->encounterModel->scoped()->find($encounterId);
            if ($enc !== null && in_array($enc['status'], ['completed', 'referred'], true)) {
                $addendumNote = sprintf(
                    '[%s · %s] %s%s',
                    $testName,
                    strtoupper($resultStatus),
                    $summary !== '' ? $summary : 'Result logged',
                    $notes !== '' ? ' — ' . $notes : ''
                );
                (new ClinicEncounterAddendumModel($db))->insert([
                    'branch_id'      => CurrentBranch::id(),
                    'encounter_id'   => $encounterId,
                    'addendum_type'  => 'lab_followup',
                    'note'           => $addendumNote,
                    'lab_result_id'  => (int) $labId,
                    'author_user_id' => $actorUserId,
                ]);
            }
        }

        return $model->scoped()->find((int) $labId);
    }

    /**
     * Create or update a school-year enrollment / annual health clearance checklist (Clinic internal; no BFO link).
     */
    public function upsertEnrollmentClearance(int $personId, array $data, int $actorUserId): array
    {
        if ($actorUserId < 1) {
            throw new \InvalidArgumentException('Authenticated clinician is required.', 422);
        }
        $person = $this->personModel->scoped()->find($personId);
        if ($person === null) {
            throw new \InvalidArgumentException("Person ID {$personId} not found.", 404);
        }
        $schoolYear = trim((string) ($data['school_year'] ?? self::currentSchoolYear()));
        if (!preg_match('/\A\d{4}-\d{4}\z/D', $schoolYear)) {
            throw new \InvalidArgumentException('School year must follow YYYY-YYYY format.', 422);
        }
        $semester = trim((string) ($data['semester'] ?? '1st Semester'));
        if (!in_array($semester, ['1st Semester', '2nd Semester', 'Summer', 'Annual'], true)) {
            throw new \InvalidArgumentException('Choose a valid enrollment term.', 422);
        }
        $category = trim((string) ($data['applicant_category'] ?? ($person['kind'] === 'employee' ? 'employee' : 'freshman')));
        if (!in_array($category, ['freshman', 'transferee', 'returning', 'employee'], true)) {
            throw new \InvalidArgumentException('Invalid applicant category.', 422);
        }
        $status = trim((string) ($data['clearance_status'] ?? 'pending'));
        if (!in_array($status, ['pending', 'cleared', 'hold_followup'], true)) {
            throw new \InvalidArgumentException('Invalid clearance status.', 422);
        }

        $checklistKeys = ['physical_exam', 'cbc', 'urinalysis', 'chest_xray', 'fecalysis', 'dental_exam'];
        $submittedChecklist = is_array($data['checklist'] ?? null) ? $data['checklist'] : [];
        $checklist = [];
        foreach ($checklistKeys as $item) {
            $checklist[$item] = !empty($submittedChecklist[$item]);
        }

        $remarks = trim((string) ($data['remarks'] ?? ''));
        $model = new ClinicEnrollmentClearanceModel();
        $hasCaseType = \App\Services\Database\SchemaCapabilities::fieldExists($model->db, 'case_type', 'clinic_cases');
        $existingQuery = $model->scoped()
            ->where('person_id', $personId)
            ->where('school_year', $schoolYear)
            ->where('semester', $semester);
        if ($hasCaseType) {
            $existingQuery->where('case_type', 'enrollment_clearance');
        }
        $existing = $existingQuery->first();

        $payload = [
            'branch_id'          => CurrentBranch::id(),
            'person_id'          => $personId,
            'school_year'        => $schoolYear,
            'semester'           => $semester,
            'applicant_category' => $category,
            'clearance_status'   => $status,
            'remarks'            => $remarks !== '' ? $remarks : null,
            'cleared_by_user_id' => $status === 'cleared' ? $actorUserId : ($existing['cleared_by_user_id'] ?? null),
            'cleared_at'         => $status === 'cleared' ? gmdate('Y-m-d H:i:s') : ($existing['cleared_at'] ?? null),
        ];
        if ($hasCaseType) {
            $payload['case_type'] = 'enrollment_clearance';
        }
        if (\App\Services\Database\SchemaCapabilities::fieldExists($model->db, 'labs_json', 'clinic_cases')) {
            $payload['labs_json'] = json_encode($checklist, JSON_THROW_ON_ERROR);
        } elseif (\App\Services\Database\SchemaCapabilities::fieldExists($model->db, 'required_labs_json', 'clinic_cases')) {
            $payload['required_labs_json'] = json_encode($checklist, JSON_THROW_ON_ERROR);
        }

        if ($existing !== null) {
            $clearanceId = (int) $existing['id'];
            $model->scoped()->update($clearanceId, $payload);
        } else {
            $clearanceId = (int) $model->insert($payload);
        }

        if (\App\Services\Database\SchemaCapabilities::tableExists($model->db, 'clinic_enrollment_clearance_labs')) {
            $model->db->table('clinic_enrollment_clearance_labs')
                ->where('branch_id', CurrentBranch::id())
                ->where('clearance_id', $clearanceId)
                ->delete();
            $batch = [];
            foreach ($checklist as $labKey => $done) {
                $batch[] = [
                    'branch_id'    => CurrentBranch::id(),
                    'clearance_id' => $clearanceId,
                    'lab_key'      => (string) $labKey,
                    'is_completed' => $done ? 1 : 0,
                ];
            }
            if ($batch !== []) {
                $model->db->table('clinic_enrollment_clearance_labs')->insertBatch($batch);
            }
        }

        $saved = $model->scoped()->find($clearanceId);
        if ($saved !== null) {
            $saved['required_labs'] = $checklist;
        }
        return $saved ?? [];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function hydrateClearanceLabs(\CodeIgniter\Database\BaseConnection $db, int $tenantId, array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $labsByClearance = [];
        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'clinic_enrollment_clearance_labs')) {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $labRows = $db->table('clinic_enrollment_clearance_labs')
                ->where('branch_id', $tenantId)
                ->whereIn('clearance_id', $ids)
                ->get()->getResultArray();
            foreach ($labRows as $lab) {
                $labsByClearance[(int) $lab['clearance_id']][(string) $lab['lab_key']] = (bool) (int) $lab['is_completed'];
            }
        }
        foreach ($rows as &$row) {
            $cid = (int) $row['id'];
            if (isset($labsByClearance[$cid])) {
                $row['required_labs'] = $labsByClearance[$cid];
            } elseif (isset($row['labs_json'])) {
                $row['required_labs'] = json_decode((string) $row['labs_json'], true) ?: [];
            } elseif (isset($row['required_labs_json'])) {
                $row['required_labs'] = json_decode((string) $row['required_labs_json'], true) ?: [];
            } else {
                $row['required_labs'] = [];
            }
        }
        unset($row);
        return $rows;
    }

    public static function currentSchoolYear(): string
    {
        $now = SchedulingClock::now();
        $year = (int) $now->format('Y');
        $month = (int) $now->format('n');
        $startYear = $month >= 6 ? $year : $year - 1;
        return $startYear . '-' . ($startYear + 1);
    }

    /** @return array{0: string, 1: string} UTC inclusive-start / exclusive-end bounds for YYYY-YYYY school year (June 1 -> May 31) */
    public static function schoolYearUtcBounds(string $schoolYear): array
    {
        $startYear = (int) substr($schoolYear, 0, 4);
        $manila = SchedulingClock::timezone();
        $utc = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable($startYear . '-06-01 00:00:00', $manila);
        $end = new \DateTimeImmutable(($startYear + 1) . '-06-01 00:00:00', $manila);
        return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $end->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

}
