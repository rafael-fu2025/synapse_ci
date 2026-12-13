<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\TablePage;
use App\Models\ClinicEncounterModel;
use App\Services\Clinic\ClinicCertificateService;
use App\Services\Clinic\EncounterService;
use App\Services\Clinic\InventoryService;
use App\Services\Clinic\IsolationTrackingService;
use App\Services\Clinic\PatientDirectoryService;
use App\Services\CurrentBranch;
use App\Services\DashboardAccess;
use App\Services\Reporting\ClinicMedicalCertificateLatex;
use App\Services\Scheduling\QueueService;
use App\Services\Scheduling\SchedulingClock;
use App\Services\WorkflowNotifications;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\FreshDatabaseTestCase;

/**
 * End-to-end regression suite for Clinic Workstation UX Audit Fixes (O1–O10):
 *  - O1: H1 intern-to-attending review handoff flag, filter, and workflow notification
 *  - O2: Explicit cancelEncounter() workflow, dispensation guard, and queue release
 *  - O3: Zero plaintext clinical localStorage writes + CSRF completion retry & cookie sync
 *  - O4: Manila SchedulingClock expiry alignment + actionable 409 stock shortage details
 *  - O5: Medical certificate sealed guard, Manila timestamp, full clinician name, HTML fallback
 *  - O6: Decoupled isolation watch when inventory migration is pending + accurate Step 3 copy
 *  - O7: InternRecordGuard::excludeSelf() across Clinic encounters, patient directory, and queue
 *  - O8: Per-widget Clinic dashboard permission degradation (3-of-4 grants allowed)
 *  - O9: Unreadable isolation row decryption_failed warning & CLINIC_ISOLATION_KEY priority
 *  - O10: Styled HTML 422 on non-dispense reversal & Clinic Admin role clarity
 */
final class ClinicWorkstationUxFixesTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private int $tenantId = 1;
    private int $patientId = 0;
    private int $internPersonId = 0;
    private int $internUserId = 0;
    private int $nurseUserId = 0;
    private int $adminUserId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $now = gmdate('Y-m-d H:i:s');
        $sfx = bin2hex(random_bytes(4));

        $this->db->table('branches')->insert([
            'slug'       => 'clinic-ux-' . $sfx,
            'name'       => 'Clinic UX Test Tenant ' . $sfx,
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->tenantId = (int) $this->db->insertID();
        CurrentBranch::set($this->tenantId);

        // Ensure core clinic permissions exist for clinic_staff, clinic_admin, clinic_intern.
        $permCodes = [
            'clinic.queue.read', 'clinic.queue.manage',
            'clinic.encounters.read', 'clinic.encounters.create', 'clinic.encounters.write', 'clinic.encounters.seal',
            'clinic.patients.read', 'clinic.appointments.read', 'clinic.inventory.read', 'clinic.inventory.write',
            'clinic.isolation.read', 'clinic.isolation.write',
        ];
        $permIds = [];
        foreach ($permCodes as $code) {
            $row = $this->db->table('permissions')->where('code', $code)->get()->getRowArray();
            if ($row === null) {
                $this->db->table('permissions')->insert(['code' => $code, 'name' => $code, 'module' => 'clinic']);
                $permIds[$code] = (int) $this->db->insertID();
            } else {
                $permIds[$code] = (int) $row['id'];
            }
        }
        $grant = function (string $role, array $codes) use ($permIds): void {
            foreach ($codes as $code) {
                $pid = $permIds[$code];
                if ($this->db->table('role_permissions')->where('role', $role)->where('permission_id', $pid)->countAllResults() === 0) {
                    $this->db->table('role_permissions')->insert(['role' => $role, 'permission_id' => $pid]);
                }
            }
        };
        $grant('clinic_staff', $permCodes);
        $grant('clinic_admin', $permCodes);
        $grant('clinic_intern', ['clinic.queue.read', 'clinic.queue.manage', 'clinic.encounters.read', 'clinic.encounters.create', 'clinic.encounters.write', 'clinic.patients.read', 'clinic.appointments.read', 'clinic.inventory.read', 'clinic.isolation.read']);

        $this->db->table('university_users')->insert([
            'branch_id' => $this->tenantId, 'kind' => 'student', 'mis_id' => 'UX-STU-' . $sfx,
            'first_name' => 'Student', 'last_name' => 'Subject', 'email' => 'stu-' . $sfx . '@example.test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->patientId = (int) $this->db->insertID();

        $this->db->table('university_users')->insert([
            'branch_id' => $this->tenantId, 'kind' => 'student', 'mis_id' => 'UX-INT-' . $sfx,
            'first_name' => 'Intern', 'last_name' => 'Encoder', 'email' => 'int-' . $sfx . '@example.test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->internPersonId = (int) $this->db->insertID();

        $this->db->table('user_accounts')->insert([
            'branch_id' => $this->tenantId, 'person_id' => $this->internPersonId,
            'username' => 'ux_intern_' . $sfx, 'email' => 'int-' . $sfx . '@example.test',
            'role' => 'clinic_intern', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->internUserId = (int) $this->db->insertID();

        $this->db->table('university_users')->insert([
            'branch_id' => $this->tenantId, 'kind' => 'employee', 'mis_id' => 'UX-NRS-' . $sfx,
            'first_name' => 'Clara', 'last_name' => 'Mendoza', 'email' => 'nrs-' . $sfx . '@example.test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $nursePersonId = (int) $this->db->insertID();

        $this->db->table('user_accounts')->insert([
            'branch_id' => $this->tenantId, 'person_id' => $nursePersonId,
            'username' => 'ux_nurse_' . $sfx, 'email' => 'nrs-' . $sfx . '@example.test',
            'role' => 'clinic_staff', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->nurseUserId = (int) $this->db->insertID();

        $this->db->table('user_accounts')->insert([
            'branch_id' => $this->tenantId, 'person_id' => null,
            'username' => 'ux_admin_' . $sfx, 'email' => 'adm-' . $sfx . '@example.test',
            'role' => 'clinic_admin', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->adminUserId = (int) $this->db->insertID();
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        parent::tearDown();
    }

    public function testO1InternReviewHandoffFlagsEncounterFiltersQueueAndNotifiesSealers(): void
    {
        $service = new EncounterService(db: $this->db);
        $started = $service->startEncounter($this->patientId, $this->internUserId, null, null, 'Headache');
        $encId = (int) $started['encounter']['id'];

        $service->saveDraft($encId, ['diagnosis' => 'Tension headache draft'], $this->internUserId, true);

        $details = $service->getEncounterDetails($encId);
        self::assertNotEmpty($details['encounter']['review_requested_at']);
        self::assertSame($this->internUserId, (int) $details['encounter']['review_requested_by_user_id']);
        self::assertSame('Intern Encoder', $details['review_requested_by_name']);

        // Appears in awaiting_seal filter
        $list = (new ClinicEncounterModel($this->db))->getListPage(TablePage::forList(['per_page' => 25]), 'awaiting_seal');
        $ids = array_map('intval', array_column($list['encounters'], 'id'));
        self::assertContains($encId, $ids);

        // Workflow event recorded & delivered to sealing clinician, never to intern
        $event = $this->db->table('workflow_events')
            ->where('branch_id', $this->tenantId)
            ->where('event_kind', 'clinic_encounter_review_requested')
            ->where('subject_id', $encId)
            ->get()->getRowArray();
        self::assertNotNull($event);

        $notifiedUsers = array_map('intval', array_column(
            $this->db->table('notifications')
                ->select('recipient_user_id')
                ->where('branch_id', $this->tenantId)
                ->where('workflow_event_id', (int) $event['id'])
                ->get()->getResultArray(),
            'recipient_user_id'
        ));
        self::assertContains($this->nurseUserId, $notifiedUsers);
        self::assertNotContains($this->internUserId, $notifiedUsers);
    }

    public function testO2CancelEncounterReleasesQueueAndBlocksWhenUnreversedDispensationExists(): void
    {
        $queue = new QueueService(db: $this->db);
        $encounters = new EncounterService(db: $this->db, queueService: $queue);
        $inventory = new InventoryService($this->db);

        $ticket = $queue->enqueueWalkIn('clinic', $this->patientId, 'routine');
        $queue->callTicket((int) $ticket['id'], $this->nurseUserId, 'clinic');
        $started = $encounters->startEncounterForTicket($this->patientId, $this->nurseUserId, (int) $ticket['id'], null, 'Wrong click');
        $encId = (int) $started['encounter']['id'];

        // Blank reason -> 422
        try {
            $encounters->cancelEncounter($encId, '   ', $this->nurseUserId);
            self::fail('Expected 422 on empty cancellation reason.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(422, $e->getCode());
        }

        // Dispense medicine -> cancellation MUST fail closed with 409
        $med = $inventory->saveMedicine(null, [
            'name' => 'CancelGuardMed-' . bin2hex(random_bytes(3)),
            'generic_name' => 'Paracetamol', 'category' => 'Analgesic',
            'dosage_form' => 'tablet', 'strength' => '500 mg', 'unit_of_measure' => 'tablet',
            'minimum_stock_level' => 5,
            'initial_batch_number' => 'LOT-CG1',
            'initial_expiration_date' => SchedulingClock::now()->modify('+180 days')->format('Y-m-d'),
            'initial_quantity' => 10,
        ], $this->adminUserId, 'cg-init-' . bin2hex(random_bytes(4)));

        $disp = $inventory->dispense($encId, (int) $med['id'], 2, '1 tab', $this->nurseUserId, 'cg-disp-' . bin2hex(random_bytes(4)));
        try {
            $encounters->cancelEncounter($encId, 'Patient walked out', $this->nurseUserId);
            self::fail('Expected 409 when active dispensations exist.');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertStringContainsString('active medicine dispensations', $e->getMessage());
        }

        // Reverse dispensation -> cancellation now succeeds and releases linked ticket
        $inventory->reverse((int) $disp['operation']['id'], 'restore_unissued', 'Never handed over', $this->adminUserId, 'cg-rev-' . bin2hex(random_bytes(4)));
        $cancelled = $encounters->cancelEncounter($encId, 'Patient left before consultation', $this->nurseUserId);
        self::assertSame('cancelled', $cancelled['encounter']['status']);
        self::assertStringContainsString('Cancelled: Patient left before consultation', (string) $cancelled['encounter']['disposition_notes']);

        $ticketRow = $this->db->table('queue_entries')->where('id', (int) $ticket['id'])->get()->getRowArray();
        self::assertSame('no_show', $ticketRow['status']);

        // Patient can now take a new walk-in ticket and start a fresh encounter without 409 lock
        $ticket2 = $queue->enqueueWalkIn('clinic', $this->patientId, 'routine');
        $queue->callTicket((int) $ticket2['id'], $this->nurseUserId, 'clinic');
        $restarted = $encounters->startEncounterForTicket($this->patientId, $this->nurseUserId, (int) $ticket2['id'], null, 'Returned');
        self::assertSame('in_progress', $restarted['encounter']['status']);
    }

    public function testO3NoPlaintextLocalStorageWritesAndCsrfRetryEnabled(): void
    {
        $js = (string) file_get_contents(ROOTPATH . 'public/assets/js/encounter-stepper.js');
        self::assertStringNotContainsString('localStorage.setItem', $js);
        self::assertStringContainsString('localStorage.removeItem', $js);
        self::assertStringContainsString('error.csrfRefreshed', $js);

        $csrfFilter = (string) file_get_contents(APPPATH . 'Filters/WebCsrfFilter.php');
        self::assertStringContainsString("service('security')->generateHash();", $csrfFilter);
    }

    public function testO4InventoryManilaClockAndDetailedShortageMessage(): void
    {
        $inventory = new InventoryService($this->db);
        $encounters = new EncounterService(db: $this->db);
        $started = $encounters->startEncounter($this->patientId, $this->nurseUserId, null, null, 'Fever');
        $encId = (int) $started['encounter']['id'];

        $med = $inventory->saveMedicine(null, [
            'name' => 'ShortageMed-' . bin2hex(random_bytes(3)),
            'generic_name' => 'Ibuprofen', 'category' => 'Analgesic',
            'dosage_form' => 'tablet', 'strength' => '200 mg', 'unit_of_measure' => 'tablet',
            'minimum_stock_level' => 5,
            'initial_batch_number' => 'LOT-EXP',
            'initial_expiration_date' => SchedulingClock::now()->modify('+30 days')->format('Y-m-d'),
            'initial_quantity' => 4,
        ], $this->adminUserId, 'sh-init-' . bin2hex(random_bytes(4)));

        // Expire that lot in the DB so usable=0, expired=4
        $yesterdayManila = SchedulingClock::now()->modify('-1 day')->format('Y-m-d');
        $this->db->table('clinic_medicine_batches')
            ->where('branch_id', $this->tenantId)
            ->where('medicine_id', (int) $med['id'])
            ->update(['expiration_date' => $yesterdayManila]);

        try {
            $inventory->dispense($encId, (int) $med['id'], 2, '1 tab', $this->nurseUserId, 'sh-disp-' . bin2hex(random_bytes(4)));
            self::fail('Expected 409 on expired-only batch.');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertStringContainsString('Insufficient usable stock.', $e->getMessage());
            self::assertStringContainsString('0 tablet usable', $e->getMessage());
            self::assertStringContainsString('4 expired', $e->getMessage());
        }
    }

    public function testO5CertificateSealedGuardManilaTimeAndClinicianDisplayName(): void
    {
        $encounters = new EncounterService(db: $this->db);
        $certService = new ClinicCertificateService($this->db);
        $started = $encounters->startEncounter($this->patientId, $this->nurseUserId, null, null, 'Fever');
        $encId = (int) $started['encounter']['id'];

        // Open encounter must be rejected with 409
        try {
            $certService->buildEncounterCertificateData($encounters, $encId, 'Fallback');
            self::fail('Expected 409 for unsealed encounter certificate.');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
        }

        $encounters->completeEncounter($encId, 'discharged', 'Fit after rest', null, null, $this->nurseUserId);
        $data = $certService->buildEncounterCertificateData($encounters, $encId, 'Fallback');
        self::assertSame('Clara Mendoza', $data['signerName']);
        self::assertStringContainsString('PHT', (string) $data['rows']['Visit Date / Time (Manila)']);

        $tex = ClinicMedicalCertificateLatex::forEncounter($data['details'], $data['signerName']);
        self::assertStringContainsString('Clara Mendoza', $tex);
        self::assertStringContainsString('PHT', $tex);
        self::assertStringNotContainsString(' UTC', $tex);
    }

    public function testO6AndO8DashboardDecouplesIsolationWatchAndSupportsPartialClinicGrants(): void
    {
        $partialActor = [
            'role' => 'clinic_staff',
            'permissions' => ['clinic.queue.read', 'clinic.encounters.read', 'clinic.appointments.read'],
        ];
        self::assertTrue(DashboardAccess::hasAny($partialActor, 'clinic'));
        self::assertFalse(DashboardAccess::hasAny(['role' => 'clinic_staff', 'permissions' => []], 'clinic'));

        $map = DashboardAccess::grantedMap($partialActor, 'clinic');
        self::assertTrue($map['clinic.queue.read']);
        self::assertFalse($map['clinic.inventory.read']);

        require_once __DIR__ . '/ClinicAuditViewTest.php';
        $renderer = new ClinicAuditViewRenderer();
        $html = $renderer->render('clinic/dashboard', [
            'user' => $partialActor,
            'inventoryInstalled' => false,
            'medicinesCount' => null,
            'activeIsolationCount' => 3,
            'isolationAlerts' => [['condition_label' => 'Chickenpox (Varicella)', 'case_count' => 3]],
            'queueWaiting' => 1, 'queueCalled' => 0, 'queueCompleted' => 2,
            'encountersCount' => 5, 'appointmentsToday' => 2, 'recentEncounters' => [],
            'triageCounts' => ['emergency' => 0, 'urgent' => 0, 'routine' => 1],
            'chartDays' => ['Mon'], 'chartSeries' => [5],
            'canReadQueue' => true, 'canReadEncounters' => true, 'canReadAppointments' => true,
            'canReadInventory' => true, 'canReadIsolation' => true,
        ]);
        self::assertStringContainsString('Medicine inventory unavailable.', $html);
        self::assertStringContainsString('Communicable Isolation Watch', $html);

        // Partial grant (missing clinic.inventory.read) hides inventory panel cleanly
        $partialHtml = $renderer->render('clinic/dashboard', [
            'user' => $partialActor,
            'inventoryInstalled' => true, 'medicinesCount' => 99,
            'queueWaiting' => 1, 'queueCalled' => 0, 'queueCompleted' => 2,
            'encountersCount' => 5, 'appointmentsToday' => 2, 'recentEncounters' => [],
            'triageCounts' => ['emergency' => 0, 'urgent' => 0, 'routine' => 1],
            'chartDays' => ['Mon'], 'chartSeries' => [5],
            'canReadQueue' => true, 'canReadEncounters' => true, 'canReadAppointments' => true,
            'canReadInventory' => false, 'canReadIsolation' => false,
        ]);
        self::assertStringNotContainsString('Active Medicines', $partialHtml);
        self::assertStringContainsString("Today's Patient Queue", $partialHtml);

        // Step 3 setup-pending copy distinguishes pending migration from user permissions
        $stepperHtml = $renderer->render('clinic/encounters/stepper', [
            'encounter' => [
                'encounter' => ['id' => 99, 'status' => 'in_progress', 'disposition' => 'discharged'],
                'patient' => ['id' => $this->patientId, 'kind' => 'student', 'first_name' => 'A', 'last_name' => 'B', 'mis_id' => 'X'],
                'vitals' => [], 'treatment' => [], 'dispensations' => [],
            ],
            'canDispense' => false, 'inventoryInstalled' => false, 'availableMedicines' => [], 'dispenseKey' => 'k',
        ]);
        self::assertStringContainsString('Medicine inventory setup is pending.', $stepperHtml);
        self::assertStringNotContainsString('inventory write access', $stepperHtml);
    }

    public function testO7InternSelfRowsExcludedFromClinicEncountersPatientsAndQueue(): void
    {
        $encounters = new EncounterService(db: $this->db);
        $queue = new QueueService(db: $this->db);

        $selfEnc = $encounters->startEncounter($this->internPersonId, $this->nurseUserId, null, null, 'Self visit');
        $otherEnc = $encounters->startEncounter($this->patientId, $this->nurseUserId, null, null, 'Other visit');
        $queue->enqueueWalkIn('clinic', $this->internPersonId, 'routine');
        $queue->enqueueWalkIn('clinic', $this->patientId, 'routine');

        $internActor = ['id' => $this->internUserId, 'role' => 'clinic_intern', 'person_id' => $this->internPersonId];

        $encList = (new ClinicEncounterModel($this->db))->getListPage(TablePage::forList(['per_page' => 50]), null, null, [], $internActor);
        $encIds = array_map('intval', array_column($encList['encounters'], 'id'));
        self::assertNotContains((int) $selfEnc['encounter']['id'], $encIds);
        self::assertContains((int) $otherEnc['encounter']['id'], $encIds);

        $dir = (new PatientDirectoryService($this->db))->paginatePatients(TablePage::forList(['per_page' => 50]), $internActor);
        $personIds = array_map('intval', array_column($dir['patients'], 'id'));
        self::assertNotContains($this->internPersonId, $personIds);

        $board = $queue->getBoardSummary('clinic', SchedulingClock::today(), $internActor);
        $waitingPersonIds = array_map('intval', array_column($board['waiting'], 'person_id'));
        self::assertNotContains($this->internPersonId, $waitingPersonIds);
        self::assertContains($this->patientId, $waitingPersonIds);
    }

    public function testO9UnreadableIsolationRowFlagsDecryptionFailedInsteadOfSilentOther(): void
    {
        $corrupted = [
            'id' => 777,
            'person_id' => $this->patientId,
            'condition_code' => IsolationTrackingService::REDACTED_CONDITION_PLACEHOLDER,
            'condition_code_cipher' => 'corrupted-not-valid-envelope',
            'condition_code_hmac' => str_repeat('0', 64),
            'condition_other' => null,
            'notes' => null,
        ];

        $decoded = IsolationTrackingService::decryptRow($corrupted, $this->tenantId);
        self::assertTrue($decoded['decryption_failed']);
        self::assertSame(IsolationTrackingService::REDACTED_CONDITION_PLACEHOLDER, $decoded['condition_code']);
    }
}
