<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Services\Api\ApiContext;
use App\Services\Api\TokenService;
use App\Services\AuthenticatedUser;
use App\Services\Clinic\EncounterService;
use App\Services\CurrentTenant;
use App\Services\Guidance\GuidanceActivationGateService;
use App\Services\Guidance\GuidanceCallSlipService;
use App\Services\Guidance\GuidanceFormDefinitionService;
use App\Services\Guidance\GuidanceIntakeService;
use App\Services\Guidance\GuidanceMobileContractService;
use App\Services\Guidance\GuidanceSafetyService;
use App\Services\NotificationService;
use App\Services\Referrals\ReferralService;
use App\Services\Scheduling\QueueService;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Tests\Support\FreshDatabaseTestCase;

/**
 * End-to-end MySQL verification for P1–P6 Clinic -> Guidance journey fixes:
 * - P1: Call Slip in-app bell notification + portal neutral referral visibility
 * - P2: Bridged Guidance Intake transitions (receive, triage, decline, link-case, close)
 *       syncing back to referrals without leaking confidential decline prose
 * - P3: Crisis safety escalation recording + immediate supervisor bell notification
 * - P4: Mobile /api/v1/guidance/dashboard neutral referrals array
 * - P5: Atomic Clinic encounter completion + Guidance referral creation rollback on failure
 * - P6: Queue skip and no-show student notifications
 */
final class ClinicGuidanceJourneyDbTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';
    protected $seed = PermissionsAndRolesSeeder::class;

    private string $suffix;
    private array $clinicStaff;
    private array $counselor;
    private array $supervisor;
    private array $studentUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = Database::connect();
        $this->suffix = bin2hex(random_bytes(4));
        CurrentTenant::set(1);
        ApiContext::clear();
        $_SESSION = [];

        (new GuidanceFormDefinitionService())->syncManifestToDatabase(1);

        $this->clinicStaff = $this->createActor('clstaff', 'clinic_staff');
        $this->counselor   = $this->createActor('gccoun', 'counsellor', 'licensed_counselor');
        $this->supervisor  = $this->createActor('gcsup', 'guidance_supervisor', 'guidance_supervisor');
        $this->studentUser = $this->createActor('stujrn', 'student');
    }

    protected function tearDown(): void
    {
        ApiContext::clear();
        $_SESSION = [];
        CurrentTenant::reset();
        parent::tearDown();
    }

    public function testBridgedIntakeDeclineAndLinkCaseSyncBackToClinicReferralsWithoutLeakingNotes(): void
    {
        $refSvc = new ReferralService(db: $this->db);
        $intakeSvc = new GuidanceIntakeService(db: $this->db);

        // 1. Clinic creates referral #1 (will be declined via bridged Guidance Intake)
        $ref1 = $refSvc->createReferral([
            'workstation'        => 'clinic',
            'issuer_user_id'     => (int) $this->clinicStaff['id'],
            'patient_person_id'  => (int) $this->studentUser['person_id'],
            'priority'           => 'urgent',
            'reason_code'        => 'anxiety_stress',
            'reason_description' => 'Student reported persistent stress symptoms during clinic visit.',
        ], $this->clinicStaff);

        $bridged1 = $intakeSvc->bridgeClinicReferral((int) $ref1['id'], $this->counselor);
        $intakeSvc->receiveReferral((int) $bridged1['id'], $this->counselor);

        $afterReceive = $this->db->table('referrals')->where('id', (int) $ref1['id'])->get()->getRowArray();
        self::assertSame('acknowledged', $afterReceive['status']);

        $intakeSvc->triageReferral((int) $bridged1['id'], 'urgent', 'Private clinical triage note', $this->counselor);
        $afterTriage = $this->db->table('referrals')->where('id', (int) $ref1['id'])->get()->getRowArray();
        self::assertSame('under_review', $afterTriage['status']);

        $secretDeclineReason = 'CONFIDENTIAL_DECLINE_RATIONALE_' . $this->suffix;
        $intakeSvc->declineReferral((int) $bridged1['id'], $secretDeclineReason, $this->counselor);

        $afterDecline = $this->db->table('referrals')->where('id', (int) $ref1['id'])->get()->getRowArray();
        self::assertSame('declined', $afterDecline['status']);
        self::assertNotNull($afterDecline['closed_at']);

        // Clinic issuer receives workflow_alert notification with zero decline_reason leak
        ApiContext::set($this->clinicStaff, 'test-hash');
        $clinicInbox = (new NotificationService())->ownInbox();
        ApiContext::clear();
        $titles = array_column($clinicInbox['items'], 'title');
        self::assertContains('Referral declined', $titles);
        self::assertStringNotContainsString($secretDeclineReason, json_encode($clinicInbox));

        // 2. Clinic creates referral #2 (bridged -> linkToCase -> close)
        $ref2 = $refSvc->createReferral([
            'workstation'        => 'clinic',
            'issuer_user_id'     => (int) $this->clinicStaff['id'],
            'patient_person_id'  => (int) $this->studentUser['person_id'],
            'priority'           => 'routine',
            'reason_code'        => 'anxiety_stress',
            'reason_description' => 'Follow-up emotional support requested.',
        ], $this->clinicStaff);

        $bridged2 = $intakeSvc->bridgeClinicReferral((int) $ref2['id'], $this->counselor);
        $linked = $intakeSvc->linkToCase((int) $bridged2['id'], null, $this->counselor);
        self::assertGreaterThan(0, (int) ($linked['linked_case_id'] ?? 0));

        $afterLink = $this->db->table('referrals')->where('id', (int) $ref2['id'])->get()->getRowArray();
        self::assertSame('converted_to_case', $afterLink['status']);
        self::assertSame((int) $linked['linked_case_id'], (int) $afterLink['target_case_id']);

        $intakeSvc->closeReferral((int) $bridged2['id'], 'Completed intake cycle', $this->counselor);
        $afterClose = $this->db->table('referrals')->where('id', (int) $ref2['id'])->get()->getRowArray();
        self::assertSame('closed', $afterClose['status']);
    }

    public function testCrisisSafetyEscalationNotifiesInternalGuidanceSupervisor(): void
    {
        $intakeSvc = new GuidanceIntakeService(db: $this->db);
        $safetySvc = new GuidanceSafetyService(db: $this->db);

        // Enable SOP gate so escalation is permitted
        $gateExists = $this->db->table('guidance_activation_gates')
            ->where('tenant_id', 1)
            ->where('gate_key', GuidanceActivationGateService::GATE_SAFETY_ESCALATION_SOP)
            ->countAllResults() > 0;
        if ($gateExists) {
            $this->db->table('guidance_activation_gates')
                ->where('tenant_id', 1)
                ->where('gate_key', GuidanceActivationGateService::GATE_SAFETY_ESCALATION_SOP)
                ->update(['is_enabled' => 1, 'approved_at' => date('Y-m-d H:i:s')]);
        } else {
            $this->db->table('guidance_activation_gates')->insert([
                'tenant_id'              => 1,
                'gate_key'               => GuidanceActivationGateService::GATE_SAFETY_ESCALATION_SOP,
                'is_enabled'             => 1,
                'recorded_signoffs_json' => '{}',
                'approved_at'            => date('Y-m-d H:i:s'),
                'created_at'             => date('Y-m-d H:i:s'),
                'updated_at'             => date('Y-m-d H:i:s'),
            ]);
        }

        $ref = (new ReferralService(db: $this->db))->createReferral([
            'workstation'        => 'clinic',
            'issuer_user_id'     => (int) $this->clinicStaff['id'],
            'patient_person_id'  => (int) $this->studentUser['person_id'],
            'priority'           => 'crisis',
            'reason_code'        => 'anxiety_stress',
            'reason_description' => 'Immediate safety review requested.',
        ], $this->clinicStaff);
        $bridged = $intakeSvc->bridgeClinicReferral((int) $ref['id'], $this->counselor);

        $assessment = $safetySvc->recordSafetyAssessment(
            personId: (int) $this->studentUser['person_id'],
            riskLevel: 'high',
            selfHarm: true,
            harmToOthers: false,
            indicators: ['acute_distress'],
            immediateActions: 'Maintained safe supervision.',
            safetyPlan: 'Escalate to crisis team.',
            intakeReferralId: (int) $bridged['id'],
            actor: $this->counselor
        );

        $escalation = $safetySvc->recordEscalation(
            (int) $assessment['id'],
            'internal_crisis_team',
            'Guidance Supervisor On Duty',
            'CONFIDENTIAL_CRISIS_SUMMARY_' . $this->suffix,
            $this->counselor
        );
        self::assertGreaterThan(0, (int) $escalation['id']);

        // Supervisor receives immediate bell alert with neutral copy (no summary_notes plaintext)
        ApiContext::set($this->supervisor, 'test-hash');
        $supInbox = (new NotificationService())->ownInbox();
        ApiContext::clear();
        $titles = array_column($supInbox['items'], 'title');
        self::assertContains('Crisis safety escalation logged', $titles);
        self::assertStringNotContainsString('CONFIDENTIAL_CRISIS_SUMMARY', json_encode($supInbox));
    }

    public function testCallSlipIssuesInAppBellWithMobileDeepLinkAndMobileDashboardIncludesNeutralReferrals(): void
    {
        // Create a Clinic -> Guidance referral so student dashboard exposes neutral referral status
        $ref = (new ReferralService(db: $this->db))->createReferral([
            'workstation'        => 'clinic',
            'issuer_user_id'     => (int) $this->clinicStaff['id'],
            'patient_person_id'  => (int) $this->studentUser['person_id'],
            'priority'           => 'routine',
            'reason_code'        => 'anxiety_stress',
            'reason_description' => 'PRIVATE_CLINIC_HANDOFF_TEXT',
        ], $this->clinicStaff);

        $slip = (new GuidanceCallSlipService(db: $this->db))->issueCallSlip([
            'person_id' => (int) $this->studentUser['person_id'],
            'call_date' => date('Y-m-d', strtotime('+1 day')),
            'call_time' => '10:00',
            'purpose'   => 'personal_counseling',
            'actor'     => $this->counselor,
        ], 1);

        // Student inbox has clickable Call Slip bell notice with mobile call_slip target
        ApiContext::set($this->studentUser, 'test-hash');
        $inbox = (new NotificationService())->ownInbox();
        ApiContext::clear();
        $callSlipNotices = array_values(array_filter(
            $inbox['items'],
            static fn (array $item): bool => ($item['title'] ?? '') === 'Guidance Call Slip'
        ));
        self::assertCount(1, $callSlipNotices);
        self::assertSame(['kind' => 'call_slip', 'id' => (int) $slip['id']], $callSlipNotices[0]['target']);
        self::assertStringContainsString('portal/call-slips', (string) $callSlipNotices[0]['url']);

        // Mobile dashboard contract includes call_slips AND neutral referrals without clinical fields
        $payload = (new GuidanceMobileContractService(db: $this->db))->getStudentDashboardPayload(
            (int) $this->studentUser['person_id'],
            1,
            $this->studentUser
        );
        self::assertNotEmpty($payload['call_slips']);
        self::assertNotEmpty($payload['referrals']);
        self::assertSame($ref['referral_code'], $payload['referrals'][0]['referral_code']);
        self::assertArrayNotHasKey('reason_description', $payload['referrals'][0]);
        self::assertArrayNotHasKey('reason_code', $payload['referrals'][0]);
        self::assertStringNotContainsString('PRIVATE_CLINIC_HANDOFF_TEXT', json_encode($payload));
    }

    public function testAtomicEncounterCompletionRollsBackWhenWithinTransactionReferralFails(): void
    {
        $encSvc = new EncounterService(db: $this->db);
        $started = $encSvc->startEncounter(
            (int) $this->studentUser['person_id'],
            (int) $this->clinicStaff['id'],
            null,
            null,
            'Stress headache'
        );
        $encId = (int) $started['encounter']['id'];

        $threw = false;
        try {
            $encSvc->completeEncounter(
                $encId,
                'referred_to_guidance',
                recordedByUserId: (int) $this->clinicStaff['id'],
                withinTransaction: static function (): void {
                    throw new \RuntimeException('Simulated referral creation fault', 500);
                }
            );
        } catch (\RuntimeException $e) {
            $threw = true;
        }

        self::assertTrue($threw);
        $row = $this->db->table('clinic_encounters')->where('id', $encId)->get()->getRowArray();
        self::assertSame('in_progress', $row['status'], 'Encounter must roll back if linked referral fails.');
    }

    public function testQueueSkipAndNoShowEmitStudentNotifications(): void
    {
        // Isolate from any waiting tickets left by earlier suites sharing a disposable schema.
        $this->db->table('queue_entries')
            ->where('tenant_id', 1)
            ->where('unit', 'clinic')
            ->where('status', 'waiting')
            ->update(['status' => 'done']);

        $queueSvc = new QueueService(db: $this->db);
        $ticket = $queueSvc->enqueueWalkIn('clinic', (int) $this->studentUser['person_id'], 'routine');
        $called = $queueSvc->callNext('clinic', (int) $this->clinicStaff['id']);
        self::assertSame((int) $ticket['id'], (int) $called['id']);

        $skipped = $queueSvc->skipTicket((int) $ticket['id'], 15, 'clinic');
        self::assertSame('skipped', $skipped['status']);

        ApiContext::set($this->studentUser, 'test-hash');
        $inboxAfterSkip = (new NotificationService())->ownInbox();
        ApiContext::clear();
        self::assertContains('Queue ticket on hold', array_column($inboxAfterSkip['items'], 'title'));

        $noShow = $queueSvc->markNoShow('clinic', (int) $ticket['id'], $this->clinicStaff);
        self::assertSame('no_show', $noShow['status']);

        ApiContext::set($this->studentUser, 'test-hash');
        $inboxAfterNoShow = (new NotificationService())->ownInbox();
        ApiContext::clear();
        self::assertContains('Queue ticket marked no-show', array_column($inboxAfterNoShow['items'], 'title'));
    }

    private function createActor(string $prefix, string $role, ?string $practitionerTier = null): array
    {
        $now = date('Y-m-d H:i:s');
        $misId = strtoupper($prefix) . '-' . $this->suffix;
        $kind = $role === 'student' ? 'student' : 'employee';

        $this->db->table('people')->insert([
            'tenant_id'  => 1,
            'mis_id'     => $misId,
            'first_name' => ucfirst($prefix),
            'last_name'  => 'Tester',
            'kind'       => $kind,
            'email'      => $prefix . '.' . $this->suffix . '@foundationu.edu.ph',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $personId = (int) $this->db->insertID();

        if ($kind === 'student') {
            $this->db->table('student_profiles')->insert([
                'tenant_id'  => 1,
                'person_id'  => $personId,
                'program'    => 'BS Computer Science',
                'year_level' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $username = $prefix . '_' . $this->suffix;
        $this->db->table('users')->insert([
            'tenant_id'     => 1,
            'person_id'     => $personId,
            'username'      => $username,
            'password_hash' => password_hash('SecretPass123!', PASSWORD_BCRYPT),
            'role'          => $role,
            'status'        => 'active',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $userId = (int) $this->db->insertID();

        if ($practitionerTier !== null) {
            $this->db->table('guidance_practitioner_profiles')->insert([
                'tenant_id'             => 1,
                'person_id'             => $personId,
                'user_id'               => $userId,
                'credential_tier'       => $practitionerTier,
                'license_number'        => 'LIC-' . strtoupper($prefix) . '-' . $this->suffix,
                'credential_expiry'     => date('Y-m-d', strtotime('+1 year')),
                'professional_standing' => 'active',
                'service_scope_json'    => json_encode(['counseling', 'psychosocial', 'cosign', 'assessments']),
                'is_active'             => 1,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);
        }

        $fresh = (new AuthenticatedUser())->forIdentity($userId, 1);
        self::assertNotNull($fresh);

        return $fresh;
    }
}
