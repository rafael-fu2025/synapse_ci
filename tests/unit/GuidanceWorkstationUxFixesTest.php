<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\GuidanceGovernanceController;
use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Models\CounsellingCaseModel;
use App\Models\GuidanceEpisodeModel;
use App\Models\GuidancePractitionerProfileModel;
use App\Models\PersonModel;
use App\Models\StudentProfileModel;
use App\Models\UserModel;
use App\Services\AuthenticatedUser;
use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use App\Services\Guidance\FormAttestationService;
use App\Services\Guidance\GuidanceAccessPolicy;
use App\Services\Guidance\GuidanceCallSlipService;
use App\Services\Guidance\GuidanceCaseService;
use App\Services\Guidance\GuidanceClinicalFormService;
use App\Services\Guidance\GuidanceClientDirectoryService;
use App\Services\Guidance\GuidanceEpisodeService;
use App\Services\Guidance\GuidanceFormDefinitionService;
use App\Services\Guidance\GuidanceIntakePayloadCodec;
use App\Services\Guidance\GuidanceIntakeService;
use App\Services\Guidance\GuidanceMobileContractService;
use App\Services\Guidance\GuidanceNoteTooLongException;
use App\Services\Guidance\GuidancePeriodicSummaryService;
use App\Services\Guidance\GuidancePractitionerService;
use App\Services\Guidance\GuidanceSafetyService;
use App\Services\Guidance\GuidanceServiceEvaluationService;
use App\Services\Guidance\GuidanceTransferService;
use App\Services\Guidance\SafetyNarrativeCodec;
use App\Services\Guidance\UnacknowledgedEscalationException;
use App\Libraries\TablePage;
use CodeIgniter\Test\DatabaseTestTrait;
use DomainException;
use Tests\Support\FreshDatabaseTestCase;

/**
 * End-to-end regression suite for Guidance Workstation UX Audit Fixes (G1–G12 + Retired MI cleanup).
 */
final class GuidanceWorkstationUxFixesTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private int $tenantId = 1;
    private int $studentPersonId = 0;
    private int $studentUserId = 0;
    private string $studentMisId = '';
    private int $internPersonId = 0;
    private int $internUserId = 0;
    private int $associateUserId = 0;
    private int $counselorUserId = 0;
    private int $supervisorAUserId = 0;
    private int $supervisorBUserId = 0;
    private int $facultyAUserId = 0;
    private int $facultyBUserId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        AuthenticatedUser::clear();

        $now = gmdate('Y-m-d H:i:s');
        $sfx = bin2hex(random_bytes(4));

        $this->db->table('branches')->insert([
            'slug'       => 'guidance-ux-' . $sfx,
            'name'       => 'Guidance UX Tenant ' . $sfx,
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->tenantId = (int) $this->db->insertID();
        CurrentBranch::set($this->tenantId);

        (new PermissionsAndRolesSeeder(config('Database'), $this->db))->run();
        (new GuidanceFormDefinitionService())->syncManifestToDatabase($this->tenantId);

        $personModel = new PersonModel($this->db);
        $userModel = new UserModel($this->db);
        $studentModel = new StudentProfileModel($this->db);

        // Student subject
        $this->studentMisId = 'GUX-STU-' . strtoupper($sfx);
        $this->studentPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'student',
            'mis_id'     => $this->studentMisId,
            'first_name' => 'Elena',
            'last_name'  => 'Subject',
            'email'      => 'stu-' . $sfx . '@example.test',
        ]);
        $studentModel->insert([
            'branch_id'  => $this->tenantId,
            'person_id'  => $this->studentPersonId,
            'program'    => 'BS Psychology',
            'year_level' => 2,
            'section'    => '2A',
            'department' => 'CAS',
        ]);
        $this->studentUserId = (int) $userModel->insert([
            'branch_id' => $this->tenantId,
            'person_id' => $this->studentPersonId,
            'username'  => 'gux_stu_' . $sfx,
            'email'     => 'stu-' . $sfx . '@example.test',
            'role'      => 'student',
            'status'    => 'active',
        ]);

        // Guidance Intern (also a student)
        $this->internPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'student',
            'mis_id'     => 'GUX-INT-' . strtoupper($sfx),
            'first_name' => 'Marco',
            'last_name'  => 'Intern',
            'email'      => 'int-' . $sfx . '@example.test',
        ]);
        $this->internUserId = (int) $userModel->insert([
            'branch_id' => $this->tenantId,
            'person_id' => $this->internPersonId,
            'username'  => 'gux_int_' . $sfx,
            'email'     => 'int-' . $sfx . '@example.test',
            'role'      => 'guidance_intern',
            'status'    => 'active',
        ]);

        // Associate Counselor
        $assocPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'employee',
            'mis_id'     => 'GUX-ASC-' . strtoupper($sfx),
            'first_name' => 'Ana',
            'last_name'  => 'Associate',
            'email'      => 'asc-' . $sfx . '@example.test',
        ]);
        $this->associateUserId = (int) $userModel->insert([
            'branch_id' => $this->tenantId,
            'person_id' => $assocPersonId,
            'username'  => 'gux_asc_' . $sfx,
            'email'     => 'asc-' . $sfx . '@example.test',
            'role'      => 'counsellor',
            'status'    => 'active',
        ]);

        // Licensed Counselor
        $counPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'employee',
            'mis_id'     => 'GUX-RGC-' . strtoupper($sfx),
            'first_name' => 'Beto',
            'last_name'  => 'Licensed',
            'email'      => 'rgc-' . $sfx . '@example.test',
        ]);
        $this->counselorUserId = (int) $userModel->insert([
            'branch_id' => $this->tenantId,
            'person_id' => $counPersonId,
            'username'  => 'gux_rgc_' . $sfx,
            'email'     => 'rgc-' . $sfx . '@example.test',
            'role'      => 'counsellor',
            'status'    => 'active',
        ]);

        // Supervisor A & Supervisor B
        $supAPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'employee',
            'mis_id'     => 'GUX-SUPA-' . strtoupper($sfx),
            'first_name' => 'Carla',
            'last_name'  => 'SupervisorA',
            'email'      => 'supa-' . $sfx . '@example.test',
        ]);
        $this->supervisorAUserId = (int) $userModel->insert([
            'branch_id' => $this->tenantId,
            'person_id' => $supAPersonId,
            'username'  => 'gux_supa_' . $sfx,
            'email'     => 'supa-' . $sfx . '@example.test',
            'role'      => 'guidance_supervisor',
            'status'    => 'active',
        ]);

        $supBPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'employee',
            'mis_id'     => 'GUX-SUPB-' . strtoupper($sfx),
            'first_name' => 'Dante',
            'last_name'  => 'SupervisorB',
            'email'      => 'supb-' . $sfx . '@example.test',
        ]);
        $this->supervisorBUserId = (int) $userModel->insert([
            'branch_id' => $this->tenantId,
            'person_id' => $supBPersonId,
            'username'  => 'gux_supb_' . $sfx,
            'email'     => 'supb-' . $sfx . '@example.test',
            'role'      => 'guidance_supervisor',
            'status'    => 'active',
        ]);

        // Faculty A & B
        $facAPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'employee',
            'mis_id'     => 'GUX-FACA-' . strtoupper($sfx),
            'first_name' => 'Eva',
            'last_name'  => 'FacultyA',
            'email'      => 'faca-' . $sfx . '@example.test',
        ]);
        $this->facultyAUserId = (int) $userModel->insert([
            'branch_id' => $this->tenantId,
            'person_id' => $facAPersonId,
            'username'  => 'gux_faca_' . $sfx,
            'email'     => 'faca-' . $sfx . '@example.test',
            'role'      => 'employee',
            'status'    => 'active',
        ]);

        $facBPersonId = (int) $personModel->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => 'employee',
            'mis_id'     => 'GUX-FACB-' . strtoupper($sfx),
            'first_name' => 'Felix',
            'last_name'  => 'FacultyB',
            'email'      => 'facb-' . $sfx . '@example.test',
        ]);
        $this->facultyBUserId = (int) $userModel->insert([
            'branch_id' => $this->tenantId,
            'person_id' => $facBPersonId,
            'username'  => 'gux_facb_' . $sfx,
            'email'     => 'facb-' . $sfx . '@example.test',
            'role'      => 'employee',
            'status'    => 'active',
        ]);

        // Active intern placement
        if ($this->db->tableExists('student_intern_placements')) {
            $this->db->table('student_intern_placements')->insert([
                'branch_id'          => $this->tenantId,
                'user_id'            => $this->internUserId,
                'person_id'          => $this->internPersonId,
                'unit'               => 'guidance',
                'intern_role'        => 'guidance_intern',
                'supervisor_user_id' => $this->supervisorAUserId,
                'status'             => 'active',
                'starts_at'          => date('Y-m-d H:i:s', strtotime('-7 days')),
                'ends_at'            => date('Y-m-d H:i:s', strtotime('+30 days')),
                'academic_term'      => '2nd Semester',
                'assignment_reason'  => 'Guidance practicum',
                'activated_at'       => $now,
                'created_by_user_id' => $this->supervisorAUserId,
                'created_at'         => $now,
                'updated_at'         => $now,
            ]);
        }

        // Practitioner profiles & active supervision (Associate -> Supervisor A)
        $practitionerService = new GuidancePractitionerService(db: $this->db);
        $practitionerService->registerProfile(
            $this->associateUserId,
            'counselor_associate',
            null,
            null,
            ['psychosocial_support'],
            ['branch_id' => $this->tenantId]
        );
        $practitionerService->registerProfile(
            $this->counselorUserId,
            'licensed_counselor',
            'RGC-GUX-001',
            date('Y-m-d', strtotime('+2 years')),
            ['psychosocial_support', 'counseling'],
            ['branch_id' => $this->tenantId]
        );
        $practitionerService->registerProfile(
            $this->supervisorAUserId,
            'guidance_supervisor',
            'RGC-SUP-A',
            date('Y-m-d', strtotime('+2 years')),
            ['psychosocial_support', 'counseling', 'supervision'],
            ['branch_id' => $this->tenantId]
        );
        $practitionerService->registerProfile(
            $this->supervisorBUserId,
            'guidance_supervisor',
            'RGC-SUP-B',
            date('Y-m-d', strtotime('+2 years')),
            ['psychosocial_support', 'counseling', 'supervision'],
            ['branch_id' => $this->tenantId]
        );
        $practitionerService->assignSupervisor(
            $this->associateUserId,
            $this->supervisorAUserId,
            true,
            ['branch_id' => $this->tenantId]
        );
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        CurrentBranch::reset();
        parent::tearDown();
    }

    private function signIn(int $userId): array
    {
        AuthenticatedUser::clear();
        CurrentBranch::set($this->tenantId);
        $identity = (new AuthenticatedUser())->forIdentity($userId, $this->tenantId);
        self::assertNotNull($identity);
        $now = time();
        session()->set([
            'branch_id' => $this->tenantId,
            'user'      => $identity,
            '_auth'     => [
                'started_at'   => $now,
                'last_seen_at' => $now,
                'version'      => (int) ($identity['auth_version'] ?? 1),
                'session_id'   => session_id(),
            ],
        ]);
        return $identity;
    }

    public function testG1InternSelfRecordExcludedFromClientDirectoryAndAccessPolicy(): void
    {
        $intern = $this->signIn($this->internUserId);
        $dir = new GuidanceClientDirectoryService(db: $this->db);
        $page = $dir->paginateClients(TablePage::forList(['per_page' => 50]), $intern);
        $personIds = array_map('intval', array_column($page['clients'], 'id'));

        self::assertContains($this->studentPersonId, $personIds);
        self::assertNotContains($this->internPersonId, $personIds, 'Intern own person record must be excluded from /guidance/clients.');

        // Foreign case read check filters out other counselor's case
        $counselor = $this->signIn($this->counselorUserId);
        $caseService = new GuidanceCaseService(db: $this->db);
        $pkg = $caseService->createCase($this->studentPersonId, $this->counselorUserId, 'Private Case', 'personal', null, $counselor);

        $associate = $this->signIn($this->associateUserId);
        $policy = new GuidanceAccessPolicy(db: $this->db);
        self::assertFalse($policy->canReadCase($pkg['case'], $associate));
        self::assertTrue($policy->canReadCase($pkg['case'], $counselor));
    }

    public function testG3DecryptionFailuresReturnExplicitFlagsAcrossGuidanceSurfaces(): void
    {
        $counselor = $this->signIn($this->counselorUserId);

        // 1. Safety assessment decryption failure flag
        $safetyService = new GuidanceSafetyService(db: $this->db);
        $assessment = $safetyService->recordSafetyAssessment(
            personId: $this->studentPersonId,
            riskLevel: 'high',
            selfHarm: true,
            harmToOthers: false,
            indicators: ['verbalized_distress'],
            immediateActions: 'Escorted student to quiet room',
            safetyPlan: 'Contact guardian and daily check-in',
            actor: $counselor
        );
        $this->db->table('guidance_safety_assessments')
            ->where('branch_id', $this->tenantId)
            ->where('id', (int) $assessment['id'])
            ->update(['safety_plan_tag' => 'corrupted_tag']);

        $history = $safetyService->getSafetyHistory($this->studentPersonId, $counselor);
        self::assertTrue((bool) ($history['assessments'][0]['decryption_failed'] ?? false));

        // 2. Intake payload decryption failure flag
        $encSvc = new EncryptionService();
        $encNar = $encSvc->encrypt('Student narrative');
        $codec = new GuidanceIntakePayloadCodec($encSvc);
        $decoded = $codec->decryptPayload([
            'id'                    => 999,
            'narrative_cipher'      => $encNar['cipher'],
            'narrative_nonce'       => $encNar['nonce'],
            'narrative_tag'         => 'bad_tag',
            'narrative_key_version' => $encNar['key_version'],
        ]);
        self::assertTrue((bool) ($decoded['decryption_failed'] ?? false));

        // 3. Episode closure notes decryption failure flag
        $episodeService = new GuidanceEpisodeService(db: $this->db);
        $ep = $episodeService->openEpisode($this->studentPersonId, [
            'primary_counselor_user_id' => $this->counselorUserId,
            'actor'                     => $counselor,
        ], $this->tenantId);
        $episodeService->closeEpisode((int) $ep['id'], 'goals_met', 'Confidential closure note', $this->tenantId, $counselor);
        $this->db->table('guidance_episodes')
            ->where('branch_id', $this->tenantId)
            ->where('id', (int) $ep['id'])
            ->update(['closure_notes_cipher' => json_encode(['cipher' => 'eA==', 'nonce' => 'eA==', 'tag' => 'eA==', 'key_version' => 1])]);

        $details = $episodeService->getEpisodeDetails((int) $ep['id'], $this->tenantId, $counselor);
        self::assertTrue((bool) ($details['closure_notes_decryption_failed'] ?? false));
    }

    public function testG4DeactivatedPractitionerCannotBypassLegacyNoteFinalizationAndSupervisorCanWrite(): void
    {
        $counselor = $this->signIn($this->counselorUserId);
        $caseService = new GuidanceCaseService(db: $this->db);
        $pkg = $caseService->createCase($this->studentPersonId, $this->counselorUserId, 'Credential Guard', 'personal', null, $counselor);
        $session = $caseService->openSession((int) $pkg['case']['id'], $this->counselorUserId, 'regular', null, null, $counselor);

        // Deactivate practitioner profile (is_active = 0)
        $this->db->table('guidance_practitioner_profiles')
            ->where('branch_id', $this->tenantId)
            ->where('user_id', $this->counselorUserId)
            ->update(['is_active' => 0]);

        try {
            $caseService->finalizeSessionNotes((int) $session['id'], 'Attempt finalize while deactivated', $this->counselorUserId, $counselor);
            self::fail('Deactivated practitioner profile must not bypass finalizeSessionNotes eligibility check.');
        } catch (DomainException $e) {
            self::assertSame(403, $e->getCode());
        }

        // Supervisor write alignment on supervised associate case
        $associate = $this->signIn($this->associateUserId);
        $assocPkg = $caseService->createCase($this->studentPersonId, $this->associateUserId, 'Associate Case', 'academic', null, $associate);
        $supA = $this->signIn($this->supervisorAUserId);
        $policy = new GuidanceAccessPolicy(db: $this->db);

        self::assertTrue($policy->canWriteCase($assocPkg['case'], $supA));
        self::assertFalse($policy->canWriteCase($assocPkg['case'], $counselor));
    }

    public function testG5ForeignDraftResubmitBlockedInServiceAndLongNoteThrowsTypedException(): void
    {
        $facA = $this->signIn($this->facultyAUserId);
        $intakeService = new GuidanceIntakeService(db: $this->db);
        $draft = $intakeService->createDraft(
            $this->studentPersonId,
            'employee_teacher',
            ['absenteeism'],
            'Missed three quizzes in a row.',
            'Spoke after class',
            'routine',
            $facA
        );

        // Another employee attempting to submit Faculty A's draft directly via service must fail with 403
        $facB = $this->signIn($this->facultyBUserId);
        try {
            $intakeService->submitReferral((int) $draft['id'], $facB);
            self::fail('Non-original referrer must not submit another user draft.');
        } catch (DomainException $e) {
            self::assertSame(403, $e->getCode());
        }

        // Long session note throws typed GuidanceNoteTooLongException (422)
        $counselor = $this->signIn($this->counselorUserId);
        $caseService = new GuidanceCaseService(db: $this->db);
        $pkg = $caseService->createCase($this->studentPersonId, $this->counselorUserId, 'Note Cap', 'personal', null, $counselor);
        $session = $caseService->openSession((int) $pkg['case']['id'], $this->counselorUserId, 'regular', null, null, $counselor);

        $this->expectException(GuidanceNoteTooLongException::class);
        $this->expectExceptionCode(422);
        $caseService->saveDraftNotes((int) $session['id'], str_repeat('a', 8193), $this->counselorUserId, $counselor);
    }

    public function testG6CallSlipStateMachineBlocksIllegalTransitions(): void
    {
        $counselor = $this->signIn($this->counselorUserId);
        $slipService = new GuidanceCallSlipService(db: $this->db);
        $slip = $slipService->issueCallSlip([
            'person_id' => $this->studentPersonId,
            'call_date' => date('Y-m-d', strtotime('+1 day')),
            'call_time' => '10:00:00',
            'purpose'   => 'personal_counseling',
            'actor'     => $counselor,
        ], $this->tenantId);
        $slipId = (int) $slip['id'];

        // Cancel the slip
        $slipService->recordCallSlipStatus($slipId, 'cancelled', $this->tenantId, $counselor);

        // Staff cannot transition cancelled -> attended
        try {
            $slipService->recordCallSlipStatus($slipId, 'attended', $this->tenantId, $counselor);
            self::fail('Cancelled call slip must not transition to attended.');
        } catch (DomainException $e) {
            self::assertSame(409, $e->getCode());
        }

        // Student cannot acknowledge a cancelled slip
        $student = $this->signIn($this->studentUserId);
        try {
            $slipService->recordCallSlipStatus($slipId, 'acknowledged', $this->tenantId, $student);
            self::fail('Student must not acknowledge a cancelled call slip.');
        } catch (DomainException $e) {
            self::assertSame(409, $e->getCode());
        }
    }

    public function testG8PeerTransferInboxAndG12ActiveSessionGuardAndEpisodeSync(): void
    {
        $associate = $this->signIn($this->associateUserId);
        $caseService = new GuidanceCaseService(db: $this->db);
        $episodeService = new GuidanceEpisodeService(db: $this->db);
        $transferService = new GuidanceTransferService(db: $this->db);

        $pkg = $caseService->createCase($this->studentPersonId, $this->associateUserId, 'Peer Handoff', 'personal', null, $associate);
        $caseId = (int) $pkg['case']['id'];
        $ep = $episodeService->openEpisode($this->studentPersonId, [
            'primary_counselor_user_id' => $this->associateUserId,
            'case_id'                   => $caseId,
            'actor'                     => $associate,
        ], $this->tenantId);

        // Request peer full_transfer to licensed counselor
        $transfer = $transferService->requestTransfer($caseId, $this->counselorUserId, 'full_transfer', 'Needs licensed RGC support', $associate);

        // Non-clinical incoming inbox lists pending offer without exposing case title
        $inbox = $transferService->getIncomingPendingTransfers($this->counselorUserId, $this->tenantId);
        self::assertCount(1, $inbox);
        self::assertSame((int) $transfer['id'], (int) $inbox[0]['id']);
        self::assertArrayNotHasKey('title', $inbox[0]);

        // Recipient accepts transfer -> owns case AND linked episode owner syncs
        $counselor = $this->signIn($this->counselorUserId);
        $transferService->respondTransfer((int) $transfer['id'], true, 'Accepted for counseling', $counselor);
        self::assertSame([], $transferService->getIncomingPendingTransfers($this->counselorUserId, $this->tenantId));

        $updatedEp = (new GuidanceEpisodeModel($this->db))->scoped($this->tenantId)->find((int) $ep['id']);
        self::assertSame($this->counselorUserId, (int) ($updatedEp['primary_counselor_user_id'] ?? 0));

        // G12: Active in_progress session blocks reassignCase unless forceActiveSession = true
        $caseService->openSession($caseId, $this->counselorUserId, 'regular', null, null, $counselor);
        $supA = $this->signIn($this->supervisorAUserId);
        try {
            $transferService->reassignCase($caseId, $this->supervisorBUserId, 'Coverage shift', $supA, false);
            self::fail('reassignCase must block while a session is in_progress unless forced.');
        } catch (DomainException $e) {
            self::assertSame(409, $e->getCode());
        }

        // Forced reassignment succeeds and syncs linked episode owner
        $transferService->reassignCase($caseId, $this->supervisorBUserId, 'Emergency supervisor takeover', $supA, true);
        $syncedEp = (new GuidanceEpisodeModel($this->db))->scoped($this->tenantId)->find((int) $ep['id']);
        self::assertSame($this->supervisorBUserId, (int) ($syncedEp['primary_counselor_user_id'] ?? 0));
    }

    public function testG9CoSignRecoveryRecallReturnReassignAndSupervisionSync(): void
    {
        $associate = $this->signIn($this->associateUserId);
        $caseService = new GuidanceCaseService(db: $this->db);
        $clinicalService = new GuidanceClinicalFormService(db: $this->db);

        $pkg = $caseService->createCase($this->studentPersonId, $this->associateUserId, 'Co-Sign Recovery', 'personal', null, $associate);
        $draft = $clinicalService->createClinicalDraft('psychosocial_support_interview', [
            'person_id'                    => $this->studentPersonId,
            'case_id'                      => (int) $pkg['case']['id'],
            'client_type'                  => 'walk_in',
            'interview_date'               => date('Y-m-d'),
            'student_name'                 => 'Elena Subject',
            'course_year'                  => 'BS Psychology - 2',
            'presenting_concerns'          => 'Academic overwhelm during midterms',
            'concern_severity'             => 'serious',
            'privacy_consent_acknowledged' => true,
        ], $this->tenantId, $associate);
        $formId = (int) $draft['id'];

        // Submit -> recall back to draft -> re-submit
        $clinicalService->submitForCoSign($formId, 'Ready for review', $this->tenantId, $associate);
        $recalled = $clinicalService->recallPendingCoSign($formId, 'Adding detail', $this->tenantId, $associate);
        self::assertSame('draft', $recalled['status']);

        $clinicalService->submitForCoSign($formId, 'Updated submission', $this->tenantId, $associate);

        // Covering supervisor returns for revision -> back to draft
        $supB = $this->signIn($this->supervisorBUserId);
        $returned = $clinicalService->returnForRevision($formId, 'Clarify coping barriers section', $this->tenantId, $supB);
        self::assertSame('draft', $returned['status']);
        self::assertSame('Clarify coping barriers section', $returned['supervisor_notes']);

        // Associate re-submits to Supervisor A, then Supervisor B takes over via reassignPendingCoSignSupervisor
        $associate = $this->signIn($this->associateUserId);
        $pending = $clinicalService->submitForCoSign($formId, 'Clarified coping barriers', $this->tenantId, $associate);
        self::assertSame($this->supervisorAUserId, (int) $pending['assigned_supervisor_user_id']);

        $supB = $this->signIn($this->supervisorBUserId);
        $reassigned = $clinicalService->reassignPendingCoSignSupervisor($formId, $this->supervisorBUserId, 'Supervisor A on leave', $this->tenantId, $supB);
        self::assertSame($this->supervisorBUserId, (int) $reassigned['assigned_supervisor_user_id']);

        // Supervisor B can now co-sign & finalize atomically
        $finalized = $clinicalService->coSignAndFinalize($formId, 'Reviewed and approved by covering supervisor', 'Approved', $this->tenantId, $supB);
        self::assertSame('finalized', $finalized['status']);
        self::assertSame('cosigner', $finalized['attestation']['signer_role'] ?? null);
        self::assertSame($this->supervisorBUserId, (int) ($finalized['attestation']['signer_user_id'] ?? 0));
    }

    public function testG10SafetyNarrativesEncryptedAtRestAndUnacknowledgedEscalationBlocksClosure(): void
    {
        $counselor = $this->signIn($this->counselorUserId);
        $caseService = new GuidanceCaseService(db: $this->db);
        $safetyService = new GuidanceSafetyService(db: $this->db);

        $pkg = $caseService->createCase($this->studentPersonId, $this->counselorUserId, 'Crisis Guard', 'crisis', null, $counselor);
        $caseId = (int) $pkg['case']['id'];

        $actionsSecret = 'Immediate escort to university clinic standby room';
        $summarySecret = 'Student expressed acute self-harm plan; crisis team alerted';
        $assessment = $safetyService->recordSafetyAssessment(
            personId: $this->studentPersonId,
            riskLevel: 'imminent_danger',
            selfHarm: true,
            harmToOthers: false,
            indicators: ['acute_ideation'],
            immediateActions: $actionsSecret,
            safetyPlan: 'Continuous observation until guardian arrival',
            actor: $counselor,
            caseId: $caseId
        );
        $escalation = $safetyService->recordEscalation(
            safetyAssessmentId: (int) $assessment['id'],
            channel: 'internal_crisis_team',
            recipient: 'Campus Crisis Response Lead',
            summary: $summarySecret,
            actor: $counselor
        );

        // Verify raw DB rows do not contain plaintext narratives
        $rawAssessment = $this->db->table('guidance_safety_assessments')->where('id', (int) $assessment['id'])->get()->getRowArray();
        $rawEscalation = $this->db->table('guidance_safety_escalations')->where('id', (int) $escalation['id'])->get()->getRowArray();
        self::assertStringStartsWith(SafetyNarrativeCodec::PREFIX, (string) $rawAssessment['immediate_actions_taken']);
        self::assertStringNotContainsString($actionsSecret, (string) $rawAssessment['immediate_actions_taken']);
        self::assertStringStartsWith(SafetyNarrativeCodec::PREFIX, (string) $rawEscalation['summary_notes']);
        self::assertStringNotContainsString($summarySecret, (string) $rawEscalation['summary_notes']);

        // Unacknowledged escalation blocks closing the case
        try {
            $caseService->closeCase($caseId, null, true, 'Attempting early closure', $counselor);
            self::fail('Case closure must be blocked while a crisis safety escalation is unacknowledged.');
        } catch (UnacknowledgedEscalationException $e) {
            self::assertSame(409, $e->getCode());
        }

        // After acknowledgment, closure succeeds
        $safetyService->acknowledgeEscalation((int) $escalation['id'], 'Supervisor Carla', $counselor);
        $closed = $caseService->closeCase($caseId, null, true, 'Crisis stabilized and transferred to outpatient care', $counselor);
        self::assertSame('closed', $closed['case']['status']);
    }

    public function testRolloutGatesRetiredPractitionersRestrictedAndSignerCapacityEnforced(): void
    {
        // 1. Activation gate tables, service, model, view, stylesheet, and routes are retired
        self::assertFalse($this->db->tableExists('guidance_activation_gates'));
        self::assertFalse($this->db->tableExists('guidance_activation_gate_signoffs'));
        self::assertFileDoesNotExist(APPPATH . 'Services/Guidance/GuidanceActivationGateService.php');
        self::assertFileDoesNotExist(APPPATH . 'Models/GuidanceActivationGateModel.php');
        self::assertFileDoesNotExist(APPPATH . 'Views/guidance/governance/gates.php');
        self::assertFileDoesNotExist(ROOTPATH . 'public/assets/css/pages/guidance-gates.css');

        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        self::assertStringNotContainsString('guidance/governance/gates', $routes);

        // 2. FormAttestationService retains v1 signer capacity enforcement (blocks guardian/parent)
        FormAttestationService::assertSignerCapacityAllowed('student');
        FormAttestationService::assertSignerCapacityAllowed('counselor');
        FormAttestationService::assertSignerCapacityAllowed('guidance_supervisor');
        foreach (['guardian', 'parent', 'simulated_guardian', '', 'external_guest'] as $rejected) {
            try {
                FormAttestationService::assertSignerCapacityAllowed($rejected);
                self::fail("Expected signer capacity '{$rejected}' to be rejected with 403.");
            } catch (\DomainException $e) {
                self::assertSame(403, $e->getCode());
            }
        }

        // 3. Practitioners & Supervision read access rejects regular counsellors with 403, allows supervisors
        $request = \Config\Services::incomingrequest(null, false);
        $request->setMethod('GET');
        $request->setHeader('Accept', 'application/json');
        $request->setGlobal('get', []);
        \Config\Services::injectMock('request', $request);

        $counselorPolicy = new GuidanceAccessPolicy(
            identitySource: fn (): array => ['id' => $this->counselorUserId, 'branch_id' => $this->tenantId],
            db: $this->db
        );
        $counselorCtrl = new GuidanceGovernanceController(
            accessPolicy: $counselorPolicy,
            db: $this->db,
            actorResolver: static fn (?string $perm = null): array => $counselorPolicy->current($perm)
        );
        $counselorCtrl->initController($request, new \CodeIgniter\HTTP\Response(config('App')), new \Psr\Log\NullLogger());
        $deniedResp = $counselorCtrl->practitioners();
        self::assertInstanceOf(\CodeIgniter\HTTP\ResponseInterface::class, $deniedResp);
        self::assertSame(403, $deniedResp->getStatusCode());

        $internPolicy = new GuidanceAccessPolicy(
            identitySource: fn (): array => ['id' => $this->internUserId, 'branch_id' => $this->tenantId],
            db: $this->db
        );
        $internCtrl = new GuidanceGovernanceController(
            accessPolicy: $internPolicy,
            db: $this->db,
            actorResolver: static fn (?string $perm = null): array => $internPolicy->current($perm)
        );
        $internCtrl->initController($request, new \CodeIgniter\HTTP\Response(config('App')), new \Psr\Log\NullLogger());
        $internResp = $internCtrl->practitioners();
        self::assertInstanceOf(\CodeIgniter\HTTP\ResponseInterface::class, $internResp);
        self::assertSame(403, $internResp->getStatusCode());

        $supPolicy = new GuidanceAccessPolicy(
            identitySource: fn (): array => ['id' => $this->supervisorAUserId, 'branch_id' => $this->tenantId],
            db: $this->db
        );
        $supCtrl = new GuidanceGovernanceController(
            accessPolicy: $supPolicy,
            db: $this->db,
            actorResolver: static fn (?string $perm = null): array => $supPolicy->current($perm)
        );
        $supCtrl->initController($request, new \CodeIgniter\HTTP\Response(config('App')), new \Psr\Log\NullLogger());
        $allowedHtml = $supCtrl->practitioners();
        self::assertIsString($allowedHtml);
        self::assertStringContainsString('Guidance Practitioner Credentials &amp; Supervision', $allowedHtml);

        // 4. Sidebar dissolved Clinical Supervision, removed Rollout Gates, moved Practitioners to Administration
        $sidebar = (string) file_get_contents(APPPATH . 'Views/partials/sidebar.php');
        self::assertStringNotContainsString('Clinical Supervision', $sidebar);
        self::assertStringNotContainsString('guidance/governance/gates', $sidebar);
        self::assertStringContainsString('guidance/clinical/cosign-queue', $sidebar);
        self::assertStringContainsString('$canGuidancePractitionersNav', $sidebar);
        self::assertStringContainsString('guidance/governance/practitioners', $sidebar);
    }

    public function testRetiredMiDeadSurfaceRemovedFromMobileContractAndPeriodicSummary(): void
    {
        self::assertNotContains('take_mi_survey', GuidanceMobileContractService::ALLOWED_MOBILE_ACTIONS);
        self::assertNotContains('view_mi_results', GuidanceMobileContractService::ALLOWED_MOBILE_ACTIONS);

        $student = $this->signIn($this->studentUserId);
        $mobile = new GuidanceMobileContractService(db: $this->db);
        $payload = $mobile->getStudentDashboardPayload($this->studentPersonId, $this->tenantId, $student);
        self::assertArrayNotHasKey('mi_assignments', $payload);

        $summaryService = new GuidancePeriodicSummaryService($this->db);
        $summary = $summaryService->summarize($this->tenantId, date('Y-m-d'), date('Y-m-d'));
        self::assertArrayNotHasKey('mi_assessments_completed', $summary);
        self::assertStringNotContainsString('mi_assessments_completed', $summaryService->toCsv($summary));
        self::assertFileDoesNotExist(APPPATH . 'Views/surveys/_mi_assignments.php');
    }
}
