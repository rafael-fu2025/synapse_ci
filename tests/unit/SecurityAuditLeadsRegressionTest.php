<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Models\CounsellingCaseModel;
use App\Models\GuidanceCaseAssignmentModel;
use App\Models\GuidanceCaseTransferModel;
use App\Models\GuidancePractitionerProfileModel;
use App\Models\GuidanceSupervisionAssignmentModel;
use App\Models\PersonModel;
use App\Services\AuthenticatedUser;
use App\Services\Clinic\InventoryService;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceClinicalFormService;
use App\Services\Guidance\GuidanceEpisodeService;
use App\Services\Guidance\GuidanceFormDefinitionService;
use App\Services\Guidance\GuidanceFormService;
use App\Services\Guidance\GuidanceMultipleIntelligenceService;
use App\Services\Guidance\GuidanceTransferService;
use CodeIgniter\Test\DatabaseTestTrait;
use DomainException;
use Tests\Support\FreshDatabaseTestCase;

final class SecurityAuditLeadsRegressionTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = true;
    protected $refresh   = false;
    protected $namespace = 'App';

    private int $tenantId = 1;
    private int $supervisorUserId;
    private int $licensedAUserId;
    private int $licensedBUserId;
    private int $associateUserId;
    private int $employeeUserId;
    private int $nurseUserId;
    private int $studentPersonId;
    private int $otherStudentPersonId;
    private int $employeePersonId;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentBranch::set($this->tenantId);
        AuthenticatedUser::clear();

        putenv('COUNSELLING_KEY_VERSION=1');
        $_ENV['COUNSELLING_KEY_VERSION'] = $_SERVER['COUNSELLING_KEY_VERSION'] = '1';
        $testKey = str_repeat('cd', 32);
        putenv('COUNSELLING_KEY=' . $testKey);
        $_ENV['COUNSELLING_KEY'] = $_SERVER['COUNSELLING_KEY'] = $testKey;

        (new PermissionsAndRolesSeeder(config('Database'), $this->db))->run();
        if ($this->db->table('branches')->where('id', $this->tenantId)->countAllResults() === 0) {
            $this->db->table('branches')->insert([
                'id'        => $this->tenantId,
                'slug'      => 'fu-main',
                'name'      => 'Foundation University',
                'is_active' => 1,
            ]);
        }

        $suffix = bin2hex(random_bytes(4));
        $this->supervisorUserId = $this->createUserWithPerson('student', 'guidance_supervisor', "sup_{$suffix}");
        $this->licensedAUserId  = $this->createUserWithPerson('student', 'counsellor', "licA_{$suffix}");
        $this->licensedBUserId  = $this->createUserWithPerson('student', 'counsellor', "licB_{$suffix}");
        $this->associateUserId  = $this->createUserWithPerson('student', 'counsellor', "assoc_{$suffix}");
        $this->nurseUserId      = $this->createUserWithPerson('employee', 'clinic_admin', "cadmin_{$suffix}");

        $this->employeePersonId = $this->createPerson('employee', "EMP_{$suffix}");
        $this->employeeUserId   = $this->createUser('employee', "emp_{$suffix}", $this->employeePersonId);

        $this->studentPersonId      = $this->createPerson('student', "STU1_{$suffix}");
        $this->otherStudentPersonId = $this->createPerson('student', "STU2_{$suffix}");

        $profileModel = new GuidancePractitionerProfileModel($this->db);
        $this->registerPractitioner($profileModel, $this->supervisorUserId, 'guidance_supervisor');
        $this->registerPractitioner($profileModel, $this->licensedAUserId, 'licensed_counselor');
        $this->registerPractitioner($profileModel, $this->licensedBUserId, 'licensed_counselor');
        $this->registerPractitioner($profileModel, $this->associateUserId, 'counselor_associate');

        (new GuidanceSupervisionAssignmentModel($this->db))->insert([
            'branch_id'          => $this->tenantId,
            'associate_user_id'  => $this->associateUserId,
            'supervisor_user_id' => $this->supervisorUserId,
            'status'             => 'active',
            'co_sign_required'   => 1,
            'starts_at'          => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);

        (new GuidanceFormDefinitionService())->syncManifestToDatabase($this->tenantId);
    }

    public function testNv07InitialBatchSaveSeparatesDistinctIdentitiesAndMergesExactMatch(): void
    {
        $inventory = new InventoryService($this->db);

        $baseCatalog = [
            'name'                => 'NV07 Cefalexin ' . bin2hex(random_bytes(3)),
            'generic_name'        => 'Cefalexin',
            'category'            => 'Antibiotic',
            'dosage_form'         => 'Capsule',
            'strength'            => '500mg',
            'unit_of_measure'     => 'capsule',
            'minimum_stock_level' => 5,
        ];

        $medA = $inventory->saveMedicine(null, $baseCatalog, $this->nurseUserId, 'nv07-cat-' . bin2hex(random_bytes(3)));
        $medAId = (int) $medA['id'];

        $merged = $inventory->saveMedicine(null, $baseCatalog + [
            'initial_batch_number'    => 'LOT-EXACT-1',
            'initial_expiration_date' => date('Y-m-d', strtotime('+180 days')),
            'initial_quantity'        => 25,
        ], $this->nurseUserId, 'nv07-merge-' . bin2hex(random_bytes(3)));

        self::assertSame($medAId, (int) $merged['id']);
        self::assertSame(25, (int) $merged['total_stock']);

        // Differing identity field (strength changed) must NOT merge or credit medicine A
        $distinct = $inventory->saveMedicine(null, array_replace($baseCatalog, [
            'strength'                => '250mg',
            'initial_batch_number'    => 'LOT-DIFF-1',
            'initial_expiration_date' => date('Y-m-d', strtotime('+180 days')),
            'initial_quantity'        => 10,
        ]), $this->nurseUserId, 'nv07-diff-' . bin2hex(random_bytes(3)));

        self::assertNotSame($medAId, (int) $distinct['id']);
        self::assertSame(10, (int) $distinct['total_stock']);
        $reloadedA = $this->db->table('clinic_medicines')->where('id', $medAId)->get()->getRowArray();
        self::assertSame(25, (int) $reloadedA['total_stock']);
    }

    public function testNv09LicensedCaseOwnerCannotDirectlyFinalizeAssociateAuthoredClinicalForm(): void
    {
        $clinical = new GuidanceClinicalFormService(db: $this->db);

        // 1) Draft authored by associate remains non-directly-finalizable after case reassignment
        $draftCaseId = $this->createCase($this->studentPersonId, $this->associateUserId);
        $draft = $clinical->createClinicalDraft(
            GuidanceClinicalFormService::FORM_PSYCHOSOCIAL_CONTACT,
            $this->psychosocialContactPayload($this->studentPersonId, $draftCaseId),
            $this->tenantId,
            ['id' => $this->associateUserId]
        );
        $draftId = (int) $draft['id'];

        (new CounsellingCaseModel($this->db))->update($draftCaseId, [
            'counsellor_user_id' => $this->licensedBUserId,
        ]);

        try {
            $clinical->finalizeDirectly($draftId, 'Licensed owner attestation attempt', $this->tenantId, ['id' => $this->licensedBUserId]);
            self::fail('Expected DomainException blocking direct finalization of associate-authored draft.');
        } catch (DomainException $e) {
            self::assertSame(403, $e->getCode());
        }

        // 2) Form submitted for co-sign before reassignment still blocks finalizeDirectly (409) and allows assigned supervisor co-sign
        $cosignCaseId = $this->createCase($this->studentPersonId, $this->associateUserId);
        $pendingForm = $clinical->createClinicalDraft(
            GuidanceClinicalFormService::FORM_PSYCHOSOCIAL_CONTACT,
            $this->psychosocialContactPayload($this->studentPersonId, $cosignCaseId),
            $this->tenantId,
            ['id' => $this->associateUserId]
        );
        $pendingId = (int) $pendingForm['id'];

        $clinical->submitForCoSign($pendingId, 'Submitting for supervisor review', $this->tenantId, ['id' => $this->associateUserId]);
        (new CounsellingCaseModel($this->db))->update($cosignCaseId, [
            'counsellor_user_id' => $this->licensedBUserId,
        ]);

        try {
            $clinical->finalizeDirectly($pendingId, 'Licensed owner pending_cosign bypass attempt', $this->tenantId, ['id' => $this->licensedBUserId]);
            self::fail('Expected DomainException blocking direct finalization on pending_cosign.');
        } catch (DomainException $e) {
            self::assertSame(409, $e->getCode());
        }

        $finalized = $clinical->coSignAndFinalize($pendingId, 'Supervisor co-signature approved', null, $this->tenantId, ['id' => $this->supervisorUserId]);
        self::assertSame('finalized', $finalized['status']);
    }

    public function testNv10AssociateFinalizeInstanceReplayCannotDemoteFinalizedForm(): void
    {
        $caseId = $this->createCase($this->studentPersonId, $this->associateUserId);
        $formService = new GuidanceFormService(db: $this->db);

        $instance = $formService->createInstance(
            $this->studentPersonId,
            'psychosocial_support_contact',
            $caseId,
            null,
            null,
            null,
            ['id' => $this->associateUserId]
        );
        $instanceId = (int) $instance['id'];

        $formService->saveDraft($instanceId, $this->psychosocialContactPayload($this->studentPersonId, $caseId), ['id' => $this->associateUserId]);

        $pending = $formService->finalizeInstance($instanceId, 'assoc-submit-' . bin2hex(random_bytes(3)), ['id' => $this->associateUserId]);
        self::assertSame('pending_cosign', $pending['status']);

        // Replaying associate finalizeInstance while pending_cosign rejects with 409
        try {
            $formService->finalizeInstance($instanceId, 'assoc-replay-pending-' . bin2hex(random_bytes(3)), ['id' => $this->associateUserId]);
            self::fail('Expected 409 on replay while pending_cosign.');
        } catch (DomainException $e) {
            self::assertSame(409, $e->getCode());
        }

        // Supervisor co-signs to finalized
        $finalized = $formService->coSignInstance($instanceId, 'sup-cosign-' . bin2hex(random_bytes(3)), ['id' => $this->supervisorUserId]);
        self::assertSame('finalized', $finalized['status']);

        // Replaying associate finalizeInstance AFTER finalization must NOT demote to pending_cosign
        try {
            $formService->finalizeInstance($instanceId, 'assoc-replay-final-' . bin2hex(random_bytes(3)), ['id' => $this->associateUserId]);
            self::fail('Expected 409 on associate replay of finalized form.');
        } catch (DomainException $e) {
            self::assertSame(409, $e->getCode());
        }

        $stored = $this->db->table('guidance_form_instances')->where('id', $instanceId)->get()->getRowArray();
        self::assertSame('finalized', $stored['status']);
    }

    public function testNv11DirectCaseLinkedFormServicesEnforceCaseReadAndWriteAuthorization(): void
    {
        $caseId = $this->createCase($this->studentPersonId, $this->licensedAUserId);
        $formService = new GuidanceFormService(db: $this->db);
        $clinicalService = new GuidanceClinicalFormService(db: $this->db);

        // Generic form linked to licensedA's case
        $generic = $formService->createInstance(
            $this->studentPersonId,
            'psychosocial_support_contact',
            $caseId,
            null,
            null,
            null,
            ['id' => $this->licensedAUserId]
        );
        $genericId = (int) $generic['id'];
        $formService->saveDraft($genericId, $this->psychosocialContactPayload($this->studentPersonId, $caseId), ['id' => $this->licensedAUserId]);

        // Unrelated counselor B (has guidance.cases.read + guidance.cases.write, not case owner) is blocked on create/read/write/submit/finalize
        $this->expect403(fn () => $formService->createInstance($this->studentPersonId, 'psychosocial_support_contact', $caseId, null, null, null, ['id' => $this->licensedBUserId]));
        $this->expect403(fn () => $formService->getDraft($genericId, ['id' => $this->licensedBUserId]));
        $this->expect403(fn () => $formService->saveDraft($genericId, $this->psychosocialContactPayload($this->studentPersonId, $caseId), ['id' => $this->licensedBUserId]));
        $this->expect403(fn () => $formService->submitForCoSign($genericId, ['id' => $this->licensedBUserId]));
        $this->expect403(fn () => $formService->finalizeInstance($genericId, 'b-fin-' . bin2hex(random_bytes(3)), ['id' => $this->licensedBUserId]));

        // Owner finalizes generic form; unrelated B cannot read finalized revision, supervisor with read_any can
        $formService->finalizeInstance($genericId, 'a-fin-' . bin2hex(random_bytes(3)), ['id' => $this->licensedAUserId]);
        $this->expect403(fn () => $this->actingAs($this->licensedBUserId, fn () => $formService->getFinalizedRevision($genericId, 1, ['id' => $this->licensedBUserId, 'branch_id' => $this->tenantId])));
        $supRevision = $this->actingAs($this->supervisorUserId, fn () => $formService->getFinalizedRevision($genericId, 1, ['id' => $this->supervisorUserId, 'branch_id' => $this->tenantId]));
        self::assertSame(1, (int) $supRevision['revision']['revision_number']);

        // Clinical form linked to licensedA's case
        $clinicalDraft = $clinicalService->createClinicalDraft(
            GuidanceClinicalFormService::FORM_COUNSELING_CONTACT,
            $this->counselingContactPayload($this->studentPersonId, $caseId),
            $this->tenantId,
            ['id' => $this->licensedAUserId]
        );
        $clinicalId = (int) $clinicalDraft['id'];

        $this->expect403(fn () => $clinicalService->createClinicalDraft(
            GuidanceClinicalFormService::FORM_COUNSELING_CONTACT,
            $this->counselingContactPayload($this->studentPersonId, $caseId),
            $this->tenantId,
            ['id' => $this->licensedBUserId]
        ));
        $this->expect403(fn () => $clinicalService->getClinicalDraft($clinicalId, $this->tenantId, ['id' => $this->licensedBUserId]));
        $this->expect403(fn () => $clinicalService->updateClinicalDraft($clinicalId, ['presenting_concerns' => 'Tamper'], $this->tenantId, ['id' => $this->licensedBUserId]));
        $this->expect403(fn () => $clinicalService->finalizeDirectly($clinicalId, 'Tamper finalize', $this->tenantId, ['id' => $this->licensedBUserId]));

        $clinicalService->finalizeDirectly($clinicalId, 'Owner finalized', $this->tenantId, ['id' => $this->licensedAUserId]);
        $this->expect403(fn () => $clinicalService->getFinalizedClinicalForm($clinicalId, 1, $this->tenantId, ['id' => $this->licensedBUserId]));
        $supClinical = $clinicalService->getFinalizedClinicalForm($clinicalId, 1, $this->tenantId, ['id' => $this->supervisorUserId]);
        self::assertSame(1, (int) $supClinical['revision']['revision_number']);
    }

    public function testNv15EpisodeCreationAndTransferRequireCaseWriteOrReassignPermission(): void
    {
        $caseBId = $this->createCase($this->studentPersonId, $this->licensedBUserId);
        $episodeService = new GuidanceEpisodeService(db: $this->db);

        // Ordinary counselor A cannot open an episode linked to B's case K
        $this->expect403(fn () => $episodeService->openEpisode($this->studentPersonId, [
            'actor'                     => ['id' => $this->licensedAUserId],
            'case_id'                   => $caseBId,
            'primary_counselor_user_id' => $this->licensedAUserId,
        ], $this->tenantId));

        // B opens an episode linked to B's own case K
        $episode = $episodeService->openEpisode($this->studentPersonId, [
            'actor'                     => ['id' => $this->licensedBUserId],
            'case_id'                   => $caseBId,
            'primary_counselor_user_id' => $this->licensedBUserId,
        ], $this->tenantId);
        $episodeId = (int) $episode['id'];

        // Later case ownership reassigns to licensedA while episode still shows B as primary_counselor_user_id;
        // once B no longer owns the linked case (and lacks reassign), B cannot reassign the linked case via transferEpisode
        (new CounsellingCaseModel($this->db))->update($caseBId, ['counsellor_user_id' => $this->licensedAUserId]);
        $this->expect403(fn () => $episodeService->transferEpisode(
            $episodeId,
            $this->supervisorUserId,
            'Attempt cross-counselor linked case hijack',
            $this->tenantId,
            ['id' => $this->licensedBUserId]
        ));

        // Supervisor with guidance.cases.reassign CAN transfer the linked episode cleanly
        $transferred = $episodeService->transferEpisode(
            $episodeId,
            $this->licensedAUserId,
            'Supervisor coordinated episode handoff',
            $this->tenantId,
            ['id' => $this->supervisorUserId]
        );
        self::assertSame($this->licensedAUserId, (int) $transferred['primary_counselor_user_id']);
    }

    public function testNv17EmployeeWithAssessmentsViewCannotReadOtherPersonsMiResults(): void
    {
        $mi = new GuidanceMultipleIntelligenceService(db: $this->db);

        $all80 = [];
        for ($i = 1; $i <= 80; $i++) {
            $all80[$i] = $i % 5;
        }

        // Student's own MI assessment
        $studentAssign = $mi->assignSurvey($this->studentPersonId, ['assigned_by_user_id' => $this->licensedAUserId], $this->tenantId, ['id' => $this->licensedAUserId]);
        $studentUserId = $this->createUser('student', 'mi_s_' . bin2hex(random_bytes(3)), $this->studentPersonId);
        $studentSub = $mi->finalizeAssessment((int) $studentAssign['id'], $all80, 'Student attested', $this->tenantId, ['id' => $studentUserId]);

        // Employee's own MI assessment
        $empAssign = $mi->assignSurvey($this->employeePersonId, ['assigned_by_user_id' => $this->licensedAUserId], $this->tenantId, ['id' => $this->licensedAUserId]);
        $empSub = $mi->finalizeAssessment((int) $empAssign['id'], $all80, 'Employee attested', $this->tenantId, ['id' => $this->employeeUserId]);

        // Grant guidance.assessments.view to employee role in-test to verify portal-scoped self-only enforcement
        $viewPerm = $this->db->table('permissions')->where('code', 'guidance.assessments.view')->get()->getRowArray();
        if ($viewPerm !== null && $this->db->table('role_permissions')->where('role', 'employee')->where('permission_id', (int) $viewPerm['id'])->countAllResults() === 0) {
            $this->db->table('role_permissions')->insert([
                'role'          => 'employee',
                'permission_id' => (int) $viewPerm['id'],
            ]);
        }

        // Employee CAN view their own MI result, but CANNOT view another student's MI result
        $ownResult = $mi->getResults((int) $empSub['id'], $this->tenantId, ['id' => $this->employeeUserId]);
        self::assertSame($this->employeePersonId, (int) $ownResult['assignment']['person_id']);

        $this->expect403(fn () => $mi->getResults((int) $studentSub['id'], $this->tenantId, ['id' => $this->employeeUserId]));

        // Guidance counselor CAN still read student MI result
        $counselorView = $mi->getResults((int) $studentSub['id'], $this->tenantId, ['id' => $this->licensedAUserId]);
        self::assertSame($this->studentPersonId, (int) $counselorView['assignment']['person_id']);
    }

    public function testNv19ManagerReassignmentCancelsPendingFullTransferOffer(): void
    {
        $caseId = $this->createCase($this->studentPersonId, $this->licensedAUserId);
        $transferService = new GuidanceTransferService(db: $this->db);

        $transfer = $transferService->requestTransfer(
            $caseId,
            $this->licensedBUserId,
            'full_transfer',
            'Counselor A proposing transfer to B',
            ['id' => $this->licensedAUserId]
        );
        $transferId = (int) $transfer['id'];

        // Manager reassigns case to supervisorUserId while transfer to B is pending
        $transferService->reassignCase(
            $caseId,
            $this->supervisorUserId,
            'Manager urgent caseload balancing',
            ['id' => $this->supervisorUserId]
        );

        // Stale pending transfer must now be cancelled
        $transferRow = (new GuidanceCaseTransferModel($this->db))->find($transferId);
        self::assertSame('cancelled', $transferRow['status']);

        // Even if another pending row existed or B calls respondTransfer, accept cannot override C
        try {
            $transferService->respondTransfer($transferId, true, 'Late acceptance attempt', ['id' => $this->licensedBUserId]);
            self::fail('Expected DomainException blocking acceptance of cancelled/stale transfer.');
        } catch (DomainException $e) {
            self::assertSame(409, $e->getCode());
        }

        $caseRow = (new CounsellingCaseModel($this->db))->find($caseId);
        self::assertSame($this->supervisorUserId, (int) $caseRow['counsellor_user_id']);

        $activeAssignments = (new GuidanceCaseAssignmentModel($this->db))
            ->where('branch_id', $this->tenantId)
            ->where('case_id', $caseId)
            ->where('relinquished_at', null)
            ->findAll();
        self::assertCount(1, $activeAssignments);
        self::assertSame($this->supervisorUserId, (int) $activeAssignments[0]['counsellor_user_id']);
    }

    private function createPerson(string $kind, string $misId): int
    {
        return (int) (new PersonModel($this->db))->insert([
            'branch_id'  => $this->tenantId,
            'kind'       => $kind,
            'mis_id'     => $misId,
            'first_name' => 'Test',
            'last_name'  => $misId,
            'email'      => strtolower($misId) . '@example.com',
        ]);
    }

    private function createUser(string $role, string $username, int $personId): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('user_accounts')->insert([
            'branch_id'  => $this->tenantId,
            'person_id'  => $personId,
            'username'   => $username,
            'role'       => $role,
            'status'     => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function createUserWithPerson(string $kind, string $role, string $prefix): int
    {
        $personId = $this->createPerson($kind, strtoupper($prefix));

        return $this->createUser($role, $prefix, $personId);
    }

    private function registerPractitioner(GuidancePractitionerProfileModel $model, int $userId, string $tier): void
    {
        $user = $this->db->table('user_accounts')->where('id', $userId)->get()->getRowArray();
        $model->insert([
            'branch_id'             => $this->tenantId,
            'person_id'             => (int) $user['person_id'],
            'user_id'               => $userId,
            'credential_tier'       => $tier,
            'license_number'        => $tier === 'counselor_associate' ? null : 'LIC-' . $userId,
            'credential_expiry'     => date('Y-m-d', strtotime('+1 year')),
            'professional_standing' => 'active',
            'service_scope_json'    => json_encode(['counseling', 'psychosocial_support'], JSON_THROW_ON_ERROR),
            'is_active'             => 1,
        ]);
    }

    private function createCase(int $personId, int $ownerUserId): int
    {
        return (int) (new CounsellingCaseModel($this->db))->insert([
            'branch_id'          => $this->tenantId,
            'person_id'          => $personId,
            'counsellor_user_id' => $ownerUserId,
            'case_number'        => 'CASE-' . bin2hex(random_bytes(4)),
            'title'              => 'Audit regression case',
            'category'           => 'personal',
            'status'             => 'open',
            'opened_at'          => date('Y-m-d H:i:s'),
        ]);
    }

    private function psychosocialContactPayload(int $personId, int $caseId): array
    {
        return [
            'person_id'                    => $personId,
            'case_id'                      => $caseId,
            'session_date'                 => date('Y-m-d'),
            'student_name'                 => 'Regression Test Student',
            'course_year'                  => 'BS Psychology - Year 2',
            'referral_source'              => 'walk_in',
            'session_type'                 => 'individual',
            'presenting_concerns'          => 'Calm and responsive; seeking adjustment coaching.',
            'intervention_plan'            => 'Active listening and coping check-in.',
            'privacy_consent_acknowledged' => true,
        ];
    }

    private function counselingContactPayload(int $personId, int $caseId): array
    {
        return [
            'person_id'                    => $personId,
            'case_id'                      => $caseId,
            'session_date'                 => date('Y-m-d'),
            'student_name'                 => 'Regression Test Student',
            'course_year'                  => 'BS Psychology - Year 2',
            'time_started'                 => '09:00',
            'time_ended'                   => '09:45',
            'referral_source'              => 'counselor_initiated',
            'session_type'                 => 'individual',
            'presenting_concerns'          => 'Academic stress management',
            'intervention_plan'            => 'CBT cognitive reframing accepted',
            'privacy_consent_acknowledged' => true,
        ];
    }

    private function expect403(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected 403 DomainException.');
        } catch (DomainException $e) {
            self::assertSame(403, $e->getCode(), 'Expected 403 DomainException, got: ' . $e->getMessage());
        }
    }

    /**
     * Bind AuthenticatedUser transport identity for services calling GuidanceAccessPolicy::resolve().
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function actingAs(int $userId, callable $fn): mixed
    {
        $user = $this->db->table('user_accounts')->where('id', $userId)->get()->getRowArray();
        $now = time();
        session()->set([
            'branch_id' => (int) $user['branch_id'],
            'user'      => [
                'logged_in' => true,
                'id'        => (int) $user['id'],
                'branch_id' => (int) $user['branch_id'],
            ],
            '_auth'     => [
                'started_at'   => $now,
                'last_seen_at' => $now,
                'version'      => (int) ($user['auth_version'] ?? 1),
                'session_id'   => session_id(),
            ],
        ]);
        try {
            return $fn();
        } finally {
            AuthenticatedUser::clear();
            CurrentBranch::set($this->tenantId);
        }
    }
}
