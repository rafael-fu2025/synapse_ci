<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\CounsellingCaseModel;
use App\Models\CounsellingSessionModel;
use App\Models\GuidanceEpisodeModel;
use App\Models\UserModel;
use App\Services\Access\InternRecordGuard;
use App\Services\DashboardAccess;
use App\Services\DashboardCache;
use App\Services\Guidance\GuidanceCaseService;
use App\Services\Guidance\GuidanceClinicalFormService;
use App\Services\Guidance\GuidancePractitionerService;
use App\Services\Guidance\GuidanceSafetyService;
use App\Services\Guidance\GuidanceTransferService;
use App\Services\Scheduling\SchedulingClock;

final class GuidanceController extends BaseController
{
    private ?GuidanceCaseService $caseService = null;
    private CounsellingCaseModel $caseModel;
    private CounsellingSessionModel $sessionModel;
    private ?\Closure $actorResolver = null;

    public function __construct()
    {
        $this->caseModel = new CounsellingCaseModel();
        $this->sessionModel = new CounsellingSessionModel();
    }

    private function caseService(): GuidanceCaseService
    {
        return $this->caseService ??= new GuidanceCaseService();
    }

    /**
     * Guidance Workstation Main Dashboard.
     */
    public function dashboard()
    {
        $user = (new \App\Services\AuthenticatedUser())->current();
        if ($user === null) {
            return \App\Services\AuthenticatedUser::denied($this->request, false, 'Please sign in to continue.', '/auth/login');
        }
        $tenantId = (int) $user['branch_id'];
        $actorId = (int) ($user['id'] ?? 0);
        $isSuper = ($user['role'] ?? '') === 'superadmin';
        $perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
        $hasOversight = $isSuper || in_array('guidance.cases.read_any', $perms, true);
        $canReadCases = $isSuper || in_array('guidance.cases.read', $perms, true);
        $canReadQueue = $isSuper || in_array('guidance.queue.read', $perms, true);
        $canReadReferrals = $isSuper || in_array('referrals.read', $perms, true);
        $canReadIntakes = $isSuper || in_array('guidance.intake.process', $perms, true) || $canReadCases;
        $canReadSchedule = $isSuper || in_array('guidance.schedule.read', $perms, true) || $canReadCases;
        $permMask = ($canReadCases ? '1' : '0')
            . ($canReadQueue ? '1' : '0')
            . ($canReadReferrals ? '1' : '0')
            . ($canReadIntakes ? '1' : '0')
            . ($canReadSchedule ? '1' : '0');
        $internSelfId = InternRecordGuard::selfPersonId($user);
        $internTag = $internSelfId !== null ? '.i' . $internSelfId : '';

        $rangeKey = (string) ($this->request->getGet('range') ?? '7d');
        if (!in_array($rangeKey, ['7d', '30d', 'sy'], true)) {
            $rangeKey = '7d';
        }

        $db = \Config\Database::connect();
        $today = SchedulingClock::today();

        // Case counts are scoped to the counsellor unless the actor holds oversight,
        // so the cache key must carry that discriminator plus widget permissions & intern self scope.
        $scope = 'guidance.dashboard.' . ($hasOversight ? '0' : (string) $actorId)
            . '.p' . $permMask . $internTag
            . ($rangeKey === '7d' ? '' : '.' . $rangeKey);

        $controller = $this;
        $metrics = DashboardCache::remember($scope, DashboardCache::TTL, static function () use (
            $controller, $db, $tenantId, $actorId, $hasOversight, $today, $rangeKey,
            $user, $canReadCases, $canReadQueue, $canReadReferrals, $canReadIntakes, $canReadSchedule
        ): array {
            $excludeSelf = static function (\CodeIgniter\Database\BaseBuilder $builder, string $col) use ($user): \CodeIgniter\Database\BaseBuilder {
                InternRecordGuard::excludeSelf($builder, $user, $col);
                return $builder;
            };

            $cases = $canReadCases ? $controller->scopedCasesBuilder($db, $tenantId, $actorId, $hasOversight) : null;
            $sessions = $cases !== null ? $controller->scopedSessionsBuilder($cases, $tenantId) : null;

            // 1. Case counts
            $activeCases = $cases !== null ? (clone $cases)->whereIn('counselling_cases.status', ['open', 'active', 'monitoring'])->countAllResults() : 0;
            $closedCases = $cases !== null ? (clone $cases)->where('counselling_cases.status', 'closed')->countAllResults() : 0;

            // 2. Queue today
            $queueWaiting = $canReadQueue ? $excludeSelf($db->table('queue_entries'), 'person_id')
                ->where('branch_id', $tenantId)->where('unit', 'guidance')->where('queue_date', $today)
                ->where('status', 'waiting')->countAllResults() : 0;
            $queueCalled = $canReadQueue ? $excludeSelf($db->table('queue_entries'), 'person_id')
                ->where('branch_id', $tenantId)->where('unit', 'guidance')->where('queue_date', $today)
                ->where('status', 'called')->countAllResults() : 0;

            // 3. Pending incoming referrals to guidance
            $pendingReferrals = $canReadReferrals ? $excludeSelf($db->table('referrals'), 'patient_person_id')
                ->where('branch_id', $tenantId)->where('target_module', 'guidance')
                ->where('referral_scope', 'cross_unit')
                ->whereIn('status', ['submitted', 'acknowledged'])->countAllResults() : 0;

            // 4. Sessions (completed + in-progress)
            $completedSessions = $sessions !== null ? (clone $sessions)->where('patient_charts.status', 'completed')->countAllResults() : 0;
            $inProgressSessions = $sessions !== null ? (clone $sessions)->where('patient_charts.status', 'in_progress')->countAllResults() : 0;

            // 5. Category breakdown
            $categoryCounts = array_fill_keys(['academic', 'personal', 'career', 'crisis', 'behavioral', 'family'], 0);
            if ($cases !== null) {
                foreach ((clone $cases)->select('counselling_cases.category, COUNT(*) AS total')
                    ->groupBy('counselling_cases.category')->get()->getResultArray() as $categoryRow) {
                    if (isset($categoryCounts[$categoryRow['category']])) {
                        $categoryCounts[$categoryRow['category']] = (int) $categoryRow['total'];
                    }
                }
            }

            // 6. Recent cases
            $recentCases = $cases !== null
                ? (clone $cases)
                    ->join('user_accounts', 'user_accounts.id = counselling_cases.counsellor_user_id AND user_accounts.branch_id = counselling_cases.branch_id')
                    ->select('counselling_cases.id, counselling_cases.person_id, counselling_cases.case_number, counselling_cases.category, counselling_cases.status, counselling_cases.opened_at')
                    ->select('university_users.first_name, university_users.last_name, university_users.mis_id, user_accounts.username as counsellor_name')
                    ->orderBy('counselling_cases.opened_at', 'DESC')->limit(6)->get()->getResultArray()
                : [];

            // 8. Session activity trajectory (7d default preserved; supports 30d & sy)
            $trajectory = $sessions !== null
                ? $controller->sessionTrajectory($sessions, $rangeKey)
                : ['schoolYear' => '', 'days' => [], 'series' => []];

            // 7. Operational queue / intake / cosign / appointment enrichments (defensive against partial test schemas)
            $pendingIntakes = 0;
            if ($canReadIntakes && \App\Services\Database\SchemaCapabilities::tableExists($db, 'referrals')) {
                try {
                    $intakeBuilder = $db->table('referrals')
                        ->where('branch_id', $tenantId)
                        ->where('referral_scope', 'guidance_intake')
                        ->whereIn('status', ['submitted', 'received', 'triaged']);
                    InternRecordGuard::excludeSelf($intakeBuilder, $user, 'patient_person_id');
                    $pendingIntakes = (int) $intakeBuilder->countAllResults();
                } catch (\Throwable $error) {
                    // A query fault must not be indistinguishable from "no pending intakes" (CWE-390).
                    \App\Services\Logging\SafeExceptionLogger::log($error, 'guidance.dashboard.pending_intakes', [
                        'branch_id' => $tenantId,
                    ], 'warning');
                    $pendingIntakes = 0;
                }
            }

            $pendingCosigns = 0;
            if ($canReadCases && \App\Services\Database\SchemaCapabilities::tableExists($db, 'guidance_form_instances')) {
                try {
                    $cosignQuery = $db->table('guidance_form_instances')
                        ->where('branch_id', $tenantId)
                        ->where('status', 'pending_cosign');
                    if (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'deleted_at', 'guidance_form_instances')) {
                        $cosignQuery->where('deleted_at', null);
                    }
                    InternRecordGuard::excludeSelf($cosignQuery, $user, 'person_id');
                    if (!$hasOversight) {
                        $cosignQuery->where('assigned_supervisor_user_id', $actorId);
                    }
                    $pendingCosigns = (int) $cosignQuery->countAllResults();
                } catch (\Throwable $error) {
                    \App\Services\Logging\SafeExceptionLogger::log($error, 'guidance.dashboard.pending_cosigns', [
                        'branch_id' => $tenantId,
                    ], 'warning');
                    $pendingCosigns = 0;
                }
            }

            $appointmentsToday = 0;
            $pendingAppointmentsCount = 0;
            $todaySchedule = [];
            if ($canReadSchedule && \App\Services\Database\SchemaCapabilities::tableExists($db, 'appointments')) {
                try {
                    $apptCountQuery = $db->table('appointments a')
                        ->where('a.branch_id', $tenantId)->where('a.deleted_at', null)
                        ->where('a.unit', 'guidance')->where('a.local_date', $today);
                    $pendingApptQuery = $db->table('appointments a')
                        ->where('a.branch_id', $tenantId)->where('a.deleted_at', null)
                        ->where('a.unit', 'guidance')->where('a.status', 'requested');
                    $schedQuery = $db->table('appointments a')
                        ->join('university_users p', 'p.id = a.person_id AND p.branch_id = a.branch_id AND p.deleted_at IS NULL')
                        ->where('a.branch_id', $tenantId)->where('a.deleted_at', null)
                        ->where('a.unit', 'guidance')->where('a.local_date', $today)
                        ->whereNotIn('a.status', ['cancelled', 'no_show']);
                    InternRecordGuard::excludeSelf($apptCountQuery, $user, 'a.person_id');
                    InternRecordGuard::excludeSelf($pendingApptQuery, $user, 'a.person_id');
                    InternRecordGuard::excludeSelf($schedQuery, $user, 'a.person_id');
                    if (!$hasOversight) {
                        $apptCountQuery->where('a.provider_user_id', $actorId);
                        $pendingApptQuery->where('a.provider_user_id', $actorId);
                        $schedQuery->where('a.provider_user_id', $actorId);
                    }
                    $appointmentsToday = (int) $apptCountQuery->countAllResults();
                    $pendingAppointmentsCount = (int) $pendingApptQuery->countAllResults();
                    $todaySchedule = $schedQuery
                        ->select('a.id, a.starts_at, a.ends_at, a.status, a.type, a.reason, p.first_name, p.last_name, p.mis_id')
                        ->orderBy('a.starts_at', 'ASC')->limit(5)->get()->getResultArray();
                } catch (\Throwable $error) {
                    \App\Services\Logging\SafeExceptionLogger::log($error, 'guidance.dashboard.appointments_today', [
                        'branch_id' => $tenantId,
                    ], 'warning');
                    $appointmentsToday = 0;
                    $pendingAppointmentsCount = 0;
                    $todaySchedule = [];
                }
            }

            $activeQueuePreview = [];
            if ($canReadQueue && \App\Services\Database\SchemaCapabilities::fieldExists($db, 'ticket_code', 'queue_entries') && \App\Services\Database\SchemaCapabilities::fieldExists($db, 'person_id', 'queue_entries')) {
                try {
                    $qPreview = $db->table('queue_entries qe')
                        ->join('university_users p', 'p.id = qe.person_id AND p.branch_id = qe.branch_id AND p.deleted_at IS NULL')
                        ->where('qe.branch_id', $tenantId)->where('qe.unit', 'guidance')->where('qe.queue_date', $today)
                        ->whereIn('qe.status', ['in_consultation', 'called', 'waiting']);
                    InternRecordGuard::excludeSelf($qPreview, $user, 'qe.person_id');

                    $selectCols = 'qe.id, qe.ticket_code, qe.status, qe.priority, qe.called_at, qe.started_at, p.first_name, p.last_name, p.mis_id';
                    if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'university_users')) {
                        $qPreview->join('university_users sp', 'sp.id = p.id AND sp.branch_id = p.branch_id', 'left');
                        $selectCols .= ', sp.program, sp.year_level';
                    }
                    if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'university_users')) {
                        $qPreview->join('university_users ep', 'ep.id = p.id AND ep.branch_id = p.branch_id', 'left');
                        $selectCols .= ', ep.department AS employee_dept';
                    }
                    if (!$hasOversight) {
                        $qPreview->where(
                            'EXISTS (SELECT 1 FROM ' . $db->prefixTable('counselling_cases') . ' cc WHERE cc.person_id = qe.person_id AND cc.branch_id = qe.branch_id AND cc.counsellor_user_id = ' . $actorId . ' AND cc.deleted_at IS NULL)',
                            null,
                            false
                        );
                    }
                    $activeQueuePreview = $qPreview
                        ->select($selectCols)
                        ->orderBy("CASE qe.status WHEN 'in_consultation' THEN 1 WHEN 'called' THEN 2 ELSE 3 END", 'ASC', false)
                        ->orderBy("CASE qe.priority WHEN 'emergency' THEN 1 WHEN 'urgent' THEN 2 ELSE 3 END", 'ASC', false)
                        ->orderBy('qe.ticket_no', 'ASC')
                        ->limit(4)->get()->getResultArray();
                } catch (\Throwable $error) {
                    \App\Services\Logging\SafeExceptionLogger::log($error, 'guidance.dashboard.queue_preview', [
                        'branch_id' => $tenantId,
                    ], 'warning');
                    $activeQueuePreview = [];
                }
            }

            return [
                'activeCases'              => $activeCases,
                'closedCases'              => $closedCases,
                'queueToday'               => $queueWaiting + $queueCalled,
                'queueWaiting'             => $queueWaiting,
                'queueCalled'              => $queueCalled,
                'pendingReferrals'         => $pendingReferrals,
                'completedSessions'        => $completedSessions,
                'inProgressSessions'       => $inProgressSessions,
                'pendingIntakes'           => $pendingIntakes,
                'pendingCosigns'           => $pendingCosigns,
                'appointmentsToday'        => $appointmentsToday,
                'pendingAppointmentsCount' => $pendingAppointmentsCount,
                'todaySchedule'            => $todaySchedule,
                'activeQueuePreview'       => $activeQueuePreview,
                'schoolYear'               => $trajectory['schoolYear'],
                'categoryCounts'           => $categoryCounts,
                'recentCases'              => $recentCases,
                'chartDays'                => $trajectory['days'],
                'chartSeries'              => $trajectory['series'],
            ];
        });

        return view('guidance/dashboard', $metrics + [
            'title'           => 'Guidance Dashboard',
            'pageTitle'       => 'Guidance Workstation Dashboard',
            'user'            => $user,
            'rangeKey'        => $rangeKey,
            'dashboardAccess' => [
                'cases'     => $canReadCases,
                'queue'     => $canReadQueue,
                'referrals' => $canReadReferrals,
                'intakes'   => $canReadIntakes,
                'schedule'  => $canReadSchedule,
            ],
            'breadcrumbs'     => [
                ['label' => 'Guidance', 'url' => site_url('/guidance')],
                ['label' => 'Dashboard', 'url' => ''],
            ],
        ]);
    }

    /**
     * Lightweight JSON feed for in-place guidance dashboard session velocity switching (7d / 30d / sy).
     */
    public function sessionSeries(): \CodeIgniter\HTTP\ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');

        $user = (new \App\Services\AuthenticatedUser())->current();
        if ($user === null) {
            return $this->response->setStatusCode(401)->setJSON([
                'message' => 'Please sign in to continue.',
            ]);
        }

        $rangeKey = (string) ($this->request->getGet('range') ?? '7d');
        if (!in_array($rangeKey, ['7d', '30d', 'sy'], true)) {
            $rangeKey = '7d';
        }

        try {
            $tenantId = (int) $user['branch_id'];
            $actorId = (int) ($user['id'] ?? 0);
            $hasOversight = ($user['role'] ?? '') === 'superadmin'
                || in_array('guidance.cases.read_any', $user['permissions'] ?? [], true);

            $db = \Config\Database::connect();
            $cacheKey = 'guidance.dashboard.series.' . ($hasOversight ? '0' : (string) $actorId) . '.' . $rangeKey;
            $controller = $this;

            $payload = DashboardCache::remember($cacheKey, DashboardCache::TTL, static function () use ($controller, $db, $tenantId, $actorId, $hasOversight, $rangeKey): array {
                $cases = $controller->scopedCasesBuilder($db, $tenantId, $actorId, $hasOversight);
                $sessions = $controller->scopedSessionsBuilder($cases, $tenantId);
                return $controller->sessionTrajectory($sessions, $rangeKey);
            });

            return $this->response->setJSON($payload);
        } catch (\Throwable $error) {
            // The 503 is the correct client response, but the underlying fault must stay diagnosable.
            \App\Services\Logging\SafeExceptionLogger::log($error, 'guidance.dashboard.session_trajectory');
            return $this->response->setStatusCode(503)->setJSON([
                'message' => 'Unable to load session trajectory right now.',
            ]);
        }
    }

    private function scopedCasesBuilder(\CodeIgniter\Database\BaseConnection $db, int $tenantId, int $actorId, bool $hasOversight)
    {
        $cases = $db->table('counselling_cases')
            ->join('university_users', 'university_users.id = counselling_cases.person_id AND university_users.branch_id = counselling_cases.branch_id')
            ->where('counselling_cases.branch_id', $tenantId)
            ->where('counselling_cases.deleted_at', null)
            ->where('university_users.deleted_at', null);

        if (!$hasOversight) {
            $userRow = $db->table('user_accounts')->select('role, person_id')->where('id', $actorId)->where('branch_id', $tenantId)->get()->getRowArray();
            if (($userRow['role'] ?? '') === 'guidance_intern') {
                if (!empty($userRow['person_id'])) {
                    $cases->where('counselling_cases.person_id !=', (int) $userRow['person_id']);
                }
                $placement = (new \App\Services\StudentInternService($db))->activePlacementForUser($actorId, $tenantId);
                $supId = (int) ($placement['supervisor_user_id'] ?? 0);
                if ($supId > 0) {
                    $cases->whereIn('counselling_cases.counsellor_user_id', [$actorId, $supId]);
                } else {
                    $cases->where('counselling_cases.counsellor_user_id', $actorId);
                }
            } else {
                $cases->where('counselling_cases.counsellor_user_id', $actorId);
            }
        }

        return $cases;
    }

    private function scopedSessionsBuilder($casesBuilder, int $tenantId)
    {
        return (clone $casesBuilder)
            ->join('patient_charts', 'patient_charts.case_id = counselling_cases.id AND patient_charts.branch_id = counselling_cases.branch_id')
            ->where('patient_charts.deleted_at', null);
    }

    /** @return array<string, mixed> */
    private function sessionTrajectory($sessionsBuilder, string $rangeKey): array
    {
        $schoolYear = \App\Services\Clinic\PatientHistoryService::currentSchoolYear();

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
            foreach ((clone $sessionsBuilder)
                ->where('patient_charts.started_at >=', $ranges[array_key_first($ranges)][0])
                ->where('patient_charts.started_at <', $ranges[array_key_last($ranges)][1])
                ->select('patient_charts.started_at')->get()->getResultArray() as $sessionRow) {
                $bucket = SchedulingClock::businessDayIndex((string) $sessionRow['started_at'], $ranges);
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
            '30d' => '30-day session & engagement trajectory · Manila business days',
            'sy' => ($schoolYear !== '' ? 'SY ' . $schoolYear : 'School Year') . ' monthly guidance engagements',
            default => '7-day session & engagement trajectory · Manila business days',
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
    }

    /**
     * Cases list view.
     */
    public function cases()
    {
        $status = (string) $this->request->getGet('status');
        $category = (string) $this->request->getGet('category');
        $rawSearch = $this->request->getGet('q');
        $search = is_string($rawSearch) ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawSearch) ?? ''), 0, 120) : '';

        $actor = \App\Services\EngagementAccess::actor('guidance.cases.read', 'guidance');
        $db = \Config\Database::connect();
        $actorId = (int) ($actor['id'] ?? 0);
        $tenantId = (int) ($actor['branch_id'] ?? \App\Services\CurrentBranch::id());
        $practitionerDirectory = [];
        try {
            $practitionerDirectory = (new GuidancePractitionerService(db: $db))->getPractitionerDirectory($tenantId);
        } catch (\Throwable $error) {
            \App\Services\Logging\SafeExceptionLogger::log($error, 'guidance.cases.practitioner_directory', [
                'branch_id' => $tenantId,
            ], 'warning');
            $practitionerDirectory = [];
        }

        if (($actor['role'] ?? '') !== 'superadmin' && !in_array('guidance.cases.read_any', $actor['permissions'] ?? [], true)) {
            $consultCaseIds = [];
            if (\App\Services\Database\SchemaCapabilities::tableExists($db, 'guidance_case_transfers')) {
                $consultCaseIds = array_column(
                    $db->table('guidance_case_transfers')
                        ->select('case_id')
                        ->where('branch_id', $tenantId)
                        ->where('to_counsellor_user_id', $actorId)
                        ->where('transfer_type', 'consultation')
                        ->where('status', 'accepted')
                        ->get()->getResultArray(),
                    'case_id'
                );
            } elseif (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'transfer_type', 'guidance_case_assignments')) {
                $consultCaseIds = array_column(
                    $db->table('guidance_case_assignments')
                        ->select('case_id')
                        ->where('branch_id', $tenantId)
                        ->where('counsellor_user_id', $actorId)
                        ->where('transfer_type', 'consultation')
                        ->where('status', 'active')
                        ->get()->getResultArray(),
                    'case_id'
                );
            }

            if (($actor['role'] ?? '') === 'guidance_intern') {
                if (!empty($actor['person_id'])) {
                    $this->caseModel->where('counselling_cases.person_id !=', (int) $actor['person_id']);
                }
                $placement = (new \App\Services\StudentInternService($db))->activePlacementForUser($actorId, $tenantId);
                $supervisorId = (int) ($placement['supervisor_user_id'] ?? 0);
                $this->caseModel->groupStart()
                    ->where('counselling_cases.counsellor_user_id', $actorId);
                if ($supervisorId > 0) {
                    $this->caseModel->orWhere('counselling_cases.counsellor_user_id', $supervisorId);
                }
                if ($consultCaseIds !== []) {
                    $this->caseModel->orWhereIn('counselling_cases.id', array_map('intval', $consultCaseIds));
                }
                $this->caseModel->groupEnd();
            } else {
                $this->caseModel->groupStart()
                    ->where('counselling_cases.counsellor_user_id', $actorId);
                if ($consultCaseIds !== []) {
                    $this->caseModel->orWhereIn('counselling_cases.id', array_map('intval', $consultCaseIds));
                }
                $this->caseModel->groupEnd();
            }
        }
        $canViewArchived = ($actor['role'] ?? '') === 'superadmin'
            || in_array('archive.read', $actor['permissions'] ?? [], true)
            || in_array('archive.manage', $actor['permissions'] ?? [], true);
        if ($status === 'archived' && !$canViewArchived) {
            $status = '';
        }
        $canArchive = ($actor['role'] ?? '') === 'superadmin'
            || in_array('archive.manage', $actor['permissions'] ?? [], true);

        $actorRole = (string) ($actor['role'] ?? '');
        $actorPerms = is_array($actor['permissions'] ?? null) ? $actor['permissions'] : [];
        $canCoSign = in_array($actorRole, ['superadmin', 'guidance_admin', 'guidance_supervisor'], true)
            && ($actorRole === 'superadmin' || in_array('guidance.clinical.cosign', $actorPerms, true));
        $pendingCosigns = 0;
        if ($canCoSign && \App\Services\Database\SchemaCapabilities::tableExists($db, 'guidance_form_instances')) {
            $hasOversight = $actorRole === 'superadmin' || in_array('guidance.cases.read_any', $actorPerms, true);
            $cosignQuery = $db->table('guidance_form_instances')
                ->where('branch_id', $tenantId)
                ->where('status', 'pending_cosign');
            if (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'deleted_at', 'guidance_form_instances')) {
                $cosignQuery->where('deleted_at', null);
            }
            InternRecordGuard::excludeSelf($cosignQuery, $actor, 'person_id');
            if (!$hasOversight) {
                $cosignQuery->where('assigned_supervisor_user_id', $actorId);
            }
            $pendingCosigns = (int) $cosignQuery->countAllResults();
        }

        $page = filter_var($this->request->getGet('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        $cases = $this->caseModel->getListWithPatients($status, $category, 25, $page, $search);
        $incomingTransfers = (new GuidanceTransferService(db: $db))->getIncomingPendingTransfers($actorId, $tenantId);

        return view('guidance/cases/index', [
            'title'                 => 'Counseling Cases',
            'pageTitle'             => 'Counseling Cases',
            'cases'                 => $cases,
            'incomingTransfers'     => $incomingTransfers,
            'actor'                 => $actor,
            'practitionerDirectory' => $practitionerDirectory,
            'pager'                 => $this->caseModel->pager,
            'status'                => $status,
            'category'              => $category,
            'search'                => $search,
            'canArchive'            => $canArchive,
            'canViewArchived'       => $canViewArchived,
            'canCoSign'             => $canCoSign,
            'pendingCosigns'        => $pendingCosigns,
            'breadcrumbs'           => [
                ['label' => 'Guidance', 'url' => site_url('/guidance/cases')],
                ['label' => 'Cases', 'url' => ''],
            ],
        ]);
    }

    /**
     * Reversibly archive a closed counseling case.
     */
    public function archiveCase(int $caseId)
    {
        $reason = trim((string) ($this->request->getPost('reason') ?? ''));
        if ($reason === '') {
            $reason = 'Archived from guidance cases register';
        }

        return $this->mutate(function () use ($caseId, $reason): array {
            (new \App\Services\Archive\ArchiveService())->archive('counselling_case', $caseId, $reason);

            return [
                '/guidance/cases',
                'Counseling case archived reversibly.',
                $this->navigationRefresh('/guidance/cases', 'guidance.cases'),
            ];
        }, '/guidance/cases', 'archive.manage');
    }

    /**
     * Restore a previously archived counseling case.
     */
    public function restoreCase(int $caseId)
    {
        $reason = trim((string) ($this->request->getPost('reason') ?? ''));
        if ($reason === '') {
            $reason = 'Restored from guidance cases archive';
        }

        return $this->mutate(function () use ($caseId, $reason): array {
            (new \App\Services\Archive\ArchiveService())->restore('counselling_case', $caseId, $reason);

            return [
                '/guidance/cases?status=archived',
                'Counseling case restored from archive.',
                $this->navigationRefresh('/guidance/cases?status=archived', 'guidance.cases'),
            ];
        }, '/guidance/cases?status=archived', 'archive.manage');
    }

    /**
     * Case Workspace view.
     */
    public function caseView(int $id)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $actor = $this->freshActor('guidance.cases.read');
            $formsPage = \App\Libraries\TablePage::forList($this->request->getGet(), 'forms_page');
            $requestedTab = $this->request->getGet('tab');
            $caseTab = is_string($requestedTab) && in_array($requestedTab, ['session', 'timeline', 'clinical-forms', 'transfers', 'status'], true)
                ? $requestedTab : null;
            $package = $this->caseService()->getCaseDetails($id);
            $tenantId = (int) $package['case']['branch_id'];

            // Find if there is an in_progress active session
            $activeSession = $this->sessionModel->scoped()
                ->where('case_id', $id)
                ->where('status', 'in_progress')
                ->orderBy('id', 'DESC')
                ->first();

            $decryptedNote = null;
            $activeSessionNotes = [];
            if ($activeSession !== null) {
                $decryptedNote = $this->caseService()->getDecryptedSessionNote((int) $activeSession['id']);
                $activeSessionNotes = $decryptedNote !== null
                    ? $this->caseService()->getDecryptedSessionNoteHistory((int) $activeSession['id'], false)
                    : [];
            }
            $clinicReferralReasons = (new \App\Services\Referrals\ReferralService())->reasonOptions('clinic');

            // Outcome plaintext is fetched only through its fresh, audited read path.
            $outcomes = $this->caseService()->getDecryptedCaseOutcomes($id);
            $assembled = (new \App\Services\Guidance\GuidanceCaseViewAssembler())->assemble(
                $id,
                $tenantId,
                $package['case'],
                $actor,
                $formsPage
            );

            return view('guidance/cases/view', [
                'title'                 => 'Case: ' . $package['case']['case_number'],
                'pageTitle'             => $package['case']['title'],
                'case'                  => $package['case'],
                'package'               => $package,
                'actor'                 => $actor,
                'activeSession'         => $activeSession,
                'decryptedNote'         => $decryptedNote,
                'activeSessionNotes'    => $activeSessionNotes,
                'clinicReferralReasons' => $clinicReferralReasons,
                'noteReadAudited'       => $decryptedNote !== null,
                'outcomes'              => $outcomes,
                'caseTab'               => $caseTab,
                'oversightMode'         => $package['oversight_mode'],
                'breadcrumbs'           => [
                    ['label' => 'Guidance', 'url' => site_url('/guidance/cases')],
                    ['label' => $package['case']['case_number'], 'url' => ''],
                ],
            ] + $assembled);
        } catch (\Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'caseView', $id);
            return $this->response->setStatusCode($status)->setHeader('Cache-Control', 'private, no-store')
                ->setContentType('text/html')->setBody('<div class="alert alert-danger">' . esc($message) . '</div>');
        }
    }

    /** Case access filters protect the subject's private photo just like the workspace. */
    public function casePhoto(int $id)
    {
        $package = $this->caseService()->getCaseDetails($id);
        $patient = $package['patient'];
        $photos = \Config\Services::profilePhoto();
        $path = $photos->path((int) $package['case']['branch_id'], (int) $patient['id']);
        $bytes = is_file($path) ? @file_get_contents($path) : false;
        $type = 'image/webp';
        if ($bytes === false) {
            $bytes = \App\Services\ProfileAvatar::svg($patient);
            $type = 'image/svg+xml';
        }
        return $this->response->setHeader('Content-Type', $type)
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cross-Origin-Resource-Policy', 'same-origin')->setBody($bytes);
    }

    /**
     * Create case form.
     */
    public function newCase()
    {
        return view('guidance/cases/create', [
            'title'         => 'Open Counseling Case',
            'pageTitle'     => 'New Counseling Case',
            'cancelUrl'     => site_url('/guidance/cases'),
            'formModalPage' => true,
            'breadcrumbs'   => [
                ['label' => 'Guidance', 'url' => site_url('/guidance/cases')],
                ['label' => 'New Case', 'url' => ''],
            ],
        ]);
    }

    /**
     * Store new case.
     */
    public function storeCase()
    {
        return $this->mutate(function (array $actor): array {
            return $this->createCaseResponse($actor);
        }, permission: 'guidance.cases.create');
    }

    private function createCaseResponse(array $actor): array
    {
        $personId = (int) $this->request->getPost('person_id');
        $title = (string) $this->request->getPost('title');
        $category = (string) ($this->request->getPost('category') ?? 'personal');
        $summaryNotes = (string) $this->request->getPost('summary_notes');

        if ($personId <= 0 || trim($title) === '') {
            throw new \InvalidArgumentException('Case title and person are required.', 422);
        }

        $case = $this->caseService()->createCase($personId, (int) $actor['id'], $title, $category, $summaryNotes, $actor);
        $redirect = '/guidance/cases/' . $case['case']['id'];
        $successMsg = "Case {$case['case']['case_number']} opened successfully.";

        return [$redirect, $successMsg, $this->navigationRefresh($redirect, 'guidance.case-list')];
    }

    /**
     * View decrypted session note dialog.
     */
    public function readSessionNote(int $sessionId)
    {
        try {
            $this->response->setHeader('Cache-Control', 'private, no-store');
            $this->freshActor('guidance.cases.read');
            $session = $this->caseService()->getSession($sessionId);

            $package = $this->caseService()->getCaseDetails((int) $session['case_id']);
            $note = $this->caseService()->getDecryptedSessionNote($sessionId);
            $notesHistory = $note !== null
                ? $this->caseService()->getDecryptedSessionNoteHistory($sessionId, false)
                : [];

            $author = null;
            if ($note !== null && !empty($note['author_id'])) {
                $user = (new UserModel())->scoped()->find($note['author_id']);
                $author = $user['username'] ?? null;
            }

            return view('guidance/sessions/read', [
                'title'           => 'Session #' . $session['session_number'] . ' Notes (' . ucfirst($session['session_type']) . ')',
                'session'         => $session,
                'case'            => $package['case'],
                'patient'         => $package['patient'],
                'student'         => $package['student'] ?? null,
                'employee'        => $package['employee'] ?? null,
                'note'            => $note,
                'notesHistory'    => $notesHistory,
                'noteReadAudited' => $note !== null || $notesHistory !== [],
                'oversightMode'   => $package['oversight_mode'],
                'author'          => $author,
                'cancelUrl'       => site_url('/guidance/cases/' . $session['case_id']),
                'formModalPage'   => true,
            ]);
        } catch (\Throwable $e) {
            return $this->noteFailure($e, $sessionId);
        }
    }

    /**
     * Start a new session under a case.
     */
    public function startSession(int $caseId)
    {
        return $this->mutate(function (array $actor) use ($caseId): array {
            $this->caseService()->openSession($caseId, (int) $actor['id'], $this->postedSessionType(), actor: $actor);
            return ['/guidance/cases/' . $caseId, 'Counseling session opened.', $this->caseRefresh($caseId, ['case-header', 'case-actions', 'case-tabs-nav', 'session-pane', 'timeline-pane'])];
        }, permission: 'guidance.cases.create');
    }

    public function closeCase(int $caseId)
    {
        return $this->mutate(function (array $actor) use ($caseId): array {
            $this->requireConfirmation();
            $this->caseService()->closeCase($caseId, confirmed: true,
                closureDisposition: $this->postedOutcome('closure_disposition'), actor: $actor);
            return ['/guidance/cases/' . $caseId, 'Case closed.', $this->caseRefresh($caseId, ['case-header', 'case-actions'])];
        });
    }

    public function monitorCase(int $caseId)
    {
        return $this->mutate(function (array $actor) use ($caseId): array {
            $this->requireConfirmation();
            $this->caseService()->monitorCase($caseId, $actor);
            return ['/guidance/cases/' . $caseId, 'Case moved to monitoring.', $this->caseRefresh($caseId, ['case-header', 'case-actions'])];
        });
    }

    public function readSessionNoteHistory(int $sessionId)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $actor = $this->freshActor('guidance.cases.read');
            $history = $this->caseService()->getDecryptedSessionNoteHistory($sessionId);
            $session = $this->caseService()->getSession($sessionId);
            $case = $this->caseModel->scoped()->find((int) $session['case_id']);
            return view('guidance/sessions/history', [
                'title' => 'Finalized Note Version History', 'history' => $history,
                'historyReadAudited' => true,
                'oversightMode' => (int) $case['counsellor_user_id'] !== (int) $actor['id'],
                'cancelUrl' => site_url('/guidance/sessions/' . $sessionId . '/read'),
                'formModalPage' => true,
            ]);
        } catch (\Throwable $e) {
            return $this->noteFailure($e, $sessionId);
        }
    }

    private function requireConfirmation(): void
    {
        if ($this->request->getPost('confirmed') !== '1') {
            throw new \InvalidArgumentException('Explicit confirmation is required.', 422);
        }
    }

    /**
     * Required, bounded outcome text for the web forms.
     *
     * Service callers may still omit these arguments for legacy internal use;
     * the interactive workflow always records an explicit outcome.
     */
    private function postedOutcome(string $field): string
    {
        $value = $this->request->getPost($field);
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Enter the required outcome notes.', 422);
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 2000) {
            throw new \InvalidArgumentException('Outcome notes must be between 1 and 2000 characters.', 422);
        }
        return $value;
    }

    private function postedSessionType(): string
    {
        $type = $this->request->getPost('session_type');
        if (!is_string($type) || !in_array($type, GuidanceCaseService::SESSION_TYPES, true)) {
            throw new \InvalidArgumentException('Select a valid session type.', 422);
        }
        return $type;
    }

    /**
     * Save session notes (draft or finalize).
     */
    public function saveSessionNotes(int $sessionId)
    {
        return $this->mutate(function (array $actor) use ($sessionId): array {
            $session = $this->caseService()->getSession($sessionId);
            $notes = (string) $this->request->getPost('notes');
            $action = (string) $this->request->getPost('action');

            if ($action === 'finalize') {
                $this->caseService()->finalizeSessionNotes($sessionId, $notes, (int) $actor['id'], $actor);
                $msg = 'Note saved to session notes history.';
            } else {
                $this->caseService()->saveDraftNotes($sessionId, $notes, (int) $actor['id'], $actor);
                $msg = 'Draft notes autosaved.';
            }

            return ['/guidance/cases/' . $session['case_id'], $msg, $this->caseRefresh((int) $session['case_id'], ['case-tabs-nav', 'session-pane', 'timeline-pane'])];
        });
    }

    /** Edit an individual note entry inside an open counseling session. */
    public function updateSessionNote(int $sessionId, int $noteId)
    {
        return $this->mutate(function (array $actor) use ($sessionId, $noteId): array {
            $session = $this->caseService()->getSession($sessionId);
            $notes = (string) $this->request->getPost('notes');
            $this->caseService()->updateSessionNote($sessionId, $noteId, $notes, (int) $actor['id'], $actor);

            return ['/guidance/cases/' . $session['case_id'], 'Session note updated.', $this->caseRefresh((int) $session['case_id'], ['session-pane', 'timeline-pane'])];
        });
    }

    /** Delete an individual note entry inside an open counseling session. */
    public function deleteSessionNote(int $sessionId, int $noteId)
    {
        return $this->mutate(function (array $actor) use ($sessionId, $noteId): array {
            $session = $this->caseService()->getSession($sessionId);
            $this->caseService()->deleteSessionNote($sessionId, $noteId, (int) $actor['id'], $actor);

            return ['/guidance/cases/' . $session['case_id'], 'Session note removed.', $this->caseRefresh((int) $session['case_id'], ['session-pane', 'timeline-pane'])];
        });
    }

    /**
     * Close a session, optionally attaching a Counseling Contact Sheet (F-OGC-GCS-CCF-009-00).
     */
    public function closeSession(int $sessionId)
    {
        return $this->mutate(function (array $actor) use ($sessionId): array {
            $session = $this->caseService()->getSession($sessionId);
            $attachSheet = $this->request->getPost('attach_contact_sheet') === '1';
            $tenantId = (int) $actor['branch_id'];

            if ($attachSheet) {
                $perms = $actor['permissions'] ?? [];
                if (!in_array('guidance.clinical.author', $perms, true)
                    && !in_array('guidance.counseling.author', $perms, true)
                    && !in_array('guidance.psychosocial.author', $perms, true)) {
                    throw new \DomainException('Actor lacks clinical author permission.', 403);
                }
                $profile = (new GuidancePractitionerService())->getPractitionerProfile((int) $actor['id'], $tenantId);
                if ($profile === null || (int) ($profile['is_active'] ?? 0) !== 1 || ($profile['professional_standing'] ?? '') !== 'active') {
                    throw new \DomainException('Attaching a controlled contact sheet requires an active practitioner profile.', 403);
                }
            }

            $message = 'Session closed successfully.';
            if ($attachSheet) {
                $db = \Config\Database::connect();
                $ownsTx = $db->transDepth === 0;
                if ($ownsTx) {
                    $db->resetTransStatus();
                    if (!$db->transBegin()) {
                        throw new \RuntimeException('Unable to start atomic session close transaction.', 503);
                    }
                }
                try {
                    $this->caseService()->closeSession($sessionId, $actor);
                    $ccfPayload = [];
                    foreach ([
                        'department',
                        'time_started',
                        'time_ended',
                        'referral_source',
                        'session_type',
                        'presenting_concerns',
                        'predisposing_factors',
                        'precipitating_factors',
                        'perpetuating_factors',
                        'protective_risk_factors',
                        'intervention_plan',
                        'follow_up_plan',
                        'next_session_schedule',
                        'submission_notes',
                        'attestation_statement',
                    ] as $field) {
                        $val = $this->request->getPost($field);
                        if (is_string($val) && trim($val) !== '') {
                            $ccfPayload[$field] = trim($val);
                        }
                    }
                    if ($this->request->getPost('privacy_consent_acknowledged') !== null) {
                        $ccfPayload['privacy_consent_acknowledged'] = in_array(
                            (string) $this->request->getPost('privacy_consent_acknowledged'),
                            ['1', 'true', 'on'],
                            true
                        );
                    }
                    if ($this->request->getPost('finalize') === '1') {
                        $ccfPayload['finalize'] = true;
                        if (empty($ccfPayload['attestation_statement'])) {
                            $ccfPayload['attestation_statement'] = 'Counseling contact sheet verified and digitally attested upon session closure.';
                        }
                    }

                    $attached = (new GuidanceClinicalFormService(db: $db))->attachContactSheetToSession(
                        $sessionId,
                        $ccfPayload,
                        $tenantId,
                        $actor
                    );
                    if ($ownsTx && (!$db->transStatus() || !$db->transCommit())) {
                        throw new \RuntimeException('Unable to commit session close and contact sheet.', 503);
                    }
                    $statusLabel = (string) ($attached['status'] ?? 'draft');
                    $message = match ($statusLabel) {
                        'finalized'      => 'Session closed and Counseling Contact Sheet (CCF-009) finalized.',
                        'pending_cosign' => 'Session closed and Counseling Contact Sheet (CCF-009) submitted for supervisor co-sign.',
                        default          => 'Session closed and Counseling Contact Sheet (CCF-009) draft attached.',
                    };
                } catch (\Throwable $e) {
                    if ($ownsTx) {
                        try {
                            $db->transRollback();
                        } finally {
                            $db->resetTransStatus();
                        }
                    }
                    throw $e;
                }
            } else {
                $referToClinic = $this->request->getPost('refer_to_clinic') === '1';
                $rescheduleNext = $this->request->getPost('reschedule_next') === '1';
                $nextStartsAt = null;
                $nextEndsAt = null;
                $nextDate = '';
                $nextReason = '';

                if ($rescheduleNext) {
                    $nextDate = trim((string) ($this->request->getPost('next_date') ?? ''));
                    $nextTime = trim((string) ($this->request->getPost('next_time') ?? ''));
                    $nextReason = trim((string) ($this->request->getPost('next_reason') ?? 'Follow-up counseling session'));
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDate) || !preg_match('/^\d{1,2}:\d{2}(?::\d{2})?$/', $nextTime)) {
                        throw new \InvalidArgumentException('Choose a valid future date and time for the next session.', 422);
                    }
                    if (strlen($nextTime) <= 5) {
                        $nextTime .= ':00';
                    }
                    $tz = \App\Services\Scheduling\SchedulingClock::timezone();
                    $startDt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $nextDate . ' ' . $nextTime, $tz);
                    if ($startDt === false || $startDt <= \App\Services\Scheduling\SchedulingClock::now()) {
                        throw new \InvalidArgumentException('Next session must be scheduled in the future (cannot select a past date or past hour today).', 422);
                    }
                    $nextStartsAt = $startDt->format('Y-m-d H:i:s');
                    $nextEndsAt = $startDt->modify('+30 minutes')->format('Y-m-d H:i:s');
                }

                $referralCode = null;
                if ($referToClinic) {
                    $refReason = trim((string) ($this->request->getPost('referral_reason_code') ?? ''));
                    $refPriority = trim((string) ($this->request->getPost('referral_priority') ?? 'routine'));
                    $refSummary = trim((string) ($this->request->getPost('referral_summary') ?? ''));
                    if ($refReason === '' || $refSummary === '') {
                        throw new \InvalidArgumentException('Provide a Clinic referral reason and brief summary when referring to Clinic.', 422);
                    }
                }

                $rawEvalType = trim((string) ($this->request->getPost('evaluation_type') ?? ''));
                $evaluationType = in_array($rawEvalType, [
                    \App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_COUNSELING,
                    \App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
                ], true) ? $rawEvalType : null;

                $this->caseService()->closeSession($sessionId, $actor, $evaluationType);
                $caseRow = $this->caseModel->scoped()->find((int) $session['case_id']);
                $patientPersonId = (int) ($caseRow['person_id'] ?? $session['person_id'] ?? 0);

                $extras = [];
                if ($referToClinic && $patientPersonId > 0) {
                    $refResult = (new \App\Services\Referrals\ReferralService())->createReferral([
                        'workstation'        => 'guidance',
                        'request_key'        => bin2hex(random_bytes(32)),
                        'patient_person_id'  => $patientPersonId,
                        'issuer_user_id'     => (int) $actor['id'],
                        'priority'           => trim((string) ($this->request->getPost('referral_priority') ?? 'routine')),
                        'reason_code'        => trim((string) ($this->request->getPost('referral_reason_code') ?? '')),
                        'reason_description' => trim((string) ($this->request->getPost('referral_summary') ?? '')),
                    ], $actor);
                    $referralCode = (string) ($refResult['referral_code'] ?? '');
                    if ($referralCode !== '') {
                        $extras[] = 'referred to Clinic (' . $referralCode . ')';
                    }
                }

                if ($rescheduleNext && $patientPersonId > 0 && $nextStartsAt !== null && $nextEndsAt !== null) {
                    $db = \Config\Database::connect();
                    $staffRow = $db->table('unit_staff')
                        ->select('id')
                        ->where('branch_id', $tenantId)
                        ->where('unit', 'guidance')
                        ->where('user_id', (int) $actor['id'])
                        ->where('is_active', 1)
                        ->get(1)
                        ->getRowArray();
                    $nowManila = \App\Services\Scheduling\SchedulingClock::timestamp();
                    $db->transStart();
                    $db->table('appointments')->insert([
                        'branch_id'            => $tenantId,
                        'unit'                 => 'guidance',
                        'person_id'            => $patientPersonId,
                        'provider_user_id'     => (int) $actor['id'],
                        'staff_assignment_id'  => $staffRow !== null ? (int) $staffRow['id'] : null,
                        'starts_at'            => $nextStartsAt,
                        'ends_at'              => $nextEndsAt,
                        'local_date'           => $nextDate,
                        'status'               => 'confirmed',
                        'type'                 => 'follow_up',
                        'reason'               => mb_substr($nextReason !== '' ? $nextReason : 'Follow-up counseling session', 0, 255),
                        'booked_by_user_id'    => (int) $actor['id'],
                        'confirmed_by_user_id' => (int) $actor['id'],
                        'confirmed_at'         => $nowManila,
                        'assigned_by_user_id'  => (int) $actor['id'],
                        'assigned_at'          => $nowManila,
                        'version'              => 1,
                        'created_at'           => gmdate('Y-m-d H:i:s'),
                        'updated_at'           => gmdate('Y-m-d H:i:s'),
                    ]);
                    $apptId = (int) $db->insertID();
                    if ($apptId > 0) {
                        $confirmedAppt = $db->table('appointments')
                            ->where('branch_id', \App\Services\CurrentBranch::id())
                            ->where('id', $apptId)
                            ->get()
                            ->getRowArray();
                        if ($confirmedAppt !== null) {
                            (new \App\Services\NotificationService())->notifyConfirmation($confirmedAppt);
                        }
                    }
                    $db->transComplete();
                    $extras[] = 'next session scheduled for ' . \App\Services\Scheduling\SchedulingClock::formatLocalWallClock($nextStartsAt, 'M j, Y g:i A');
                }

                if ($extras !== []) {
                    $message = 'Session closed; ' . implode(' and ', $extras) . '.';
                }
            }

            return ['/guidance/cases/' . $session['case_id'], $message, $this->caseRefresh((int) $session['case_id'], ['case-header', 'case-actions', 'case-tabs-nav', 'session-pane', 'timeline-pane', 'clinical-forms-pane'])];
        });
    }

    /**
     * Add a follow-up commitment.
     */
    public function addFollowup(int $caseId)
    {
        return $this->mutate(function (array $actor) use ($caseId): array {
            $dueDate = (string) $this->request->getPost('due_date');
            $actionPlan = (string) $this->request->getPost('action_plan');
            if ($dueDate === '' || trim($actionPlan) === '') {
                throw new \InvalidArgumentException('Due date and action plan are required.', 422);
            }
            $this->caseService()->addFollowup($caseId, null, $dueDate, $actionPlan, $actor);
            return ['/guidance/cases/' . $caseId, 'Action item assigned.', $this->caseRefresh($caseId, ['case-tabs-nav', 'followups-pane'])];
        });
    }

    /**
     * Mark follow-up as complete.
     */
    public function completeFollowup(int $followupId)
    {
        return $this->mutate(function (array $actor) use ($followupId): array {
            $followup = (new \App\Models\GuidanceFollowupModel())->scoped()->find($followupId);
            if ($followup === null) {
                throw new \RuntimeException('Action item not found.', 404);
            }
            $this->caseService()->completeFollowup($followupId, $this->postedOutcome('completion_notes'), $actor);
            return ['/guidance/cases/' . $followup['case_id'], 'Commitment marked as completed.', $this->caseRefresh((int) $followup['case_id'], ['case-tabs-nav', 'followups-pane'])];
        });
    }

    public function missFollowup(int $followupId)
    {
        return $this->mutate(function (array $actor) use ($followupId): array {
            $this->requireConfirmation();
            $followup = $this->caseService()->missFollowup($followupId, $actor);
            return ['/guidance/cases/' . $followup['case_id'], 'Commitment explicitly marked missed.', $this->caseRefresh((int) $followup['case_id'], ['case-tabs-nav', 'followups-pane'])];
        });
    }

    /**
     * Helper: Start/resume session directly from Guidance Queue ticket.
     */
    public function startForTicket(int $queueEntryId)
    {
        return $this->mutate(function (array $actor) use ($queueEntryId): array {
            // Keep existing queue forms and JSON redirect handling: the first POST
            // only opens a picker, without changing the ticket, case or session.
            if ($this->request->getPost('session_type') === null) {
                $this->caseService()->getTicketForSessionSelection($queueEntryId, $actor);
                return ['/guidance/cases/choose-for-ticket/' . $queueEntryId, 'Choose a session type to start or resume.',
                    $this->navigationRefresh('/guidance/cases/choose-for-ticket/' . $queueEntryId, 'guidance.case-list')];
            }
            // The service scopes the guidance ticket and selects an owned case atomically.
            $session = $this->caseService()->openSessionForTicket($queueEntryId, (int) $actor['id'],
                $this->postedSessionType(), $actor);
            return ['/guidance/cases/' . $session['case_id'], 'Counseling session opened.',
                $this->navigationRefresh('/guidance/cases/' . $session['case_id'], 'guidance.case.' . $session['case_id'])];
        }, '/guidance/queue', 'guidance.cases.create');
    }

    public function chooseSessionForTicket(int $queueEntryId)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $actor = $this->freshActor('guidance.cases.create');
            $ticket = $this->caseService()->getTicketForSessionSelection($queueEntryId, $actor);
            $tenantId = (int) ($ticket['branch_id'] ?? \App\Services\CurrentBranch::id());
            $db = \Config\Database::connect();
            $person = !empty($ticket['person_id'])
                ? $db->table('university_users')
                    ->select('id, first_name, middle_name, last_name, mis_id, kind')
                    ->where('branch_id', $tenantId)
                    ->where('id', (int) $ticket['person_id'])
                    ->where('deleted_at', null)
                    ->get()
                    ->getRowArray()
                : null;
            $existingSessionBuilder = $db->table('patient_charts')
                ->select('id, session_number, session_type, status')
                ->where('branch_id', $tenantId)
                ->where('queue_entry_id', $queueEntryId)
                ->where('deleted_at', null);
            if (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'chart_type', 'patient_charts')) {
                $existingSessionBuilder->where('chart_type', 'counselling_session');
            }
            $existingSession = $existingSessionBuilder
                ->orderBy('id', 'DESC')
                ->limit(1)
                ->get()
                ->getRowArray();

            $coveringFromName = null;
            if (!is_array($existingSession) && !empty($ticket['appointment_id'])) {
                $appt = $db->table('appointments a')
                    ->select('a.provider_user_id, a.staff_assignment_id, staff.person_id AS staff_person_id, staff.user_id AS staff_user_id, provider.first_name AS provider_first_name, provider.last_name AS provider_last_name, u.username AS provider_username')
                    ->join('unit_staff staff', 'staff.id = a.staff_assignment_id AND staff.branch_id = a.branch_id AND staff.unit = a.unit', 'left')
                    ->join('university_users provider', 'provider.id = staff.person_id AND provider.branch_id = staff.branch_id', 'left')
                    ->join('user_accounts u', 'u.id = COALESCE(staff.user_id, a.provider_user_id) AND u.branch_id = a.branch_id', 'left')
                    ->where('a.branch_id', $tenantId)
                    ->where('a.id', (int) $ticket['appointment_id'])
                    ->where('a.deleted_at', null)
                    ->get()
                    ->getRowArray();
                if (is_array($appt)) {
                    $scheduledUserId = (int) ($appt['staff_user_id'] ?? $appt['provider_user_id'] ?? 0);
                    $scheduledPersonId = (int) ($appt['staff_person_id'] ?? 0);
                    $actorUserId = (int) ($actor['id'] ?? 0);
                    $actorPersonId = (int) ($actor['person_id'] ?? 0);
                    $isDifferent = ($scheduledUserId > 0 && $scheduledUserId !== $actorUserId)
                        || ($scheduledUserId === 0 && $scheduledPersonId > 0 && $actorPersonId > 0 && $scheduledPersonId !== $actorPersonId);
                    if ($isDifferent) {
                        $fullName = trim((string) ($appt['provider_first_name'] ?? '') . ' ' . (string) ($appt['provider_last_name'] ?? ''));
                        $coveringFromName = $fullName !== '' ? $fullName : (trim((string) ($appt['provider_username'] ?? '')) ?: 'another counselor');
                    }
                }
            }

            return view('guidance/sessions/start', [
                'title'            => 'Choose Counseling Session Type',
                'modalSize'        => '',
                'queueEntryId'     => $queueEntryId,
                'ticket'           => $ticket,
                'person'           => is_array($person) ? $person : null,
                'existingSession'  => is_array($existingSession) ? $existingSession : null,
                'coveringFromName' => $coveringFromName,
                'formAction'       => site_url('/guidance/cases/start-for-ticket/' . $queueEntryId),
                'cancelUrl'        => site_url('/guidance/queue'),
                'formModalPage'    => true,
            ]);
        } catch (\Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'chooseSessionForTicket', $queueEntryId);
            return $this->response->setStatusCode($status)->setContentType('text/html')->setBody(
                '<div class="alert alert-danger">' . esc($message) . '</div>'
            );
        }
    }

    private function freshActor(?string $permission = null): array
    {
        return $this->actorResolver === null
            ? (new \App\Services\Guidance\GuidanceAccessPolicy())->current($permission)
            : ($this->actorResolver)($permission);
    }

    private function wantsJson(): bool
    {
        return $this->request->isAJAX()
            || strtolower($this->request->getHeaderLine('HX-Request')) === 'true'
            || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'application/json')
            || $this->request->is('json');
    }

    /** Never expose service exception messages, including coded storage/crypto failures. */
    private function safeFailure(\Throwable $error, string $operation, int $recordId = 0): array
    {
        $status = (int) $error->getCode();
        if (!in_array($status, [403, 404, 409, 422], true)) {
            $status = 500;
            log_message('error', 'Guidance technical error: operation={operation} record_id={record_id} exception={exception_class} code={error_code}', [
                'operation' => $operation,
                'record_id' => $recordId,
                'exception_class' => get_class($error),
                'error_code' => $error->getCode(),
            ]);
        }
        if ($error instanceof \App\Services\Guidance\GuidanceNoteTooLongException) {
            return [422, 'Session notes exceed the 8,192-byte UTF-8 limit. Shorten the entry and submit again.'];
        }
        if ($error instanceof \App\Services\Guidance\UnacknowledgedEscalationException) {
            return [409, 'This case cannot be closed while a crisis safety escalation remains unacknowledged by a supervisor.'];
        }
        return [$status, match ($status) {
            403 => 'You are not authorized to perform this action.',
            404 => 'The requested guidance record was not found.',
            409 => 'The record could not be updated. Refresh and try again.',
            422 => 'Please check the required fields and try again.',
            default => 'Unable to complete the guidance request. Please try again later.',
        }];
    }

    /** @param list<string> $regions */
    private function caseRefresh(
        int $caseId,
        array $regions = ['case-header', 'case-actions', 'case-tabs-nav', 'session-pane', 'timeline-pane', 'followups-pane', 'clinical-forms-pane']
    ): ?array {
        $url = site_url('/guidance/cases/' . $caseId);

        return $this->refreshRegionsOrNavigate('guidance.case.' . $caseId, $regions, $url, $url);
    }

    private function navigationRefresh(string $url, string $rolloutOwner): ?array
    {
        if (!config(\Config\RefreshRegions::class)->enables($rolloutOwner)) {
            return null;
        }

        return $this->refreshNavigation(site_url($url));
    }

    private function mutate(
        callable $operation,
        string $fallback = '/guidance/cases',
        string $permission = 'guidance.cases.write'
    ) {
        try {
            [$url, $message, $refresh] = array_pad($operation($this->freshActor($permission)), 3, null);
        } catch (\Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'mutation');
            if ($this->wantsJson()) {
                return $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store')
                    ->setJSON(['success' => false, 'message' => $message,
                        'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]]);
            }
            // Do not flash request input: it can contain confidential note plaintext.
            return ($status === 422 ? redirect()->back() : redirect()->to($fallback))->with('error', $message);
        }
        $url = site_url($url);
        if ($this->wantsJson()) {
            if ($this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') {
                session()->setFlashdata('success', $message);
            }
            $payload = ['success' => true, 'message' => $message, 'redirect' => $url,
                'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]];
            if ($refresh !== null) {
                $payload['refresh'] = $refresh;
            }
            return $this->response->setStatusCode(200)->setHeader('Cache-Control', 'no-store')
                ->setJSON($payload);
        }
        return redirect()->to($url)->with('success', $message);
    }

    /**
     * Guidance client directory. Identity browsing does not grant case-content access.
     */
    public function clients()
    {
        $this->response->setHeader('Cache-Control', 'private, no-store')->setHeader('Vary', 'X-Requested-With');
        $fragment = $this->request->getGet('fragment') === '1';
        try {
            $actor = $this->freshActor('guidance.cases.read');
            $page = \App\Libraries\TablePage::fromQuery($this->request->getGet(), ['all'], 'Guidance');
            $directory = new \App\Services\Guidance\GuidanceClientDirectoryService();
            $data = $directory->paginateClients($page, $actor) + [
                'title' => 'Guidance Clients & Records',
                'pageTitle' => 'Guidance Clients & Records',
                'baseUrl' => site_url('/guidance/clients'),
                'actor' => $actor,
                'breadcrumbs' => [
                    ['label' => 'Guidance', 'url' => site_url('/guidance')],
                    ['label' => 'Clients & Records', 'url' => ''],
                ],
            ];
            $body = $page->fragment
                ? '<div data-table-content>' . view('guidance/clients/_results', $data, ['saveData' => false]) . '</div>'
                : view('guidance/clients/index', $data);
            return $this->response->setBody($body);
        } catch (\Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'clients');
            if ($status === 500) {
                $status = 503;
                $message = 'The Guidance client directory is temporarily unavailable.';
            }
            if ($error instanceof \InvalidArgumentException && $status === 422) {
                $message = $error->getMessage();
            }
            $this->response->setStatusCode($status);
            return $fragment || $this->request->isAJAX()
                ? $this->response->setJSON(['message' => $message])
                : $this->response->setBody('<div class="alert alert-danger">' . esc($message) . '</div>');
        }
    }

    /**
     * GET guidance/clients/(:num), with the legacy cumulative route retained.
     * Read-only longitudinal Guidance record with separately authorized histories.
     */
    public function cumulativeRecord(int $personId)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $actor = $this->freshActor('guidance.cases.read');
            $service = new \App\Services\Guidance\GuidanceCumulativeService();
            $record = $service->getStudentCumulativeRecord($personId, $actor, $this->request->getGet());
            $person = $record['person'];
            $fullName = trim((string) ($person['last_name'] ?? '') . ', ' . (string) ($person['first_name'] ?? ''));

            return view('guidance/students/cumulative', $record + [
                'title'       => 'Guidance Record — ' . $fullName,
                'pageTitle'   => 'Guidance Record',
                'actor'       => $actor,
                'baseUrl'     => site_url('/guidance/clients/' . $personId),
                'breadcrumbs' => [
                    ['label' => 'Guidance', 'url' => site_url('/guidance')],
                    ['label' => 'Clients & Records', 'url' => site_url('/guidance/clients')],
                    ['label' => $fullName, 'url' => ''],
                ],
            ]);
        } catch (\Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'cumulativeRecord', $personId);
            return $this->response->setStatusCode($status)->setHeader('Cache-Control', 'private, no-store')
                ->setContentType('text/html')->setBody('<div class="alert alert-danger">' . esc($message) . '</div>');
        }
    }

    /**
     * GET guidance/reports/summary
     * Non-PII periodic Guidance aggregate counts for monthly, semester, school-year, and CHED reporting.
     */
    public function periodicSummary()
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $actor = $this->freshActor('guidance.cases.read');
            $tenantId = (int) $actor['branch_id'];
            $from = trim((string) ($this->request->getGet('from') ?? date('Y-m-01')));
            $to = trim((string) ($this->request->getGet('to') ?? date('Y-m-d')));

            $service = new \App\Services\Guidance\GuidancePeriodicSummaryService();
            $summary = $service->summarize($tenantId, $from, $to);

            if ($this->request->getGet('format') === 'csv') {
                return \App\Services\Reporting\ExportCsv::response(
                    $this->response,
                    $service->toCsv($summary),
                    'guidance_periodic_summary_' . $from . '_to_' . $to . '.csv'
                );
            }

            return $this->response->setJSON([
                'success' => true,
                'summary' => $summary,
            ]);
        } catch (\InvalidArgumentException $error) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $error->getMessage(),
            ]);
        } catch (\Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'periodicSummary');
            return $this->response->setStatusCode($status)->setJSON([
                'success' => false,
                'message' => $message,
            ]);
        }
    }

    private function noteFailure(\Throwable $error, int $sessionId)
    {
        [$status, $message] = $this->safeFailure($error, 'readSessionNote', $sessionId);
        $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store');
        if ($this->request->getGet('fragment') !== '1' && $this->wantsJson()) {
            return $this->response->setJSON(['success' => false, 'message' => $message]);
        }
        return $this->response->setContentType('text/html')->setBody(
            '<div class="modal-body p-4"><div class="alert alert-danger mb-0">' . esc($message) . '</div></div>'
        );
    }
}
