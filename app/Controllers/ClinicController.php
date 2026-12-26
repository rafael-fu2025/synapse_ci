<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Access\InternCapabilities;
use App\Models\ClinicEncounterModel;
use App\Models\ClinicMedicineModel;
use App\Models\HealthProfileModel;
use App\Models\PersonModel;
use App\Models\QueueEntryModel;
use App\Models\StudentProfileModel;
use App\Models\EmployeeProfileModel;
use App\Services\Clinic\EncounterService;
use App\Services\Clinic\InventoryService;
use App\Services\Clinic\IsolationTrackingService;
use App\Services\Clinic\PatientHistoryService;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\DashboardCache;
use App\Services\Referrals\ReferralService;
use App\Services\Reporting\ClinicMedicalCertificateLatex;
use App\Services\Reporting\ClinicReportInsights;
use App\Services\Reporting\ClinicSummaryReportLatex;
use App\Services\Reporting\ClinicSummaryReportService;
use App\Services\Reporting\ExportPdf;
use App\Services\Reporting\LatexReportCompiler;
use App\Services\Scheduling\SchedulingClock;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

final class ClinicController extends BaseController
{
    private EncounterService $encounterService;
    private PatientHistoryService $historyService;
    private ClinicEncounterModel $encounterModel;
    private ClinicMedicineModel $medicineModel;
    private PersonModel $personModel;

    public function __construct()
    {
        $this->encounterService = new EncounterService();
        $this->historyService = new PatientHistoryService();
        $this->encounterModel = new ClinicEncounterModel();
        $this->medicineModel = new ClinicMedicineModel();
        $this->personModel = new PersonModel();
    }

    /**
     * Clinic Workstation Main Dashboard.
     */
    public function dashboard()
    {
        $tenantId = CurrentBranch::id();
        $db = Database::connect();

        $today = SchedulingClock::today();
        $rangeKey = (string) ($this->request->getGet('range') ?? '7d');
        if (!in_array($rangeKey, ['7d', '30d', 'sy'], true)) {
            $rangeKey = '7d';
        }
        $cacheKey = $rangeKey === '7d' ? 'clinic.dashboard' : ('clinic.dashboard.' . $rangeKey);

        // A workstation reload must not re-run the whole summary; the payload
        // describes today only, so a short TTL cannot cross a day boundary.
        $metrics = DashboardCache::remember($cacheKey, DashboardCache::TTL, static function () use ($db, $tenantId, $today, $rangeKey): array {
            $queueWaiting = $db->table('queue_entries')
                ->where('branch_id', $tenantId)->where('unit', 'clinic')->where('queue_date', $today)
                ->where('status', 'waiting')->countAllResults();
            $queueCalled = $db->table('queue_entries')
                ->where('branch_id', $tenantId)->where('unit', 'clinic')->where('queue_date', $today)
                ->where('status', 'called')->countAllResults();
            $queueCompleted = $db->table('queue_entries')
                ->where('branch_id', $tenantId)->where('unit', 'clinic')->where('queue_date', $today)
                ->where('status', 'done')->countAllResults();

            $encountersCount = $db->table('patient_charts')
                ->where('branch_id', $tenantId)->where('deleted_at', null)->where('status', 'completed')->countAllResults();

            $appointmentsToday = $db->table('appointments')
                ->where('branch_id', $tenantId)->where('unit', 'clinic')
                ->where('deleted_at', null)->where('local_date', $today)->countAllResults();

            $inventoryInstalled = (new InventoryService($db))->isInstalled();
            $medicinesCount = $inventoryInstalled ? $db->table('clinic_medicines')
                ->where('branch_id', $tenantId)->where('is_active', 1)->countAllResults() : null;

            $inventoryAlerts = ['low_stock' => 0, 'expired_batches' => 0, 'near_expiry_batches' => 0];
            if ($inventoryInstalled) {
                // listMedicines() returns raw medicine rows with no 'counts' key (so low_stock
                // previously always read 0 while still loading the full catalog into PHP). Compute
                // the scalar alert count directly in SQL.
                $inventoryAlerts['low_stock'] = (new InventoryService($db))->countLowStock();
                $nearLimit = date('Y-m-d', strtotime($today . ' +90 days'));
                $inventoryAlerts['expired_batches'] = (int) $db->table('clinic_medicine_batches')
                    ->where('branch_id', $tenantId)->where('remaining_quantity >', 0)
                    ->where('expiration_date <', $today)->countAllResults();
                $inventoryAlerts['near_expiry_batches'] = (int) $db->table('clinic_medicine_batches')
                    ->where('branch_id', $tenantId)->where('status', 'active')->where('remaining_quantity >', 0)
                    ->where('expiration_date >=', $today)->where('expiration_date <=', $nearLimit)->countAllResults();
            }

            $activeIsolationCount = 0;
            $isolationAlerts = [];
            if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'clinic_cases')) {
                $isoCountBuilder = $db->table('clinic_cases')
                    ->where('branch_id', $tenantId)->where('deleted_at', null)
                    ->where('clearance_status', 'active_isolation');
                if (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'case_type', 'clinic_cases')) {
                    $isoCountBuilder->where('case_type', 'isolation');
                }
                $activeIsolationCount = (int) $isoCountBuilder->countAllResults();
                $isolationAlerts = (new IsolationTrackingService($db))->anonymizedThresholdAlerts();
            }

            // Today's active queue by priority
            $triageCounts = ['emergency' => 0, 'urgent' => 0, 'routine' => 0];
            foreach ($db->table('queue_entries')
                ->where('branch_id', $tenantId)->where('unit', 'clinic')->where('queue_date', $today)
                ->whereIn('status', ['waiting', 'called', 'in_consultation'])
                ->select('priority, COUNT(*) AS total')->groupBy('priority')
                ->get()->getResultArray() as $triageRow) {
                if (isset($triageCounts[$triageRow['priority']])) {
                    $triageCounts[$triageRow['priority']] = (int) $triageRow['total'];
                }
            }

            $hasVisitedAt = \App\Services\Database\SchemaCapabilities::fieldExists($db, 'visited_at', 'patient_charts');
            $timeCol = $hasVisitedAt ? 'COALESCE(e.visited_at, e.started_at)' : 'e.started_at';

            $recentEncounters = $db->table('patient_charts e')
                ->join('university_users p', 'p.id = e.person_id AND p.branch_id = e.branch_id')
                ->join('user_accounts u', 'u.id = e.attending_user_id AND u.branch_id = e.branch_id', 'left')
                ->where('e.branch_id', $tenantId)->where('e.deleted_at', null)
                ->select('e.id, e.person_id, e.chief_complaint, e.status, e.started_at, ' . $timeCol . ' AS visited_at, p.first_name, p.last_name, p.mis_id, p.kind, u.username as attending_name', false)
                ->orderBy($timeCol, 'DESC', false)->orderBy('e.id', 'DESC')->limit(6)->get()->getResultArray();

            $openEncountersCount = (int) $db->table('patient_charts')
                ->where('branch_id', $tenantId)->where('deleted_at', null)
                ->where('status', 'in_progress')->countAllResults();

            $awaitingSealCount = 0;
            if (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'review_requested_at', 'patient_charts')) {
                $awaitingSealCount = (int) $db->table('patient_charts')
                    ->where('branch_id', $tenantId)->where('deleted_at', null)
                    ->where('status', 'in_progress')
                    ->where('review_requested_at IS NOT NULL', null, false)
                    ->countAllResults();
            }

            $activeQueuePreview = $db->table('queue_entries qe')
                ->join('university_users p', 'p.id = qe.person_id AND p.branch_id = qe.branch_id')
                ->join('university_users sp', 'sp.id = p.id', 'left')
                ->join('university_users ep', 'ep.id = p.id', 'left')
                ->where('qe.branch_id', $tenantId)->where('qe.unit', 'clinic')->where('qe.queue_date', $today)
                ->whereIn('qe.status', ['in_consultation', 'called', 'waiting'])
                ->select('qe.id, qe.person_id, qe.ticket_code, qe.status, qe.priority, qe.called_at, qe.started_at, p.first_name, p.last_name, p.mis_id, sp.program, sp.year_level, ep.department AS employee_dept')
                ->orderBy("FIELD(qe.status, 'in_consultation', 'called', 'waiting')", '', false)
                ->orderBy("FIELD(qe.priority, 'emergency', 'urgent', 'routine')", '', false)
                ->orderBy('qe.ticket_no', 'ASC')
                ->limit(4)->get()->getResultArray();

            $todaySchedule = $db->table('appointments a')
                ->join('university_users p', 'p.id = a.person_id AND p.branch_id = a.branch_id')
                ->where('a.branch_id', $tenantId)->where('a.deleted_at', null)
                ->where('a.unit', 'clinic')->where('a.local_date', $today)
                ->whereNotIn('a.status', ['cancelled', 'no_show'])
                ->select('a.id, a.person_id, a.starts_at, a.ends_at, a.status, a.type, a.reason, p.first_name, p.last_name, p.mis_id')
                ->orderBy('a.starts_at', 'ASC')->limit(5)->get()->getResultArray();

            $pendingAppointmentsCount = (int) $db->table('appointments')
                ->where('branch_id', $tenantId)->where('deleted_at', null)
                ->where('unit', 'clinic')->where('status', 'requested')->countAllResults();

            $schoolYear = PatientHistoryService::currentSchoolYear();

            if ($rangeKey === 'sy') {
                $syStartYear = (int) substr(PatientHistoryService::currentSchoolYear(), 0, 4);
                $manilaTz = SchedulingClock::timezone();
                $utcTz = new \DateTimeZone('UTC');
                $currentMonthStart = new \DateTimeImmutable(SchedulingClock::now()->format('Y-m-01 00:00:00'), $manilaTz);
                $syStartMonth = new \DateTimeImmutable($syStartYear . '-06-01 00:00:00', $manilaTz);
                $ranges = [];
                $days = [];
                for ($cursor = $syStartMonth; $cursor <= $currentMonthStart; $cursor = $cursor->modify('+1 month')) {
                    $next = $cursor->modify('+1 month');
                    $ranges[] = [
                        $cursor->setTimezone($utcTz)->format('Y-m-d H:i:s'),
                        $next->setTimezone($utcTz)->format('Y-m-d H:i:s'),
                    ];
                    $days[] = $cursor->format('M Y');
                }
            } else {
                $dayCount = $rangeKey === '30d' ? 30 : 7;
                $ranges = SchedulingClock::businessDayRanges($dayCount);
                $days = array_map(static fn (string $businessDay): string => date('M j', strtotime($businessDay)), array_keys($ranges));
            }
            $dailyEncounters = array_fill(0, count($ranges), 0);
            foreach ($db->table('patient_charts e')
                ->where('e.branch_id', $tenantId)->where('e.deleted_at', null)
                ->where($timeCol . ' >= ' . $db->escape($ranges[array_key_first($ranges)][0]), null, false)
                ->where($timeCol . ' < ' . $db->escape($ranges[array_key_last($ranges)][1]), null, false)
                ->select($timeCol . ' AS effective_at', false)->get()->getResultArray() as $encounterRow) {
                $bucket = SchedulingClock::businessDayIndex((string) $encounterRow['effective_at'], $ranges);
                if ($bucket !== null) {
                    $dailyEncounters[$bucket]++;
                }
            }

            return [
                'queueWaiting'         => $queueWaiting,
                'queueCalled'          => $queueCalled,
                'queueCompleted'       => $queueCompleted,
                'encountersCount'      => $encountersCount,
                'appointmentsToday'    => $appointmentsToday,
                'medicinesCount'       => $medicinesCount,
                'inventoryInstalled'   => $inventoryInstalled,
                'inventoryAlerts'      => $inventoryAlerts,
                'activeIsolationCount' => $activeIsolationCount,
                'isolationAlerts'      => $isolationAlerts,
                'triageCounts'             => $triageCounts,
                'recentEncounters'         => $recentEncounters,
                'openEncountersCount'      => $openEncountersCount,
                'awaitingSealCount'        => $awaitingSealCount,
                'activeQueuePreview'       => $activeQueuePreview,
                'todaySchedule'            => $todaySchedule,
                'pendingAppointmentsCount' => $pendingAppointmentsCount,
                'schoolYear'               => $schoolYear,
                'chartDays'                => $days,
                'chartSeries'              => $dailyEncounters,
            ];
        });

        $user = (new AuthenticatedUser())->current() ?? (session()->get('user') ?? []);
        $dashGrants = \App\Services\DashboardAccess::grantedMap($user, 'clinic');
        $canReadQueue = $dashGrants['clinic.queue.read'];
        $canReadEncounters = $dashGrants['clinic.encounters.read'];
        $canReadAppointments = $dashGrants['clinic.appointments.read'];
        $canReadInventory = $dashGrants['clinic.inventory.read'];
        $userPerms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
        $canReadIsolation = ($user['role'] ?? '') === 'superadmin' || in_array('clinic.isolation.read', $userPerms, true);

        if (!$canReadQueue) {
            $metrics['queueWaiting'] = 0;
            $metrics['queueCalled'] = 0;
            $metrics['queueCompleted'] = 0;
            $metrics['triageCounts'] = ['emergency' => 0, 'urgent' => 0, 'routine' => 0];
            $metrics['activeQueuePreview'] = [];
        }
        if (!$canReadEncounters) {
            $metrics['encountersCount'] = 0;
            $metrics['openEncountersCount'] = 0;
            $metrics['awaitingSealCount'] = 0;
            $metrics['recentEncounters'] = [];
            $metrics['chartDays'] = [];
            $metrics['chartSeries'] = [];
        }
        if (!$canReadAppointments) {
            $metrics['appointmentsToday'] = 0;
            $metrics['pendingAppointmentsCount'] = 0;
            $metrics['todaySchedule'] = [];
        }
        if (!$canReadInventory) {
            $metrics['medicinesCount'] = null;
            $metrics['inventoryAlerts'] = ['low_stock' => 0, 'expired_batches' => 0, 'near_expiry_batches' => 0];
        }
        if (!$canReadIsolation) {
            $metrics['activeIsolationCount'] = 0;
            $metrics['isolationAlerts'] = [];
        }

        // Interns must never see their own rows in shared dashboard previews.
        $selfPersonId = \App\Services\Access\InternRecordGuard::selfPersonId($user);
        if ($selfPersonId !== null) {
            $notSelf = static fn (array $row): bool => (int) ($row['person_id'] ?? 0) !== $selfPersonId;
            $metrics['recentEncounters'] = array_values(array_filter($metrics['recentEncounters'] ?? [], $notSelf));
            $metrics['activeQueuePreview'] = array_values(array_filter($metrics['activeQueuePreview'] ?? [], $notSelf));
            $metrics['todaySchedule'] = array_values(array_filter($metrics['todaySchedule'] ?? [], $notSelf));
        }

        return view('clinic/dashboard', $metrics + [
            'title'               => 'Clinic Dashboard',
            'pageTitle'           => 'Clinic Workstation Dashboard',
            'user'                => $user,
            'rangeKey'            => $rangeKey,
            'canReadQueue'        => $canReadQueue,
            'canReadEncounters'   => $canReadEncounters,
            'canReadAppointments' => $canReadAppointments,
            'canReadInventory'    => $canReadInventory,
            'canReadIsolation'    => $canReadIsolation,
            'breadcrumbs'         => [
                ['label' => 'Clinic', 'url' => site_url('/clinic')],
                ['label' => 'Dashboard', 'url' => ''],
            ],
        ]);
    }

    /**
     * Lightweight JSON feed for in-place dashboard intake timeframe switching (7d / 30d / sy).
     */
    public function intakeSeries(): ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');

        $rangeKey = (string) ($this->request->getGet('range') ?? '7d');
        if (!in_array($rangeKey, ['7d', '30d', 'sy'], true)) {
            $rangeKey = '7d';
        }

        try {
            $tenantId = CurrentBranch::id();
            $db = Database::connect();

            $payload = DashboardCache::remember('clinic.dashboard.intake.' . $rangeKey, DashboardCache::TTL, static function () use ($db, $tenantId, $rangeKey): array {
                $hasVisitedAt = \App\Services\Database\SchemaCapabilities::fieldExists($db, 'visited_at', 'patient_charts');
                $timeCol = $hasVisitedAt ? 'COALESCE(e.visited_at, e.started_at)' : 'e.started_at';
                $schoolYear = PatientHistoryService::currentSchoolYear();

                if ($rangeKey === 'sy') {
                    $syStartYear = (int) substr($schoolYear, 0, 4);
                    $manilaTz = SchedulingClock::timezone();
                    $utcTz = new \DateTimeZone('UTC');
                    $currentMonthStart = new \DateTimeImmutable(SchedulingClock::now()->format('Y-m-01 00:00:00'), $manilaTz);
                    $syStartMonth = new \DateTimeImmutable($syStartYear . '-06-01 00:00:00', $manilaTz);
                    $ranges = [];
                    $days = [];
                    for ($cursor = $syStartMonth; $cursor <= $currentMonthStart; $cursor = $cursor->modify('+1 month')) {
                        $next = $cursor->modify('+1 month');
                        $ranges[] = [
                            $cursor->setTimezone($utcTz)->format('Y-m-d H:i:s'),
                            $next->setTimezone($utcTz)->format('Y-m-d H:i:s'),
                        ];
                        $days[] = $cursor->format('M Y');
                    }
                } else {
                    $dayCount = $rangeKey === '30d' ? 30 : 7;
                    $ranges = SchedulingClock::businessDayRanges($dayCount);
                    $days = array_map(static fn (string $businessDay): string => date('M j', strtotime($businessDay)), array_keys($ranges));
                }

                $series = array_fill(0, count($ranges), 0);
                if ($ranges !== []) {
                    foreach ($db->table('patient_charts e')
                        ->where('e.branch_id', $tenantId)->where('e.deleted_at', null)
                        ->where($timeCol . ' >= ' . $db->escape($ranges[array_key_first($ranges)][0]), null, false)
                        ->where($timeCol . ' < ' . $db->escape($ranges[array_key_last($ranges)][1]), null, false)
                        ->select($timeCol . ' AS effective_at', false)->get()->getResultArray() as $encounterRow) {
                        $bucket = SchedulingClock::businessDayIndex((string) $encounterRow['effective_at'], $ranges);
                        if ($bucket !== null) {
                            $series[$bucket]++;
                        }
                    }
                }

                $total = array_sum($series);
                $buckets = max(1, count($series));
                $average = round($total / $buckets, 1);
                $peakValue = $series !== [] ? max($series) : 0;
                $peakIdx = $series !== [] ? array_search($peakValue, $series, true) : false;
                $peakLabel = ($peakIdx !== false && isset($days[$peakIdx])) ? (string) $days[$peakIdx] : '—';

                $subtitle = match ($rangeKey) {
                    '30d' => '30-day clinical intake trajectory · Manila business days',
                    'sy' => ($schoolYear !== '' ? 'SY ' . $schoolYear : 'School Year') . ' monthly clinical intake',
                    default => '7-day clinical intake trajectory · Manila business days',
                };

                return [
                    'rangeKey'   => $rangeKey,
                    'days'       => $days,
                    'series'     => $series,
                    'schoolYear' => $schoolYear,
                    'subtitle'   => $subtitle,
                    'avgLabel'   => $rangeKey === 'sy' ? 'Monthly Average' : 'Daily Average',
                    'avgUnit'    => $rangeKey === 'sy' ? '/ month' : '/ day',
                    'total'      => $total,
                    'average'    => $average,
                    'peakValue'  => $peakValue,
                    'peakLabel'  => $peakLabel,
                ];
            });

            return $this->response->setJSON($payload);
        } catch (\Throwable) {
            return $this->response->setStatusCode(503)->setJSON([
                'message' => 'Unable to load intake chart data right now.',
            ]);
        }
    }

    /**
     * Encounters list view.
     */
    public function encounters()
    {
        $status = (string) $this->request->getGet('status');
        $date = (string) $this->request->getGet('date');
        $filters = [
            'q'           => (string) $this->request->getGet('q'),
            'from'        => (string) $this->request->getGet('from'),
            'to'          => (string) $this->request->getGet('to'),
            'complaint'   => (string) $this->request->getGet('complaint'),
            'disposition' => (string) $this->request->getGet('disposition'),
        ];

        try {
            $page = \App\Libraries\TablePage::forList($this->request->getGet());
        } catch (\InvalidArgumentException $e) {
            return $this->response->setStatusCode(422)->setBody(esc($e->getMessage()));
        }
        $actor = (new \App\Services\AuthenticatedUser())->current();
        $result = $this->encounterModel->getListPage($page, $status, $date, $filters, $actor);
        $scope = is_array($actor) ? (new \App\Services\Archive\ArchiveAccessPolicy())->allowedScope($actor) : ['can_manage' => false, 'modules' => []];
        $canArchive = (bool) ($scope['can_manage'] ?? false) && in_array('clinic', $scope['modules'] ?? [], true);

        return view('clinic/encounters/index', [
            'title'            => 'Clinic Encounters',
            'pageTitle'        => 'Clinical Encounters',
            'encounters'       => $result['encounters'],
            'pagination'       => $result['pagination'],
            'status'           => $status,
            'date'             => $date,
            'filters'          => $filters,
            'canArchive'       => $canArchive,
            'complaintCatalog' => EncounterService::COMPLAINT_CATALOG,
            'dispositions'     => ClinicReportInsights::DISPOSITIONS,
            'breadcrumbs'      => [
                ['label' => 'Clinic', 'url' => site_url('/clinic/encounters')],
                ['label' => 'Encounters', 'url' => ''],
            ],
        ]);
    }

    /**
     * Reversibly archive a completed or referred clinic encounter.
     */
    public function archiveEncounter(int $id)
    {
        $reason = trim((string) ($this->request->getPost('reason') ?? ''));
        if ($reason === '') {
            $reason = 'Archived from clinic encounters register';
        }

        try {
            $this->authorizeClinicPermission('archive.manage');
            (new \App\Services\Archive\ArchiveService())->archive('clinic_encounter', $id, $reason);

            return $this->inventoryFormResponse(
                true,
                'Clinic encounter archived reversibly.',
                '/clinic/encounters',
                200,
                [],
                $this->navigationRefresh('/clinic/encounters', 'clinic.encounters')
            );
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/encounters');
        }
    }

    /**
     * Restore a previously archived clinic encounter.
     */
    public function restoreEncounter(int $id)
    {
        $reason = trim((string) ($this->request->getPost('reason') ?? ''));
        if ($reason === '') {
            $reason = 'Restored from clinic encounters archive';
        }

        try {
            $this->authorizeClinicPermission('archive.manage');
            (new \App\Services\Archive\ArchiveService())->restore('clinic_encounter', $id, $reason);

            return $this->inventoryFormResponse(
                true,
                'Clinic encounter restored from archive.',
                '/clinic/encounters?status=archived',
                200,
                [],
                $this->navigationRefresh('/clinic/encounters?status=archived', 'clinic.encounters')
            );
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/encounters?status=archived');
        }
    }

    /**
     * 4-step encounter consultation workspace.
     */
    public function encounter(int $id)
    {
        $inventory = new InventoryService();
        try {
            $actorId = $this->authorizeEncounter();
            $encounterPackage = $this->encounterService->getEncounterDetails($id);
        } catch (\Throwable $e) {
            $status = $e instanceof \InvalidArgumentException && $e->getCode() === 0 ? 404 : $this->inventoryErrorStatus($e);
            return $this->response->setStatusCode($status)->setBody(esc($status === 500 ? 'Encounter request failed.' : $e->getMessage()));
        }
        $inventoryInstalled = $inventory->isInstalled();
        $canDispense = false;
        if ($encounterPackage['encounter']['status'] === 'in_progress') {
            try {
                $inventory->assertAccess($actorId, true, false, 'dispense');
                $canDispense = $inventory->isInstalled();
            } catch (\RuntimeException $e) {
                if ($e->getCode() !== 403) {
                    throw $e;
                }
            }
        }
        $dispenseKey = old('idempotency_key', null, false);
        if (!is_string($dispenseKey) || !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $dispenseKey)) {
            $dispenseKey = bin2hex(random_bytes(32));
        }
        $patientId = (int) $encounterPackage['patient']['id'];

        $healthModel = new HealthProfileModel();
        $studentModel = new StudentProfileModel();
        $empModel = new EmployeeProfileModel();

        $healthProfile = $healthModel->findByPersonId($patientId);
        $studentProfile = $encounterPackage['patient']['kind'] === 'student'
            ? $studentModel->select('program, year_level')->findByPersonId($patientId) : null;
        $employeeProfile = $encounterPackage['patient']['kind'] === 'employee'
            ? $empModel->select('department')->findByPersonId($patientId) : null;

        $availableMedicines = $canDispense ? $this->medicineModel->getDispenseCatalogList() : [];
        $sessionUser = session()->get('user') ?? [];
        $perms = is_array($sessionUser['permissions'] ?? null) ? $sessionUser['permissions'] : [];
        $canSeal = in_array('clinic.encounters.seal', $perms, true);
        $canAddendum = in_array('clinic.encounters.addendum', $perms, true);
        $canCreateReferral = in_array('referrals.create', $perms, true);
        $canWriteIsolation = in_array('clinic.isolation.write', $perms, true);
        $canWriteHealth = in_array('clinic.patients.write', $perms, true);

        $referralService = new ReferralService();
        $guidanceReferralReasons = $referralService->reasonOptions('guidance');
        $linkedGuidanceReferral = null;
        $activeIsolation = null;
        $linkedIsolationCase = null;
        $db = Database::connect();
        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'referrals')) {
            $linkedGuidanceReferral = $db->table('referrals')
                ->select('id, referral_code, status, priority, reason_code, created_at')
                ->where('branch_id', CurrentBranch::id())
                ->where('source_encounter_id', $id)
                ->where('target_module', 'guidance')
                ->orderBy('id', 'DESC')
                ->get()
                ->getRowArray() ?: null;
        }
        if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'clinic_cases')) {
            $isoService = new IsolationTrackingService($db);
            $activeIsolation = $isoService->activeCasesForPersons([$patientId])[$patientId] ?? null;
            $linkedIsoBuilder = $db->table('clinic_cases')
                ->where('branch_id', CurrentBranch::id())
                ->where('encounter_id', $id)
                ->where('deleted_at', null);
            if (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'case_type', 'clinic_cases')) {
                $linkedIsoBuilder->where('case_type', 'isolation');
            }
            $linkedIsoRaw = $linkedIsoBuilder->orderBy('id', 'DESC')->get(1)->getRowArray();
            if (is_array($linkedIsoRaw)) {
                $linkedIsolationCase = IsolationTrackingService::decryptRow($linkedIsoRaw, CurrentBranch::id());
            }
        }

        $isOpenVisit = ($encounterPackage['encounter']['status'] ?? '') === 'in_progress';
        $previousVitals = $isOpenVisit
            ? (new \App\Models\ClinicVitalsModel())->findLatestForPersonExcluding($patientId, $id)
            : null;
        try {
            $actorRole = isset($sessionUser['role']) ? (string) $sessionUser['role'] : null;
            (new \App\Services\Audit\AuditService(null, $db))->log(
                'clinic.encounter.read',
                'patient_chart',
                (string) $id,
                'read',
                [
                    'encounter_id' => $id,
                    'person_id'    => $patientId,
                    'status'       => (string) ($encounterPackage['encounter']['status'] ?? ''),
                ],
                $actorId,
                $actorRole
            );
        } catch (\Throwable $e) {
            \App\Services\Logging\SafeExceptionLogger::log($e, 'clinic.encounter.read_audit', ['encounter_id' => $id]);
            return $this->response->setStatusCode(503)->setBody('Audit log failure.');
        }
        return view('clinic/encounters/stepper', [
            'title'                   => 'Visit: ' . $encounterPackage['patient']['last_name'],
            'pageTitle'               => $isOpenVisit ? 'Clinical Consultation' : 'Visit Record',
            'encounter'               => $encounterPackage,
            'healthProfile'           => $healthProfile,
            'previousVitals'          => $previousVitals,
            'studentProfile'          => $studentProfile,
            'employeeProfile'         => $employeeProfile,
            'availableMedicines'      => $availableMedicines,
            'complaintCatalog'        => EncounterService::COMPLAINT_CATALOG,
            'schoolYear'              => PatientHistoryService::currentSchoolYear(),
            'dispenseKey'             => $dispenseKey,
            'canDispense'             => $canDispense,
            'inventoryInstalled'      => $inventoryInstalled,
            'canSeal'                 => $canSeal,
            'canAddendum'             => $canAddendum,
            'canCreateReferral'       => $canCreateReferral,
            'canWriteIsolation'       => $canWriteIsolation,
            'canWriteHealth'          => $canWriteHealth,
            'activeIsolation'         => $activeIsolation,
            'linkedIsolationCase'     => $linkedIsolationCase,
            'isolationConditions'     => IsolationTrackingService::CONDITIONS,
            'isolationDefaultDays'    => IsolationTrackingService::DEFAULT_ISOLATION_DAYS,
            'guidanceReferralReasons' => $guidanceReferralReasons,
            'linkedGuidanceReferral'  => $linkedGuidanceReferral,
            'breadcrumbs'             => [
                ['label' => 'Clinic', 'url' => site_url('/clinic/encounters')],
                ['label' => 'Encounter #' . $id, 'url' => ''],
            ],
        ]);
    }

    /**
     * Step 1: Save vitals.
     */
    public function saveVitals(int $id)
    {
        $vitalsData = [
            'bp_systolic'  => $this->request->getPost('bp_systolic'),
            'bp_diastolic' => $this->request->getPost('bp_diastolic'),
            'pulse_bpm'    => $this->request->getPost('pulse_bpm'),
            'temp_c'       => $this->request->getPost('temp_c'),
            'spo2_pct'     => $this->request->getPost('spo2_pct'),
            'weight_kg'    => $this->request->getPost('weight_kg'),
            'height_cm'    => $this->request->getPost('height_cm'),
        ];

        try {
            $userId = $this->authorizeEncounter(true);
            $this->encounterService->recordVitals($id, $vitalsData, $userId);
            $healthPatch = array_intersect_key($this->encounterDraftFields(), array_flip(['blood_type', 'allergies']));
            if ($healthPatch !== []) {
                $this->encounterService->saveDraft($id, $healthPatch, $userId);
            }
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/encounters/' . $id);
        }

        return redirect()->to('/clinic/encounters/' . $id)->with('success', 'Vitals recorded successfully.');
    }

    /**
     * Step 2: Save assessment and clinical plan.
     */
    public function saveAssessment(int $id)
    {
        try {
            $this->authorizeEncounter(true);
            $chiefComplaint = $this->inventoryPostString('chief_complaint');
            $complaintCategory = $this->inventoryPostString('complaint_category');
            $complaintQualifier = $this->inventoryPostString('complaint_qualifier');
            $visitedAt = $this->inventoryPostString('visited_at');
            $assessmentNotes = $this->inventoryPostString('assessment_notes');
            $diagnosis = $this->inventoryPostString('diagnosis');
            $treatmentPlan = $this->inventoryPostString('treatment_plan');
            $servicesRendered = $this->inventoryPostString('services_rendered');

            $this->encounterService->recordAssessment(
                $id,
                $chiefComplaint,
                $assessmentNotes,
                $diagnosis,
                $treatmentPlan,
                $servicesRendered,
                $complaintCategory,
                $complaintQualifier,
                $visitedAt
            );
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/encounters/' . $id);
        }

        return redirect()->to('/clinic/encounters/' . $id)->with('success', 'Assessment and diagnosis updated.');
    }

    /**
     * Step 3: Dispense medicine via FEFO.
     */
    public function dispense(int $id)
    {
        $redirect = '/clinic/encounters/' . $id;
        try {
            $actorId = $this->inventoryActorId();
            $inventory = new InventoryService();
            $inventory->assertAccess($actorId, true, false, 'dispense');
            $inventory->assertInstalled();
            $medicineId = $this->request->getPost('medicine_id');
            if ((!is_int($medicineId) && !is_string($medicineId))
                || !preg_match('/\A[1-9][0-9]*\z/D', (string) $medicineId)
                || filter_var($medicineId, FILTER_VALIDATE_INT) === false) {
                throw new \InvalidArgumentException('A positive medicine_id is required.', 422);
            }
            $result = $inventory->dispense($id, (int) $medicineId, $this->request->getPost('quantity'),
                $this->inventoryPostString('instructions'), $actorId, $this->inventoryPostString('idempotency_key'));
            $this->logClinicAudit('clinic.medicine.dispensed', 'clinic_encounters', $id, 'dispense', [
                'medicine_id' => (int) $medicineId,
                'quantity'    => (int) $this->request->getPost('quantity'),
            ], $actorId);
            return $this->inventoryFormResponse(true, 'Medicine dispensed and inventory deducted via FEFO.', $redirect, 200, $result,
                $this->encounterRefresh($id));
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, $redirect);
        }
    }

    /**
     * Step 4: Complete encounter and seal visit.
     */
    public function complete(int $id)
    {
        try {
            $actorId = $this->authorizeEncounter(write: true, seal: true);
            $disposition = $this->inventoryPostString('disposition');

            $pendingReferral = null;
            $referralService = null;
            $referralActor = null;
            $db = Database::connect();

            if ($disposition === 'referred_to_guidance' && \App\Services\Database\SchemaCapabilities::tableExists($db, 'referrals')) {
                $existingReferral = $db->table('referrals')
                    ->select('id, referral_code')
                    ->where('branch_id', CurrentBranch::id())
                    ->where('source_encounter_id', $id)
                    ->where('target_module', 'guidance')
                    ->get()
                    ->getRowArray();

                if ($existingReferral === null) {
                    $referralService = new ReferralService();
                    $currentUser = (new AuthenticatedUser())->current() ?? [];
                    $referralActor = $referralService->authorize($currentUser, 'referrals.create', 'clinic');

                    $rawReason = $this->request->getPost('referral_reason_code');
                    $rawSummary = $this->request->getPost('referral_summary');
                    $explicitReferralFields = ($rawReason !== null || $rawSummary !== null);

                    if ($explicitReferralFields) {
                        $reasonCode = trim($this->inventoryPostString('referral_reason_code'));
                        if ($reasonCode === '' || !array_key_exists($reasonCode, $referralService->reasonOptions('guidance'))) {
                            throw new \InvalidArgumentException('Choose a reason for the Guidance referral.', 422);
                        }
                        $priority = trim($this->inventoryPostString('referral_priority'));
                        if ($priority === '') {
                            $priority = 'routine';
                        }
                        if (!in_array($priority, ['routine', 'urgent', 'crisis'], true)) {
                            throw new \InvalidArgumentException('Choose a valid referral priority.', 422);
                        }
                        $summary = trim($this->inventoryPostString('referral_summary'));
                        if ($summary === '' || mb_strlen($summary) > 2000) {
                            throw new \InvalidArgumentException('Enter a brief handoff summary (up to 2,000 characters) for Guidance.', 422);
                        }
                    } else {
                        $reasonCode = 'other';
                        $priority = 'routine';
                        $notes = trim($this->inventoryPostString('disposition_notes'));
                        $summary = $notes !== ''
                            ? mb_substr($notes, 0, 2000)
                            : ('Referred to Guidance & Counseling from Clinic encounter #' . $id);
                    }

                    $pendingReferral = [
                        'workstation'        => 'clinic',
                        'issuer_user_id'     => (int) $referralActor['id'],
                        'reason_code'        => $reasonCode,
                        'priority'           => $priority,
                        'reason_description' => $summary,
                    ];
                }
            }

            $pendingIsolation = null;
            $isolationActorRole = null;
            if (
                $disposition === 'sent_home_isolation'
                && \App\Services\Database\SchemaCapabilities::tableExists($db, 'clinic_cases')
            ) {
                $existingIsoBuilder = $db->table('clinic_cases')
                    ->select('id')
                    ->where('branch_id', CurrentBranch::id())
                    ->where('encounter_id', $id)
                    ->where('deleted_at', null);
                if (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'case_type', 'clinic_cases')) {
                    $existingIsoBuilder->where('case_type', 'isolation');
                }
                if ($existingIsoBuilder->get(1)->getRowArray() === null) {
                    $currentUser = (new AuthenticatedUser())->current() ?? [];
                    $isoRole = (string) ($currentUser['role'] ?? '');
                    $isoPerms = is_array($currentUser['permissions'] ?? null) ? $currentUser['permissions'] : [];
                    $canLogIso = $isoRole === 'superadmin' || in_array('clinic.isolation.write', $isoPerms, true);
                    $condCode = trim($this->inventoryPostString('isolation_condition_code'));
                    if ($canLogIso && $condCode !== '') {
                        if (! isset(IsolationTrackingService::CONDITIONS[$condCode])) {
                            throw new \InvalidArgumentException('Select a valid communicable disease category.', 422);
                        }
                        $condOther = trim($this->inventoryPostString('isolation_condition_other'));
                        if ($condCode === 'other' && $condOther === '') {
                            throw new \InvalidArgumentException('Please specify the illness when selecting Other.', 422);
                        }
                        $startDate = trim($this->inventoryPostString('isolation_start_date'));
                        if ($startDate === '') {
                            $startDate = \App\Services\Scheduling\SchedulingClock::today();
                        }
                        $daysRaw = trim($this->inventoryPostString('isolation_days'));
                        $days = $daysRaw !== '' ? $daysRaw : (IsolationTrackingService::DEFAULT_ISOLATION_DAYS[$condCode] ?? 7);
                        $isoStatus = trim($this->inventoryPostString('isolation_status'));
                        if (! in_array($isoStatus, ['active_isolation', 'hospitalized'], true)) {
                            $isoStatus = 'active_isolation';
                        }
                        $pendingIsolation = [
                            'condition_code'       => $condCode,
                            'condition_other'      => $condOther,
                            'isolation_start_date' => $startDate,
                            'isolation_days'       => $days,
                            'clearance_status'     => $isoStatus,
                            'notes'                => trim($this->inventoryPostString('isolation_notes')),
                        ];
                        $isolationActorRole = $isoRole !== '' ? $isoRole : 'clinic_staff';
                    }
                }
            }

            $createdReferral = null;
            $createdIsolation = null;
            $referralNotifications = [];
            $referralPendingEmails = [];

            $completed = $this->encounterService->completeEncounter(
                $id,
                $disposition,
                pendingDraft: $this->encounterDraftFields(),
                recordedByUserId: $actorId,
                withinTransaction: (
                    ($pendingReferral !== null && $referralService !== null && $referralActor !== null)
                    || $pendingIsolation !== null
                )
                    ? static function (array $lockedEncounter) use (
                        $db,
                        $actorId,
                        $pendingReferral,
                        $referralService,
                        $referralActor,
                        $pendingIsolation,
                        $isolationActorRole,
                        $id,
                        &$createdReferral,
                        &$createdIsolation,
                        &$referralNotifications,
                        &$referralPendingEmails
                    ): void {
                        if ($pendingReferral !== null && $referralService !== null && $referralActor !== null) {
                            $createdReferral = $referralService->createReferralWithinTransaction(
                                $pendingReferral + [
                                    'patient_person_id'   => (int) $lockedEncounter['person_id'],
                                    'source_encounter_id' => $id,
                                    'request_key'         => hash('sha256', 'clinic-encounter-referral:' . CurrentBranch::id() . ':' . $id),
                                ],
                                $referralActor,
                                $referralNotifications,
                                $referralPendingEmails
                            );
                        }
                        if ($pendingIsolation !== null) {
                            $createdIsolation = (new IsolationTrackingService($db))->logCase(
                                $pendingIsolation + [
                                    'person_id'    => (int) $lockedEncounter['person_id'],
                                    'encounter_id' => $id,
                                ],
                                $actorId,
                                $isolationActorRole
                            );
                        }
                    }
                    : null
            );

            $message = 'Visit completed and sealed successfully.';
            if ($createdReferral !== null && $referralService !== null) {
                try {
                    if ($referralNotifications !== []) {
                        $invalidation = new \App\Services\NotificationInvalidation($db);
                        foreach ($referralNotifications as $tenant => $ids) {
                            $invalidation->publishCommitted((int) $tenant, $ids);
                        }
                    }
                } catch (\Throwable $notifyError) {
                    \App\Services\Logging\SafeExceptionLogger::log($notifyError, 'clinic.complete.referral_notifications', [
                        'encounter_id' => $id,
                    ], 'warning');
                }
                $referralService->flushPendingEmailsList($referralPendingEmails);
                $message = 'Visit completed and Guidance referral ' . $createdReferral['referral_code'] . ' submitted.';
            } elseif ($createdIsolation !== null) {
                \App\Services\WorkflowNotifications::dispatchBestEffort(20, $db);
                $message = 'Visit completed and communicable isolation case logged.';
            }

            $this->logClinicAudit('clinic.encounter.completed', 'clinic_encounters', $id, 'complete', [
                'disposition'       => $disposition,
                'referral_code'     => $createdReferral['referral_code'] ?? null,
                'isolation_case_id' => isset($createdIsolation['id']) ? (int) $createdIsolation['id'] : null,
            ], $actorId);

            return $this->inventoryFormResponse(true, $message, '/clinic/encounters', 200, [],
                $this->navigationRefresh('/clinic/encounters', 'clinic.encounters'));
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/encounters/' . $id);
        }
    }

    /**
     * Append a signed addendum or delayed lab result to a sealed encounter.
     */
    public function saveAddendum(int $id)
    {
        try {
            $actorId = $this->authorizeClinicPermission('clinic.encounters.addendum');
            $details = $this->encounterService->getEncounterDetails($id);
            $addendumType = trim((string) ($this->request->getPost('addendum_type') ?? 'clinical_note'));
            $note = (string) ($this->request->getPost('note') ?? '');
            $testName = trim((string) ($this->request->getPost('test_name') ?? ''));

            if ($addendumType === 'lab_followup' && $testName !== '') {
                $this->historyService->recordLabResult((int) $details['patient']['id'], [
                    'encounter_id'   => $id,
                    'test_name'      => $testName,
                    'result_status'  => (string) ($this->request->getPost('result_status') ?? 'normal'),
                    'result_summary' => (string) ($this->request->getPost('result_summary') ?? ''),
                    'clinical_notes' => $note,
                    'school_year'    => PatientHistoryService::currentSchoolYear(),
                    'context_type'   => 'encounter_followup',
                ], $actorId);
            } else {
                $this->encounterService->appendAddendum($id, $actorId, $addendumType, $note);
            }

            return $this->inventoryFormResponse(true, 'Post-visit addendum recorded.', '/clinic/encounters/' . $id, 200);
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/encounters/' . $id);
        }
    }

    /**
     * Cancel an open encounter before sealing (requires clinic.encounters.seal and no active dispensations).
     */
    public function cancel(int $id)
    {
        try {
            $actorId = $this->authorizeEncounter(write: true, seal: true);
            $reason = trim($this->inventoryPostString('cancellation_reason'));
            $this->encounterService->cancelEncounter($id, $reason, $actorId);
            $this->logClinicAudit('clinic.encounter.cancelled', 'clinic_encounters', $id, 'cancel', [], $actorId);

            return $this->inventoryFormResponse(
                true,
                'Encounter cancelled.',
                '/clinic/encounters/' . $id,
                200,
                [],
                $this->navigationRefresh('/clinic/encounters/' . $id, 'clinic.encounter.' . $id)
            );
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/encounters/' . $id);
        }
    }

    public function saveDraft(int $id)
    {
        try {
            $actorId = $this->authorizeEncounter(true);
            $requestReview = $this->request->getPost('request_review') === '1';
            $this->encounterService->saveDraft($id, $this->encounterDraftFields(), $actorId, $requestReview);
            $this->logClinicAudit('clinic.encounter.draft_saved', 'clinic_encounters', $id, 'update', [
                'request_review' => $requestReview,
            ], $actorId);
            $message = $requestReview
                ? 'Clinical draft saved and flagged for attending review.'
                : 'Encounter draft saved.';
            if ($this->request->isAJAX()) {
                return $this->response->setHeader('Cache-Control', 'no-store')->setJSON([
                    'success'          => true,
                    'message'          => $message,
                    'review_requested' => $requestReview,
                    'csrf'             => ['name' => csrf_token(), 'hash' => csrf_hash()],
                ]);
            }
            return redirect()->to('/clinic/encounters/' . $id)->with('success', $message);
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/encounters/' . $id);
        }
    }

    private function encounterDraftFields(): array
    {
        $fields = array_intersect_key($this->request->getPost(), array_flip(EncounterService::DRAFT_FIELDS));
        $sessionUser = session()->get('user') ?? [];
        $perms = is_array($sessionUser['permissions'] ?? null) ? $sessionUser['permissions'] : [];
        $canWriteHealth = ($sessionUser['role'] ?? '') === 'superadmin' || in_array('clinic.patients.write', $perms, true);
        if (!$canWriteHealth) {
            unset($fields['blood_type'], $fields['allergies']);
        }
        return $fields;
    }

    /**
     * Patient Directory view.
     */
    public function patients()
    {
        $this->response->setHeader('Cache-Control', 'private, no-store')->setHeader('Vary', 'X-Requested-With');
        $fragment = $this->request->getGet('fragment') === '1';
        try {
            $assembler = new \App\Services\Clinic\ClinicPatientViewAssembler($this->encounterModel, $this->historyService);
            $result = $assembler->assembleDirectory(
                $this->inventoryActorId(),
                $this->request->getGet(),
                site_url('/clinic/patients'),
                site_url('/clinic/encounters')
            );
            $body = $result['page']->fragment
                ? '<div data-table-content>' . view('clinic/patients/_results', $result['data']) . '</div>'
                : view('clinic/patients/index', $result['data']);
            return $this->response->setBody($body);
        } catch (\Throwable $e) {
            $status = $e instanceof \InvalidArgumentException ? 422 : ($e->getCode() === 403 ? 403 : 503);
            if ($status === 503) {
                log_message('error', 'Patient directory unavailable: {exception}', ['exception' => $e]);
            }
            $message = $status === 503 ? 'Patient directory is temporarily unavailable.' : $e->getMessage();
            $this->response->setStatusCode($status);
            return $fragment || $this->request->isAJAX()
                ? $this->response->setJSON(['message' => $message])
                : $this->response->setBody(esc($message));
        }
    }

    /**
     * Patient Health Chart view.
     */
    public function patientChart(int $personId)
    {
        $this->authorizeEncounter();
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $assembler = new \App\Services\Clinic\ClinicPatientViewAssembler($this->encounterModel, $this->historyService);
            $viewData = $assembler->assembleChart(
                $personId,
                $this->inventoryActorId(),
                $this->request->getGet(),
                session()->get('user') ?? [],
                site_url('/clinic/patients/' . $personId),
                site_url('/clinic/encounters'),
                site_url('/clinic/patients')
            );
        } catch (\InvalidArgumentException $error) {
            if ($error->getCode() !== 422) {
                throw $error;
            }
            return $this->response->setStatusCode(422)->setBody(esc($error->getMessage()));
        }

        return view('clinic/patients/chart', $viewData);
    }

    /**
     * Update health profile & narrative medical history.
     */
    public function updateHealth(int $personId)
    {
        try {
            $historyService = $this->historyService;
            $this->authorizeClinicPermission('clinic.patients.write');
            $historyService->updateHealthProfile($personId, [
                'blood_type'                     => $this->request->getPost('blood_type'),
                'allergies'                      => $this->request->getPost('allergies'),
                'chronic_conditions'             => $this->request->getPost('chronic_conditions'),
                'medical_history_notes'          => $this->request->getPost('medical_history_notes'),
                'surgical_history'               => $this->request->getPost('surgical_history'),
                'immunization_notes'             => $this->request->getPost('immunization_notes'),
                'family_history'                 => $this->request->getPost('family_history'),
            ]);
        } catch (\Throwable $error) {
            if (!$this->request->isAJAX() && $this->inventoryErrorStatus($error) === 500) {
                throw $error;
            }
            return $this->inventoryFailure($error, '/clinic/patients/' . $personId);
        }

        return $this->inventoryFormResponse(true, 'Health profile updated successfully.', '/clinic/patients/' . $personId, 200, [],
            $this->patientRefresh($personId));
    }

    public function saveLabResult(int $personId)
    {
        $attachmentService = new \App\Services\Clinic\ClinicAttachmentService();
        $uploadedMeta = null;
        try {
            $actorId = $this->authorizeClinicPermission('clinic.encounters.addendum');
            $postData = $this->request->getPost();
            $file = $this->request->getFile('attachment');
            if ($file !== null && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                $uploadedMeta = $attachmentService->storeUploadedFile($file, CurrentBranch::id(), $personId);
                $postData += $uploadedMeta;
            }
            $this->historyService->recordLabResult($personId, $postData, $actorId);
            return redirect()->to('/clinic/patients/' . $personId . '#tab-labs')->with('success', 'Laboratory result saved.');
        } catch (\Throwable $e) {
            if ($uploadedMeta !== null) {
                $attachmentService->deleteRelativePath($uploadedMeta['attachment_disk_path'] ?? null);
            }
            return redirect()->to('/clinic/patients/' . $personId . '#tab-labs')->with('error', $e->getMessage());
        }
    }

    public function downloadLabAttachment(int $personId, int $labId)
    {
        $this->authorizeEncounter();
        $sessionUser = session()->get('user') ?? [];
        $selfPersonId = \App\Services\Access\InternRecordGuard::selfPersonId($sessionUser);
        if ($selfPersonId !== null && $selfPersonId === $personId) {
            return \App\Services\AuthenticatedUser::denied(
                $this->request,
                true,
                'Clinic interns cannot access their own clinical attachments.',
                '/clinic'
            );
        }

        $person = $this->personModel->scoped()->find($personId);
        if ($person === null) {
            return $this->response->setStatusCode(404)->setBody('Patient record not found.');
        }

        $lab = (new \App\Models\ClinicLabResultModel())->scoped()
            ->where('person_id', $personId)
            ->find($labId);
        if ($lab === null || empty($lab['attachment_disk_path'])) {
            return $this->response->setStatusCode(404)->setBody('Lab attachment not found.');
        }

        $service = new \App\Services\Clinic\ClinicAttachmentService();
        $fullPath = $service->resolvePath((string) $lab['attachment_disk_path']);
        if ($fullPath === null) {
            return $this->response->setStatusCode(404)->setBody('Lab attachment file unavailable.');
        }

        $mime = (string) ($lab['attachment_mime'] ?? 'application/octet-stream');
        $downloadName = str_replace(['"', "\r", "\n"], ['', '', ''], (string) ($lab['attachment_original_name'] ?? ('lab_' . $labId)));
        $disposition = $this->request->getGet('download') === '1' ? 'attachment' : 'inline';

        try {
            $actorId = $this->authorizeEncounter();
            $actorRole = isset($sessionUser['role']) ? (string) $sessionUser['role'] : null;
            (new \App\Services\Audit\AuditService())->log(
                'clinic.lab_attachment.read',
                'clinic_lab_result',
                (string) $labId,
                'read',
                ['lab_result_id' => $labId, 'person_id' => $personId, 'has_attachment' => true],
                $actorId,
                $actorRole
            );
        } catch (\Throwable $e) {
            \App\Services\Logging\SafeExceptionLogger::log($e, 'clinic.lab_attachment.read_audit', ['lab_result_id' => $labId]);
            return $this->response->setStatusCode(503)->setBody('Audit log failure.');
        }

        return $this->response
            ->setHeader('Content-Type', $mime)
            ->setHeader('Content-Disposition', $disposition . '; filename="' . $downloadName . '"')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('Content-Security-Policy', "default-src 'none'")
            ->setBody((string) file_get_contents($fullPath));
    }

    public function saveEnrollmentClearance(int $personId)
    {
        try {
            $actorId = $this->authorizeClinicPermission('clinic.clearances.write');
            $this->historyService->upsertEnrollmentClearance($personId, $this->request->getPost(), $actorId);
            return redirect()->to('/clinic/patients/' . $personId . '#tab-clearances')->with('success', 'Enrollment health clearance updated.');
        } catch (\Throwable $e) {
            return redirect()->to('/clinic/patients/' . $personId)->with('error', $e->getMessage());
        }
    }

    /**
     * Helper: Start an encounter directly from an active queue ticket.
     */
    public function startForTicket(int $queueEntryId)
    {
        if (!$this->request->is('post')) {
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                return \App\Services\ErrorPageRenderer::htmlResponse(
                    $this->response->setHeader('Allow', 'POST'),
                    405,
                    'Method not allowed.'
                );
            }
            return $this->response->setStatusCode(405)->setHeader('Allow', 'POST')->setBody('Method not allowed.');
        }
        $sessionUser = session()->get('user');
        if (is_array($sessionUser) && ($sessionUser['role'] ?? '') === 'clinic_intern'
            && !InternCapabilities::has($sessionUser, InternCapabilities::CLINIC_ENCOUNTERS_DRAFT)) {
            $message = 'Opening patient charts has not been granted for this intern placement. Ask a Clinic Admin to enable "Open Chart & Record Vitals / Draft Notes" if needed.';
            if ($this->request->isAJAX() || $this->request->getHeaderLine('HX-Request') === 'true') {
                return $this->response->setStatusCode(403)->setJSON(['message' => $message]);
            }
            return redirect()->to('/clinic/queue')->with('error', $message);
        }
        try {
            $userId = $this->authorizeEncounter(create: true);
            $queueModel = new QueueEntryModel();
            $ticket = $queueModel->scoped()->where('unit', 'clinic')->find($queueEntryId);
            if ($ticket === null) {
                return redirect()->to('/clinic/queue')->with('error', 'Queue ticket not found.');
            }

            // The service revalidates the ticket and resolves retries under patient/ticket locks.
            // startEncounterForTicket() additionally requires the ticket to belong to today, so the
            // rule lives in the domain layer rather than only in WebAccessFilter's path regex.
            $encounter = $this->encounterService->startEncounterForTicket(
                (int) $ticket['person_id'],
                $userId,
                $queueEntryId,
                !empty($ticket['appointment_id']) ? (int) $ticket['appointment_id'] : null
            );

            return $this->inventoryFormResponse(true, 'Encounter opened.', '/clinic/encounters/' . $encounter['encounter']['id'], 200, [],
                $this->navigationRefresh('/clinic/encounters/' . $encounter['encounter']['id'], 'clinic.encounters'));
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/queue');
        }
    }

    private function authorizeEncounter(bool $write = false, bool $create = false, bool $seal = false): int
    {
        $permission = $seal ? 'clinic.encounters.seal'
            : ($create ? 'clinic.encounters.create' : ($write ? 'clinic.encounters.write' : 'clinic.encounters.read'));
        return $this->authorizeClinicPermission($permission);
    }

    private function authorizeClinicPermission(string $permission): int
    {
        $actorId = $this->inventoryActorId();
        $db = Database::connect();
        $actor = $db->table('user_accounts')->where('id', $actorId)->where('branch_id', CurrentBranch::id())
            ->where('deleted_at', null)->get()->getRowArray();
        if ($actor === null || $actor['status'] !== 'active') {
            throw new \RuntimeException('Active clinic account required.', 403);
        }
        if ($actor['role'] === 'clinic_intern') {
            $effective = InternCapabilities::effectivePermissionsForUser($db, $actorId, 'clinic_intern', CurrentBranch::id());
            if (!in_array($permission, $effective, true)) {
                throw new \RuntimeException('This clinic capability has not been granted for this intern placement.', 403);
            }
            return $actorId;
        }
        if (!in_array($actor['role'], ['clinic_admin', 'clinic_physician', 'clinic_staff'], true)) {
            throw new \RuntimeException('Clinic workstation role not permitted.', 403);
        }
        $grant = $db->table('role_permissions rp')->join('permissions p', 'p.id=rp.permission_id')
            ->where('rp.role', $actor['role'])->where('p.code', $permission)->countAllResults();
        if (!$grant) {
            throw new \RuntimeException('Missing permission: ' . $permission, 403);
        }
        return $actorId;
    }

    private function inventoryActorId(): int
    {
        $user = session()->get('user');
        $id = is_array($user) ? ($user['id'] ?? null) : null;
        if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]*\z/D', (string) $id)
            || filter_var($id, FILTER_VALIDATE_INT) === false) {
            throw new \RuntimeException('An explicit inventory actor is required.', 403);
        }
        return (int) $id;
    }

    private function inventoryPostString(string $field): string
    {
        $value = $this->request->getPost($field);
        if ($value !== null && !is_string($value)) {
            throw new \InvalidArgumentException('Invalid ' . $field . '.', 422);
        }
        return $value ?? '';
    }

    private function inventoryErrorStatus(\Throwable $e): int
    {
        return in_array($e->getCode(), [403, 404, 409, 422, 503], true) ? $e->getCode()
            : ($e instanceof \InvalidArgumentException ? 422 : 500);
    }

    private function inventoryFailure(\Throwable $e, string $redirect)
    {
        $status = $this->inventoryErrorStatus($e);
        if ($status === 500) {
            log_message('error', 'Clinic inventory request failed: {exception}', ['exception' => $e]);
        }
        return $this->inventoryFormResponse(false, $status === 500 ? 'Clinic request failed.' : $e->getMessage(), $redirect, $status);
    }

    private function encounterRefresh(int $encounterId): ?array
    {
        $url = site_url('/clinic/encounters/' . $encounterId);

        return $this->refreshRegionsOrNavigate(
            'clinic.encounter.' . $encounterId,
            ['dispensed-items', 'dispense-form'],
            $url,
            $url
        );
    }

    private function patientRefresh(int $personId): ?array
    {
        $url = site_url('/clinic/patients/' . $personId);

        return $this->refreshRegionsOrNavigate(
            'clinic.patient.' . $personId,
            ['profile', 'history'],
            $url,
            $url
        );
    }

    private function navigationRefresh(string $url, string $rolloutOwner): ?array
    {
        if (!config(\Config\RefreshRegions::class)->enables($rolloutOwner)) {
            return null;
        }

        return $this->refreshNavigation(site_url($url));
    }

    private function inventoryFormResponse(
        bool $success,
        string $message,
        string $redirect,
        int $status,
        array $data = [],
        ?array $refresh = null
    )
    {
        if ($this->request->isAJAX()) {
            if ($success && $this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') {
                session()->setFlashdata('success', $message);
            }
            $payload = [
                'success' => $success, 'message' => $message, 'redirect' => site_url($redirect),
                'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
            ] + $data;
            if ($success && $refresh !== null) {
                $payload['refresh'] = $refresh;
            }
            return $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store')->setJSON($payload);
        }
        if (!$success && $status === 503) {
            return $this->response->setStatusCode(503)->setHeader('Cache-Control', 'no-store')
                ->setBody(view('inventory/unavailable', [
                    'title' => 'Clinic Inventory', 'pageTitle' => 'Medicine Inventory',
                    'message' => InventoryService::SETUP_PENDING_MESSAGE,
                ]));
        }
        return $success ? redirect()->to($redirect)->with('success', $message)
            : redirect()->to($redirect)->withInput()->with('error', $message);
    }

    /**
     * Helper: Start an encounter directly from the patient chart or directory.
     */
    public function startDirect(int $personId)
    {
        if (!$this->request->is('post')) {
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                return \App\Services\ErrorPageRenderer::htmlResponse(
                    $this->response->setHeader('Allow', 'POST'),
                    405,
                    'Method not allowed.'
                );
            }
            return $this->response->setStatusCode(405)->setHeader('Allow', 'POST')->setBody('Method not allowed.');
        }
        try {
            $userId = $this->authorizeEncounter(create: true);
            $encounter = $this->encounterService->startEncounter($personId, $userId);
            return $this->inventoryFormResponse(true, 'Encounter opened.', '/clinic/encounters/' . $encounter['encounter']['id'], 200, [],
                $this->navigationRefresh('/clinic/encounters/' . $encounter['encounter']['id'], 'clinic.encounters'));
        } catch (\Throwable $e) {
            return $this->inventoryFailure($e, '/clinic/patients/' . $personId);
        }
    }

    /**
     * Clinic Periodic & CHED Spot-Check Summary Report (weekly, monthly, semester, SY, custom <=366d).
     */
    public function summaryReport()
    {
        try {
            $this->authorizeClinicPermission('clinic.reports.export');
            $service = new ClinicSummaryReportService();
            $summary = $service->buildSummary($this->request->getGet());
            $viewData = [
                'title'     => 'Clinic Periodic & CHED Summary Report',
                'pageTitle' => 'Clinic Periodic & CHED Report',
                'summary'   => $summary,
                'presets'   => ClinicSummaryReportService::PRESETS,
                'breadcrumbs' => [
                    ['label' => 'Clinic', 'url' => site_url('/clinic')],
                    ['label' => 'Periodic & CHED Reports', 'url' => ''],
                ],
            ];
            if ($this->request->getGet('fragment') === '1') {
                return $this->response->setContentType('text/html')->setBody(view('clinic/reports/_body', $viewData));
            }
            return view('clinic/reports/summary', $viewData);
        } catch (\Throwable $e) {
            $status = in_array($e->getCode(), [403, 422], true) || $e instanceof \InvalidArgumentException ? ($e->getCode() ?: 422) : 500;
            $message = $status === 500 ? 'Unable to load Clinic summary report.' : $e->getMessage();
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                return \App\Services\ErrorPageRenderer::htmlResponse($this->response, $status, $message);
            }
            return $this->response->setStatusCode($status)->setBody(esc($message));
        }
    }

    public function summaryReportPdf()
    {
        $isPostOrAjax = strtolower($this->request->getMethod()) === 'post' || $this->request->isAJAX();
        try {
            $this->authorizeClinicPermission('clinic.reports.export');
            $input = strtolower($this->request->getMethod()) === 'post'
                ? (array) $this->request->getPost()
                : (array) $this->request->getGet();
            $compiled = (new \App\Services\Clinic\ClinicCertificateService())->compileSummaryReportPdf($input);
            $this->response->setHeader('X-Content-Type-Options', 'nosniff');
            return ExportPdf::response($this->response, $compiled['pdf'], $compiled['filename']);
        } catch (\Throwable $e) {
            $code = (int) $e->getCode();
            $status = in_array($code, [401, 403, 422], true) ? $code
                : ($e instanceof \InvalidArgumentException ? 422 : 503);
            $message = $status === 503 ? 'Export unavailable. No download was produced.' : $e->getMessage();
            if ($isPostOrAjax) {
                return \App\Services\Http\ProblemDetailsResponder::respond(
                    $this->response,
                    $status,
                    \App\Services\Http\ProblemDetailsResponder::codeFor($status),
                    \App\Services\Http\ProblemDetailsResponder::titleFor($status),
                    $message
                );
            }
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                return \App\Services\ErrorPageRenderer::htmlResponse($this->response, $status, $message);
            }
            return $this->response->setStatusCode($status)->setBody(esc($message));
        }
    }

    public function encounterCertificate(int $id)
    {
        $certService = new \App\Services\Clinic\ClinicCertificateService();
        try {
            $this->authorizeEncounter();
            $user = session()->get('user') ?? [];
            $signer = (string) ($user['name'] ?? $user['username'] ?? 'University Clinic');
            if ($this->request->getGet('format') === 'print') {
                $data = $certService->buildEncounterCertificateData($this->encounterService, $id, $signer);
                return $this->response
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->setBody(view('clinic/certificates/print', $data + [
                        'fallbackFromPdf' => $this->request->getGet('fallback') === '1',
                        'backUrl'         => site_url('/clinic/encounters/' . $id),
                    ]));
            }
            $compiled = $certService->compileEncounterCertificate($this->encounterService, $id, $signer);
            return ExportPdf::response($this->response, $compiled['pdf'], $compiled['filename']);
        } catch (\Throwable $e) {
            $status = in_array($e->getCode(), [403, 404, 409, 422], true) ? $e->getCode() : 503;
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                $options = $status === 503 ? [
                    'heading'        => 'PDF certificate temporarily unavailable',
                    'primaryHref'    => site_url('/clinic/encounters/' . $id . '/certificate?format=print&fallback=1'),
                    'primaryLabel'   => 'Open Print-Friendly Certificate',
                    'secondaryHref'  => site_url('/clinic/encounters/' . $id),
                    'secondaryLabel' => 'Back to Encounter',
                ] : [
                    'primaryHref'    => site_url('/clinic/encounters/' . $id),
                    'primaryLabel'   => 'Back to Encounter',
                ];
                return \App\Services\ErrorPageRenderer::htmlResponse($this->response, $status, $e->getMessage(), $options);
            }
            return $this->response->setStatusCode($status)->setBody(esc($e->getMessage()));
        }
    }

    public function clearanceCertificate(int $clearanceId)
    {
        $certService = new \App\Services\Clinic\ClinicCertificateService(personModel: $this->personModel);
        try {
            $this->authorizeClinicPermission('clinic.clearances.read');
            $user = session()->get('user') ?? [];
            $signer = (string) ($user['name'] ?? $user['username'] ?? 'University Clinic');
            if ($this->request->getGet('format') === 'print') {
                $data = $certService->buildClearanceCertificateData($clearanceId, $signer);
                return $this->response
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->setBody(view('clinic/certificates/print', $data + [
                        'fallbackFromPdf' => $this->request->getGet('fallback') === '1',
                        'backUrl'         => site_url('/clinic/patients/' . (int) ($data['person']['id'] ?? 0)),
                    ]));
            }
            $compiled = $certService->compileClearanceCertificate($clearanceId, $signer);
            return ExportPdf::response($this->response, $compiled['pdf'], $compiled['filename']);
        } catch (\Throwable $e) {
            $status = in_array($e->getCode(), [403, 404, 409, 422], true) ? $e->getCode() : 503;
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                $options = $status === 503 ? [
                    'heading'        => 'PDF clearance temporarily unavailable',
                    'primaryHref'    => site_url('/clinic/clearances/' . $clearanceId . '/certificate?format=print&fallback=1'),
                    'primaryLabel'   => 'Open Print-Friendly Clearance',
                    'secondaryHref'  => site_url('/clinic/patients'),
                    'secondaryLabel' => 'Back to Patients',
                ] : [];
                return \App\Services\ErrorPageRenderer::htmlResponse($this->response, $status, $e->getMessage(), $options);
            }
            return $this->response->setStatusCode($status)->setBody(esc($e->getMessage()));
        }
    }

    /**
     * Record a Clinic mutation into the tamper-evident SHA-256 audit ledger.
     *
     * @param array<string, mixed> $payload
     */
    private function logClinicAudit(string $eventType, string $entityType, int $entityId, string $action, array $payload, int $actorId): void
    {
        try {
            $role = (string) ((session()->get('user')['role'] ?? null) ?? 'clinic_staff');
            (new \App\Services\Audit\AuditService())->log(
                $eventType,
                $entityType,
                (string) $entityId,
                $action,
                $payload,
                $actorId,
                $role
            );
        } catch (\Throwable $e) {
            \App\Services\Logging\SafeExceptionLogger::log($e, 'clinic.audit.log', [
                'event_type' => $eventType,
                'entity_id'  => $entityId,
            ], 'warning');
            throw new \RuntimeException('Audit log failure.', 503, $e);
        }
    }
}
