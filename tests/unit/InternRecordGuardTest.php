<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Models\CounsellingCaseModel;
use App\Models\GuidanceIntakeReferralModel;
use App\Models\GuidanceSafetyAssessmentModel;
use App\Models\PersonModel;
use App\Models\ReferralModel;
use App\Models\StudentProfileModel;
use App\Models\UserModel;
use App\Services\Access\InternRecordGuard;
use App\Services\AuthenticatedUser;
use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceAccessPolicy;
use App\Services\Guidance\GuidanceCaseService;
use App\Services\Guidance\GuidanceIntakeService;
use App\Services\Guidance\GuidanceSafetyService;
use CodeIgniter\Test\DatabaseTestTrait;
use DomainException;
use InvalidArgumentException;
use Tests\Support\FreshDatabaseTestCase;

/**
 * Contract for the single shared intern self-record rule and its narrow domain choke points.
 *
 * The rule was previously re-implemented inline in four places and had drifted: the three domain
 * copies matched only `guidance_intern` (the HTTP boundary covered every intern role),
 * GuidanceSafetyService::getSafetyAssessment() had no check at all, and
 * GuidanceIntakeService::bridgeClinicReferral() returned an already-bridged (decrypted) referral
 * from its idempotent early return before ever reaching its own guard.
 *
 * These tests fail if the shared guard is removed or the choke points stop calling it.
 */
final class InternRecordGuardTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        parent::setUp();
        CurrentBranch::set(1);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        parent::tearDown();
    }

    private function source(string $relative): string
    {
        $path = ROOTPATH . 'app/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function testSelfPersonIdOnlyResolvesForInternRolesWithALinkedPerson(): void
    {
        self::assertSame(77, InternRecordGuard::selfPersonId(['role' => 'guidance_intern', 'person_id' => 77]));
        self::assertSame(77, InternRecordGuard::selfPersonId(['role' => 'clinic_intern', 'person_id' => '77']));
        self::assertSame(77, InternRecordGuard::selfPersonId(['role' => 'bmg_intern', 'person_id' => 77]));

        self::assertNull(InternRecordGuard::selfPersonId(['role' => 'counsellor', 'person_id' => 77]));
        self::assertNull(InternRecordGuard::selfPersonId(['role' => 'superadmin', 'person_id' => 77]));
        self::assertNull(InternRecordGuard::selfPersonId(['role' => 'guidance_intern']), 'No linked person must be null.');
        self::assertNull(InternRecordGuard::selfPersonId(['role' => 'guidance_intern', 'person_id' => 0]));
        self::assertNull(InternRecordGuard::selfPersonId(null), 'CLI/internal actors remain boundary-enforced.');
    }

    public function testAssertNotSelfBlocksEveryInternRoleAndIgnoresEveryoneElse(): void
    {
        foreach (['guidance_intern', 'clinic_intern', 'bmg_intern'] as $role) {
            try {
                InternRecordGuard::assertNotSelf(['role' => $role, 'person_id' => 42], 42, 'denied');
                self::fail("{$role} must not act on their own subject record.");
            } catch (DomainException $error) {
                self::assertSame(403, $error->getCode());
                self::assertSame('denied', $error->getMessage());
            }
        }

        // Non-intern roles, other subjects, and null actors must all pass through untouched.
        InternRecordGuard::assertNotSelf(['role' => 'counsellor', 'person_id' => 42], 42, 'denied');
        InternRecordGuard::assertNotSelf(['role' => 'guidance_intern', 'person_id' => 42], 43, 'denied');
        InternRecordGuard::assertNotSelf(['role' => 'guidance_intern', 'person_id' => 42], null, 'denied');
        InternRecordGuard::assertNotSelf(null, 42, 'denied');
        self::assertTrue(true);
    }

    public function testExcludeSelfAppliesPredicateOnlyForInterns(): void
    {
        $internBuilder = $this->db->table('university_users');
        self::assertTrue(InternRecordGuard::excludeSelf($internBuilder, ['role' => 'guidance_intern', 'person_id' => 9], 'p.id'));
        $internSql = $internBuilder->getCompiledSelect();
        self::assertStringContainsString('`p`.`id` !=', $internSql);

        $staffBuilder = $this->db->table('university_users');
        self::assertFalse(InternRecordGuard::excludeSelf($staffBuilder, ['role' => 'counsellor', 'person_id' => 9], 'p.id'));
        self::assertStringNotContainsString('!=', $staffBuilder->getCompiledSelect());
    }

    /**
     * Behavioural: the shared decrypting entry point must block EVERY intern role, not just
     * `guidance_intern` as the three drifted domain copies did.
     */
    public function testAssertCanReadCaseBlocksSelfRecordForEveryInternRole(): void
    {
        $policy = new GuidanceAccessPolicy(db: $this->db);
        $case = ['branch_id' => 1, 'person_id' => 500, 'counsellor_user_id' => 9, 'id' => 3];

        foreach (['guidance_intern', 'clinic_intern', 'bmg_intern'] as $role) {
            $actor = ['id' => 31, 'branch_id' => 1, 'role' => $role, 'person_id' => 500, 'permissions' => []];
            try {
                $policy->assertCanReadCase($case, $actor);
                self::fail("{$role} must not read their own guidance case.");
            } catch (DomainException $error) {
                self::assertSame(403, $error->getCode());
                self::assertStringContainsString('their own guidance records', $error->getMessage());
            }
        }
    }

    public function testResolveGuidanceActorPreservesPersonId(): void
    {
        $src = $this->source('Services/Guidance/GuidanceIntakeActorResolver.php');
        $start = strpos($src, 'public function resolveGuidanceActor');
        self::assertNotFalse($start);
        $body = substr($src, $start);

        self::assertGreaterThanOrEqual(
            2,
            substr_count($body, "'person_id'"),
            'Both return paths in GuidanceIntakeActorResolver::resolveGuidanceActor() must preserve person_id.'
        );

        $resolver = new \App\Services\Guidance\GuidanceIntakeActorResolver(
            $this->db,
            new \App\Models\PersonModel($this->db),
            new \App\Models\StudentProfileModel($this->db),
            new \App\Models\UserModel($this->db),
            new GuidanceAccessPolicy(db: $this->db)
        );
        $resolved = $resolver->resolveGuidanceActor([
            'id'          => 9,
            'branch_id'   => 1,
            'role'        => 'guidance_intern',
            'person_id'   => 77,
            'permissions' => ['guidance.intake.process'],
        ], 'guidance.intake.process');
        self::assertSame(77, $resolved['person_id']);
    }

    /**
     * Seed a counsellor + active guidance intern placement on the fresh schema for behavioural tests.
     *
     * @return array{counsellorUserId: int, internUserId: int, internPersonId: int, clinicIssuerUserId: int}
     */
    private function seedGuidanceInternScenario(): array
    {
        (new PermissionsAndRolesSeeder(config('Database'), $this->db))->run();
        $suffix = bin2hex(random_bytes(4));
        $now = date('Y-m-d H:i:s');

        $personModel = new PersonModel($this->db);
        $userModel = new UserModel($this->db);

        $counsellorPersonId = (int) $personModel->insert([
            'branch_id'  => 1,
            'kind'       => 'employee',
            'mis_id'     => 'EMP_COUN_' . $suffix,
            'first_name' => 'Elena',
            'last_name'  => 'Reyes',
        ]);
        $counsellorUserId = (int) $userModel->insert([
            'branch_id'     => 1,
            'person_id'     => $counsellorPersonId,
            'username'      => 'counsellor_' . $suffix,
            'email'         => 'counsellor_' . $suffix . '@example.test',
            'role'          => 'counsellor',
            'status'        => 'active',
            'password_hash' => password_hash('Secret123!', PASSWORD_BCRYPT),
        ]);

        $clinicPersonId = (int) $personModel->insert([
            'branch_id'  => 1,
            'kind'       => 'employee',
            'mis_id'     => 'EMP_CLIN_' . $suffix,
            'first_name' => 'Dr',
            'last_name'  => 'Santos',
        ]);
        $clinicIssuerUserId = (int) $userModel->insert([
            'branch_id'     => 1,
            'person_id'     => $clinicPersonId,
            'username'      => 'clinic_doc_' . $suffix,
            'email'         => 'clinic_' . $suffix . '@example.test',
            'role'          => 'clinic_staff',
            'status'        => 'active',
            'password_hash' => password_hash('Secret123!', PASSWORD_BCRYPT),
        ]);

        $internPersonId = (int) $personModel->insert([
            'branch_id'  => 1,
            'kind'       => 'student',
            'mis_id'     => 'STU_INTRN_' . $suffix,
            'first_name' => 'Alex',
            'last_name'  => 'Intern',
        ]);
        $internUserId = (int) $userModel->insert([
            'branch_id'     => 1,
            'person_id'     => $internPersonId,
            'username'      => 'guid_intern_' . $suffix,
            'email'         => 'intern_' . $suffix . '@example.test',
            'role'          => 'guidance_intern',
            'status'        => 'active',
            'password_hash' => password_hash('Secret123!', PASSWORD_BCRYPT),
        ]);

        $this->db->table('unit_staff')->insert([
            'branch_id'          => 1,
            'staff_kind'         => 'intern',
            'user_id'            => $internUserId,
            'person_id'          => $internPersonId,
            'unit'               => 'guidance',
            'intern_role'        => 'guidance_intern',
            'supervisor_user_id' => $counsellorUserId,
            'status'             => 'active',
            'starts_at'          => date('Y-m-d H:i:s', strtotime('-1 day')),
            'ends_at'            => date('Y-m-d H:i:s', strtotime('+30 days')),
            'academic_term'      => '2026-1',
            'assignment_reason'  => 'Practicum',
            'activated_at'       => $now,
            'created_by_user_id' => $counsellorUserId,
            'updated_by_user_id' => $counsellorUserId,
            'version'            => 1,
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);

        return [
            'counsellorUserId'   => $counsellorUserId,
            'internUserId'       => $internUserId,
            'internPersonId'     => $internPersonId,
            'clinicIssuerUserId' => $clinicIssuerUserId,
        ];
    }

    /**
     * Behavioural: GuidanceSafetyService::getSafetyHistory() and getSafetyAssessment() must
     * check the resolved $authority (not raw $actor), so passing a minimal actor hint without
     * role/person_id cannot silently bypass InternRecordGuard.
     */
    public function testSafetyServiceBlocksInternSelfReadEvenWithMinimalActorHint(): void
    {
        AuthenticatedUser::clear();
        $ids = $this->seedGuidanceInternScenario();
        $encryption = new EncryptionService();
        $policy = new GuidanceAccessPolicy(db: $this->db);
        $safetyService = new GuidanceSafetyService(
            encryptionService: $encryption,
            accessPolicy: $policy,
            db: $this->db
        );

        $encIndicators = $encryption->encrypt(json_encode(['sleep_disturbance'], JSON_THROW_ON_ERROR));
        $encPlan = $encryption->encrypt('Safety contact card provided.');
        $assessmentId = (int) (new GuidanceSafetyAssessmentModel($this->db))->insert([
            'branch_id'               => 1,
            'person_id'               => $ids['internPersonId'],
            'assessor_user_id'        => $ids['counsellorUserId'],
            'risk_level'              => 'moderate',
            'self_harm_risk'          => 0,
            'harm_to_others_risk'     => 0,
            'indicators_cipher'       => $encIndicators['cipher'],
            'indicators_nonce'        => $encIndicators['nonce'],
            'indicators_tag'          => $encIndicators['tag'],
            'indicators_key_version'  => $encIndicators['key_version'],
            'immediate_actions_taken' => 'Check-in scheduled.',
            'safety_plan_cipher'      => $encPlan['cipher'],
            'safety_plan_nonce'       => $encPlan['nonce'],
            'safety_plan_tag'         => $encPlan['tag'],
            'safety_plan_key_version' => $encPlan['key_version'],
            'assessed_at'             => date('Y-m-d H:i:s'),
        ], true);

        // Minimal hint omits role & person_id; raw-$actor check would silently pass this through.
        $minimalInternHint = ['id' => $ids['internUserId'], 'branch_id' => 1];

        try {
            $safetyService->getSafetyHistory($ids['internPersonId'], $minimalInternHint);
            self::fail('guidance_intern must not read their own safety history via minimal actor hint.');
        } catch (DomainException $e) {
            self::assertSame(403, $e->getCode());
            self::assertStringContainsString('safety history', $e->getMessage());
        }

        try {
            $safetyService->getSafetyAssessment($assessmentId, $minimalInternHint);
            self::fail('guidance_intern must not read their own safety assessment via minimal actor hint.');
        } catch (DomainException $e) {
            self::assertSame(403, $e->getCode());
            self::assertStringContainsString('safety assessment', $e->getMessage());
        }

        // Control: counsellor CAN read the same assessment.
        $counsellorHint = ['id' => $ids['counsellorUserId'], 'branch_id' => 1];
        $assessment = $safetyService->getSafetyAssessment($assessmentId, $counsellorHint);
        self::assertSame($assessmentId, (int) $assessment['id']);
        self::assertSame('Safety contact card provided.', $assessment['safety_plan']);
    }

    /**
     * Behavioural: bridgeClinicReferral() must block intern self-access even on an ALREADY-bridged
     * referral (before the idempotent early return), reject non-guidance referrals and soft-deleted
     * subjects, and attribute the audit event to the bridging Guidance actor.
     */
    public function testBridgeClinicReferralEnforcesGuardsTargetModuleSoftDeleteAndAuditAttribution(): void
    {
        AuthenticatedUser::clear();
        $ids = $this->seedGuidanceInternScenario();
        $personModel = new PersonModel($this->db);
        $studentModel = new StudentProfileModel($this->db);
        $userModel = new UserModel($this->db);
        $caseModel = new CounsellingCaseModel($this->db);
        $encryption = new EncryptionService();
        $policy = new GuidanceAccessPolicy(db: $this->db);
        $caseService = new GuidanceCaseService(
            caseModel: $caseModel,
            personModel: $personModel,
            studentModel: $studentModel,
            encryptionService: $encryption,
            db: $this->db,
            accessPolicy: $policy
        );
        $intakeService = new GuidanceIntakeService(
            referralModel: new GuidanceIntakeReferralModel($this->db),
            personModel: $personModel,
            studentProfileModel: $studentModel,
            userModel: $userModel,
            caseModel: $caseModel,
            clinicReferralModel: new ReferralModel($this->db),
            guidanceCaseService: $caseService,
            encryptionService: $encryption,
            accessPolicy: $policy,
            db: $this->db
        );

        $now = date('Y-m-d H:i:s');
        $suffix = bin2hex(random_bytes(3));

        // 1. Valid Guidance-targeted clinic referral for the intern's own person record.
        $this->db->table('referrals')->insert([
            'branch_id'          => 1,
            'patient_person_id'  => $ids['internPersonId'],
            'issuer_user_id'     => $ids['clinicIssuerUserId'],
            'referral_code'      => 'REF-BRG-' . $suffix,
            'source_module'      => 'clinic',
            'target_module'      => 'guidance',
            'priority'           => 'routine',
            'reason_code'        => 'stress',
            'reason_description' => 'Sensitive clinic narrative.',
            'status'             => 'submitted',
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
        $clinicRefId = (int) $this->db->insertID();

        // Counsellor bridges it first -> succeeds and attributes audit to the counsellor, not clinic issuer.
        $counsellorHint = ['id' => $ids['counsellorUserId'], 'branch_id' => 1];
        $bridged = $intakeService->bridgeClinicReferral($clinicRefId, $counsellorHint);
        self::assertSame($clinicRefId, (int) $bridged['clinic_referral_id']);

        $auditRow = $this->db->table('audit_logs')
            ->where('branch_id', 1)
            ->where('event_type', 'guidance.intake.clinic_bridged')
            ->where('entity_id', (string) $bridged['id'])
            ->get()
            ->getRowArray();
        self::assertNotNull($auditRow);
        self::assertSame($ids['counsellorUserId'], (int) $auditRow['actor_user_id']);
        self::assertSame('counsellor', (string) $auditRow['actor_role']);

        // Intern tries to call bridgeClinicReferral() on their OWN already-bridged referral -> 403 before early return.
        try {
            $intakeService->bridgeClinicReferral($clinicRefId, ['id' => $ids['internUserId'], 'branch_id' => 1]);
            self::fail('guidance_intern must not decrypt their own already-bridged referral.');
        } catch (DomainException $e) {
            self::assertSame(403, $e->getCode());
        }

        // 2. Non-guidance target_module must be rejected (422).
        $this->db->table('referrals')->insert([
            'branch_id'          => 1,
            'patient_person_id'  => $ids['internPersonId'],
            'issuer_user_id'     => $ids['clinicIssuerUserId'],
            'referral_code'      => 'REF-CLN-' . $suffix,
            'source_module'      => 'guidance',
            'target_module'      => 'clinic',
            'priority'           => 'routine',
            'reason_code'        => 'dental',
            'reason_description' => 'Guidance-to-clinic referral.',
            'status'             => 'submitted',
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
        $nonGuidanceRefId = (int) $this->db->insertID();

        try {
            $intakeService->bridgeClinicReferral($nonGuidanceRefId, $counsellorHint);
            self::fail('Non-guidance clinic referral must be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertSame(422, $e->getCode());
        }

        // 3. Soft-deleted subject person must be rejected (404).
        $deletedPersonId = (int) $personModel->insert([
            'branch_id'  => 1,
            'kind'       => 'student',
            'mis_id'     => 'STU_DEL_' . $suffix,
            'first_name' => 'Deleted',
            'last_name'  => 'Student',
        ]);
        $personModel->delete($deletedPersonId);

        $this->db->table('referrals')->insert([
            'branch_id'          => 1,
            'patient_person_id'  => $deletedPersonId,
            'issuer_user_id'     => $ids['clinicIssuerUserId'],
            'referral_code'      => 'REF-DEL-' . $suffix,
            'source_module'      => 'clinic',
            'target_module'      => 'guidance',
            'priority'           => 'routine',
            'reason_code'        => 'stress',
            'reason_description' => 'Referral for soft-deleted person.',
            'status'             => 'submitted',
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
        $deletedSubjectRefId = (int) $this->db->insertID();

        try {
            $intakeService->bridgeClinicReferral($deletedSubjectRefId, $counsellorHint);
            self::fail('Referral targeting a soft-deleted person must be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertSame(404, $e->getCode());
        }
    }

    public function testWebAccessFilterAndListingsShareInternRecordGuard(): void
    {
        $filterSrc = $this->source('Filters/WebAccessFilter.php');
        self::assertStringContainsString('InternRecordGuard::assertNotSelf', $filterSrc);
        self::assertStringNotContainsString("['clinic_intern', 'guidance_intern', 'bmg_intern']", $filterSrc);

        self::assertStringContainsString(
            'InternRecordGuard::excludeSelf',
            $this->source('Controllers/GuidanceIntakeController.php')
        );
        self::assertStringContainsString(
            'InternRecordGuard::excludeSelf',
            $this->source('Services/Clinic/IsolationTrackingService.php')
        );
    }
}
