<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Migrations\RepairClinicCasesTypeAndDisposition;
use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Models\PersonModel;
use App\Models\StudentProfileModel;
use App\Models\UserModel;
use App\Services\Archive\ArchiveService;
use App\Services\AuthenticatedUser;
use App\Services\Clinic\ClinicCertificateService;
use App\Services\Clinic\EncounterService;
use App\Services\Clinic\IsolationTrackingService;
use App\Services\Clinic\PatientHistoryService;
use App\Services\CurrentBranch;
use App\Services\Reporting\ClinicMedicalCertificateLatex;
use App\Services\Reporting\ClinicSummaryReportService;
use App\Services\Scheduling\QueueService;
use App\Services\WorkflowNotifications;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\FreshDatabaseTestCase;

final class IsolationWorkflowRemediationTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = true;
    protected $refresh   = false;
    protected $namespace = 'App';

    private int $tenantId = 1;
    private int $student1Id;
    private int $student2Id;
    private int $physicianUserId;
    private int $clinicAdminUserId;
    private int $student1UserId;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentBranch::set($this->tenantId);
        AuthenticatedUser::clear();

        // FreshDatabaseTestCase shares one schema across test classes when $refresh = false;
        // isolate case/alert assertions from prior test classes' seeded rows.
        $this->db->table('clinic_cases')->where('branch_id', $this->tenantId)->delete();
        if (\App\Services\Database\SchemaCapabilities::tableExists($this->db, 'workflow_events')) {
            $this->db->table('notifications')->where('branch_id', $this->tenantId)->delete();
            $this->db->table('workflow_events')->where('branch_id', $this->tenantId)->delete();
        }

        (new PermissionsAndRolesSeeder(config('Database'), $this->db))->run();
        if ($this->db->table('branches')->where('id', $this->tenantId)->countAllResults() === 0) {
            $this->db->table('branches')->insert([
                'id'        => $this->tenantId,
                'slug'      => 'fu-main',
                'name'      => 'Foundation University',
                'is_active' => 1,
            ]);
        }

        $personModel = new PersonModel($this->db);
        $userModel   = new UserModel($this->db);
        $suffix      = bin2hex(random_bytes(4));
        $hash        = password_hash('SecretPass123!', PASSWORD_BCRYPT);

        $this->student1Id = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'student',
            'mis_id'     => 'ISO-R1-' . $suffix,
            'first_name' => 'Avery',
            'last_name'  => 'Ramos',
            'email'      => "avery.{$suffix}@foundationu.edu",
        ]);
        (new StudentProfileModel($this->db))->insert([
            'branch_id'  => $this->tenantId,
            'person_id'  => $this->student1Id,
            'program'    => 'BS Computer Science',
            'year_level' => 3,
        ]);

        $this->student2Id = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'student',
            'mis_id'     => 'ISO-R2-' . $suffix,
            'first_name' => 'Bianca',
            'last_name'  => 'Torres',
            'email'      => "bianca.{$suffix}@foundationu.edu",
        ]);
        (new StudentProfileModel($this->db))->insert([
            'branch_id'  => $this->tenantId,
            'person_id'  => $this->student2Id,
            'program'    => 'BS Nursing',
            'year_level' => 2,
        ]);

        $docPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'employee',
            'mis_id'     => 'DOC-R-' . $suffix,
            'first_name' => 'Clara',
            'last_name'  => 'Mendoza',
            'email'      => "clara.{$suffix}@foundationu.edu",
        ]);
        $this->physicianUserId = (int) $userModel->insert([
            'branch_id'     => $this->tenantId,
            'person_id'     => $docPersonId,
            'username'      => 'doc_r_' . $suffix,
            'email'         => "doc-r-{$suffix}@foundationu.edu",
            'password_hash' => $hash,
            'role'          => 'clinic_physician',
            'status'        => 'active',
        ]);

        $adminPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'employee',
            'mis_id'     => 'ADM-R-' . $suffix,
            'first_name' => 'Miguel',
            'last_name'  => 'Santos',
            'email'      => "miguel.{$suffix}@foundationu.edu",
        ]);
        $this->clinicAdminUserId = (int) $userModel->insert([
            'branch_id'     => $this->tenantId,
            'person_id'     => $adminPersonId,
            'username'      => 'cadmin_r_' . $suffix,
            'email'         => "cadmin-r-{$suffix}@foundationu.edu",
            'password_hash' => $hash,
            'role'          => 'clinic_admin',
            'status'        => 'active',
        ]);

        $this->student1UserId = (int) $userModel->insert([
            'branch_id'     => $this->tenantId,
            'person_id'     => $this->student1Id,
            'username'      => 'stu_r_' . $suffix,
            'email'         => "stu-r-{$suffix}@foundationu.edu",
            'password_hash' => $hash,
            'role'          => 'student',
            'status'        => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        AuthenticatedUser::clear();
        parent::tearDown();
    }

    private function signInAs(int $userId, string $role, ?int $personId = null): void
    {
        $perms = array_column(
            $this->db->table('role_permissions rp')
                ->select('p.code')
                ->join('permissions p', 'p.id = rp.permission_id')
                ->where('rp.role', $role)
                ->get()->getResultArray(),
            'code'
        );
        $user = (new UserModel($this->db))->find($userId);
        $now = time();
        session()->set([
            'branch_id' => $this->tenantId,
            '_auth'     => [
                'started_at'   => $now - 10,
                'last_seen_at' => $now,
                'version'      => (int) ($user['auth_version'] ?? 1),
                'session_id'   => session_id(),
            ],
            'user' => [
                'id'          => $userId,
                'branch_id'   => $this->tenantId,
                'person_id'   => $personId,
                'username'    => (string) ($user['username'] ?? ''),
                'role'        => $role,
                'status'      => 'active',
                'logged_in'   => true,
                'permissions' => $perms,
            ],
        ]);
        AuthenticatedUser::clear();
    }

    public function testCaseTypeSeparationMigrationBackfillAndArchiveGuards(): void
    {
        // Insert a legacy mis-typed enrollment clearance saved with case_type = 'isolation'.
        $this->db->table('clinic_cases')->insert([
            'branch_id'          => $this->tenantId,
            'case_type'          => 'isolation',
            'person_id'          => $this->student1Id,
            'school_year'        => '2025-2026',
            'semester'           => '1st Semester',
            'applicant_category' => 'freshman',
            'clearance_status'   => 'cleared',
            'created_at'         => gmdate('Y-m-d H:i:s'),
            'updated_at'         => gmdate('Y-m-d H:i:s'),
        ]);
        $legacyMisTypedId = (int) $this->db->insertID();

        (new RepairClinicCasesTypeAndDisposition())->up();

        $repaired = $this->db->table('clinic_cases')->where('id', $legacyMisTypedId)->get()->getRowArray();
        self::assertSame('enrollment_clearance', $repaired['case_type']);

        // New clearances must explicitly save case_type = 'enrollment_clearance' and stay out of Isolation counts.
        $history = new PatientHistoryService($this->db);
        $clr = $history->upsertEnrollmentClearance($this->student2Id, [
            'school_year'        => '2026-2027',
            'semester'           => '1st Semester',
            'applicant_category' => 'returning',
            'clearance_status'   => 'cleared',
            'checklist'          => ['physical_exam' => '1'],
        ], $this->physicianUserId);
        $clrId = (int) $clr['id'];
        self::assertSame('enrollment_clearance', $clr['case_type']);

        $iso = new IsolationTrackingService($this->db);
        $listing = $iso->listing(['month' => date('Y-m')]);
        self::assertSame(0, $listing['conditionCounts']['other']['total']);
        self::assertSame(0, $listing['activeCount']);
        self::assertEmpty($listing['alerts']);

        // Summary report stays cleanly separated too.
        $report = (new ClinicSummaryReportService($this->db))->buildSummary(['preset' => 'school_year'], $this->tenantId);
        self::assertSame(0, $report['totals']['isolation']);
        self::assertGreaterThanOrEqual(1, $report['clearances']['cleared']);

        // ArchiveService eligibleListing and archive() enforce case_type separation.
        $perms = array_column(
            $this->db->table('role_permissions rp')
                ->select('p.code')
                ->join('permissions p', 'p.id = rp.permission_id')
                ->where('rp.role', 'clinic_admin')
                ->get()->getResultArray(),
            'code'
        );
        $adminActor = [
            'id'          => $this->clinicAdminUserId,
            'branch_id'   => $this->tenantId,
            'role'        => 'clinic_admin',
            'status'      => 'active',
            'permissions' => $perms,
        ];
        $archive = new ArchiveService(
            db: $this->db,
            policy: new \App\Services\Archive\ArchiveAccessPolicy(static fn (): array => $adminActor)
        );
        $isoEligible = $archive->eligibleListing(['entity_type' => 'clinic_isolation']);
        $isoEligibleIds = array_column($isoEligible['items'], 'entity_id');
        self::assertNotContains($clrId, $isoEligibleIds);

        try {
            $archive->archive('clinic_isolation', $clrId, 'Wrong entity type test');
            self::fail('Expected 404 when archiving an enrollment clearance as clinic_isolation.');
        } catch (\RuntimeException $e) {
            self::assertSame(404, $e->getCode());
        }
    }

    public function testHospitalizedLifecycleExtensionCrossMonthGhostDuplicateGuardAndAudit(): void
    {
        $iso = new IsolationTrackingService($this->db);
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
        $lastMonthDate = (new \DateTimeImmutable($today, new \DateTimeZone('Asia/Manila')))->modify('-40 days')->format('Y-m-d');
        $currentMonth = substr($today, 0, 7);

        // 1. Hospitalized case logged in prior month -> must be extendable, clearable, then archivable.
        $hosp = $iso->logCase([
            'person_id'            => $this->student1Id,
            'condition_code'       => 'dengue',
            'isolation_start_date' => $lastMonthDate,
            'isolation_days'       => 5,
            'clearance_status'     => 'hospitalized',
            'notes'                => 'Platelet monitoring.',
        ], $this->physicianUserId, 'clinic_physician');
        $hospId = (int) $hosp['id'];
        self::assertSame('hospitalized', $hosp['clearance_status']);

        $extended = $iso->extendCase($hospId, $this->physicianUserId, 8, 'Extended observation.', 'clinic_physician');
        self::assertSame(8, (int) $extended['isolation_days']);
        self::assertStringContainsString('Extension note: Extended observation.', (string) $extended['notes']);

        // Cannot issue clearance certificate while hospitalized.
        try {
            (new ClinicCertificateService($this->db))->buildIsolationClearanceCertificateData($hospId, 'Dr. Mendoza');
            self::fail('Expected 409 for hospitalized isolation clearance certificate.');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
        }

        // Duplicate open case for same patient + condition is blocked with 409.
        try {
            $iso->logCase([
                'person_id'            => $this->student1Id,
                'condition_code'       => 'dengue',
                'isolation_start_date' => $today,
                'isolation_days'       => 5,
            ], $this->physicianUserId, 'clinic_physician');
            self::fail('Expected 409 for duplicate active/hospitalized isolation case.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(409, $e->getCode());
        }

        // Clear hospitalized case -> now certificate works and ArchiveService allows archiving.
        $cleared = $iso->clearCase($hospId, $this->physicianUserId, 'cleared', 'Full recovery.', 'clinic_physician');
        self::assertSame('cleared', $cleared['clearance_status']);

        $certData = (new ClinicCertificateService($this->db))->buildIsolationClearanceCertificateData($hospId, 'Dr. Mendoza');
        self::assertSame('CLINIC-ISO-' . $hospId, $certData['referenceCode']);
        self::assertStringNotContainsString('dengue', strtolower(json_encode($certData['rows'], JSON_THROW_ON_ERROR)));
        $tex = ClinicMedicalCertificateLatex::forIsolationClearance($certData['person'], $certData['case'], $certData['signerName']);
        self::assertStringContainsString('CLINIC-ISO-' . $hospId, $tex);

        // 2. Cross-month overdue ghost fix: prior-month active case surfaces in current month under overdueCount & awaiting_clearance.
        $overdueCase = $iso->logCase([
            'person_id'            => $this->student2Id,
            'condition_code'       => 'chickenpox',
            'isolation_start_date' => $lastMonthDate,
            'isolation_days'       => 7,
            'clearance_status'     => 'active_isolation',
        ], $this->physicianUserId, 'clinic_physician');

        $currentView = $iso->listing(['month' => $currentMonth, 'status' => 'awaiting_clearance']);
        self::assertGreaterThanOrEqual(1, $currentView['overdueCount']);
        self::assertGreaterThanOrEqual(1, $currentView['crossMonthUnresolvedCount']);
        $overdueIds = array_map('intval', array_column($currentView['cases'], 'id'));
        self::assertContains((int) $overdueCase['id'], $overdueIds);

        // Also appears under status=active_isolation across months.
        $activeView = $iso->listing(['month' => $currentMonth, 'status' => 'active_isolation']);
        self::assertContains((int) $overdueCase['id'], array_map('intval', array_column($activeView['cases'], 'id')));

        // 3. Audit logs recorded without plaintext diagnosis.
        $audits = $this->db->table('audit_logs')
            ->where('branch_id', $this->tenantId)
            ->where('entity_type', 'clinic_isolation_cases')
            ->where('entity_id', (string) $hospId)
            ->get()->getResultArray();
        $eventTypes = array_column($audits, 'event_type');
        self::assertContains('isolation.logged', $eventTypes);
        self::assertContains('isolation.extended', $eventTypes);
        self::assertContains('isolation.cleared', $eventTypes);
        foreach ($audits as $a) {
            self::assertStringNotContainsString('dengue', strtolower((string) ($a['payload_json'] ?? '')));
        }
    }

    public function testDistinctThresholdAlertsWorkflowNotificationsQueueBadgeAndEncounterLink(): void
    {
        $iso = new IsolationTrackingService($this->db);
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');

        // Same student logged twice (first cleared, second logged) must count as 1 distinct patient, not trigger >= 2 alert.
        $first = $iso->logCase([
            'person_id'            => $this->student1Id,
            'condition_code'       => 'influenza',
            'isolation_start_date' => $today,
            'isolation_days'       => 5,
        ], $this->physicianUserId, 'clinic_physician');
        $iso->clearCase((int) $first['id'], $this->physicianUserId, 'cleared', 'Resolved.', 'clinic_physician');
        $iso->logCase([
            'person_id'            => $this->student1Id,
            'condition_code'       => 'influenza',
            'isolation_start_date' => $today,
            'isolation_days'       => 5,
        ], $this->physicianUserId, 'clinic_physician');

        self::assertEmpty($iso->anonymizedThresholdAlerts(14, 2));

        // Second distinct student crosses threshold >= 2 and triggers anonymized alert + workflow notification.
        $encService = new EncounterService(db: $this->db);
        $started = $encService->startEncounter($this->student2Id, $this->physicianUserId, null, null, 'Fever & cough');
        $encId = (int) $started['encounter']['id'];

        $linkedCase = null;
        $encService->completeEncounter(
            $encId,
            'sent_home_isolation',
            recordedByUserId: $this->physicianUserId,
            withinTransaction: static function (array $locked) use ($iso, $encId, $today, &$linkedCase): void {
                $linkedCase = $iso->logCase([
                    'person_id'            => (int) $locked['person_id'],
                    'encounter_id'         => $encId,
                    'condition_code'       => 'influenza',
                    'isolation_start_date' => $today,
                    'isolation_days'       => 5,
                ], (int) $locked['attending_user_id'], 'clinic_physician');
            }
        );
        self::assertNotNull($linkedCase);
        self::assertSame($encId, (int) $linkedCase['encounter_id']);

        $alerts = $iso->anonymizedThresholdAlerts(14, 2);
        self::assertCount(1, $alerts);
        self::assertSame('influenza', $alerts[0]['condition_code']);
        self::assertSame(2, $alerts[0]['case_count']);

        // Workflow notifications recorded for both threshold and cleared event.
        if (WorkflowNotifications::available($this->db)) {
            $events = $this->db->table('workflow_events')
                ->where('branch_id', $this->tenantId)
                ->whereIn('event_kind', ['clinic_isolation_threshold', 'clinic_isolation_cleared'])
                ->get()->getResultArray();
            $kinds = array_column($events, 'event_kind');
            self::assertContains('clinic_isolation_threshold', $kinds);
            self::assertContains('clinic_isolation_cleared', $kinds);
        }

        // Queue Board attaches active_isolation warning metadata for queued patients.
        $queueService = new QueueService(db: $this->db);
        $queueService->enqueueWalkIn('clinic', $this->student2Id, 'routine', $today);
        $board = $queueService->getBoardSummary('clinic', $today);
        self::assertNotEmpty($board['waiting']);
        self::assertNotNull($board['waiting'][0]['active_isolation'] ?? null);
        self::assertSame('active_isolation', $board['waiting'][0]['active_isolation']['clearance_status']);

        // Roster search & pagination keep calendarCases full.
        $searchRes = $iso->listing(['month' => substr($today, 0, 7), 'q' => 'Torres', 'per_page' => 20]);
        self::assertCount(1, $searchRes['cases']);
        self::assertSame('Torres', $searchRes['cases'][0]['last_name']);
        self::assertSame(1, $searchRes['pagination']['filtered']);
        self::assertGreaterThanOrEqual(2, $searchRes['pagination']['total']);
    }
}
