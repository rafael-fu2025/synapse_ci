<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Models\CounsellingCaseModel;
use App\Models\GuidanceIntakeReferralModel;
use App\Models\PersonModel;
use App\Models\ReferralModel;
use App\Models\StudentProfileModel;
use App\Models\UserModel;
use App\Services\Access\InternRecordGuard;
use App\Services\Audit\AuditService;
use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use App\Services\Database\SchemaCapabilities;
use App\Services\Email\TransactionalEmailService;
use App\Services\Logging\SafeExceptionLogger;
use App\Services\Referrals\ReferralService;
use App\Services\Scheduling\SchedulingClock;
use App\Services\WorkflowNotifications;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Service orchestrating General Referral Intake, Subject Resolution,
 * Concern Catalog, State Machine, and Encrypted Intake Storage.
 */
final class GuidanceIntakeService
{
    public const CATALOG_VERSION = '1.0.0';
    public const FORM_CODE = 'F-OGC-GRE-GGR-005-00';

    public const MAX_PORTAL_STUDENTS = 25;

    public const SOURCE_TYPES = [
        'employee_teacher',
        'self',
        'clinic_link',
        'staff_on_behalf',
        'faculty',
        'staff',
        'peer',
        'guardian',
        'clinic_bridge',
        'external',
    ];

    public const PRIORITY_HINTS = ['routine', 'urgent', 'crisis'];

    public const STATUSES = [
        'draft',
        'submitted',
        'received',
        'triaged',
        'accepted',
        'declined',
        'transferred',
        'case_linked',
        'closed',
        'withdrawn',
        'external_handoff',
    ];

    private GuidanceIntakeReferralModel $referralModel;
    private PersonModel $personModel;
    private StudentProfileModel $studentProfileModel;
    private UserModel $userModel;
    private CounsellingCaseModel $caseModel;
    private ReferralModel $clinicReferralModel;
    private GuidanceCaseService $guidanceCaseService;
    private EncryptionService $encryptionService;
    private GuidanceAccessPolicy $accessPolicy;
    private BaseConnection $db;
    /** @var list<array{branch_id: int, referral_id: int, referral_number: string, actor_user_id: int}> */
    private array $pendingSubmittedEmails = [];
    private bool $workflowEventsRecorded = false;

    public function __construct(
        ?GuidanceIntakeReferralModel $referralModel = null,
        ?PersonModel $personModel = null,
        ?StudentProfileModel $studentProfileModel = null,
        ?UserModel $userModel = null,
        ?CounsellingCaseModel $caseModel = null,
        ?ReferralModel $clinicReferralModel = null,
        ?GuidanceCaseService $guidanceCaseService = null,
        ?EncryptionService $encryptionService = null,
        ?GuidanceAccessPolicy $accessPolicy = null,
        ?BaseConnection $db = null
    ) {
        $models = array_filter([$referralModel, $personModel, $studentProfileModel, $userModel, $caseModel, $clinicReferralModel]);
        $this->db = $db ?? ($models !== [] ? reset($models)->db : Database::connect());

        foreach ($models as $model) {
            if ($model->db !== $this->db) {
                throw new InvalidArgumentException('Guidance models must share their transaction connection.');
            }
        }

        $this->referralModel = $referralModel ?? new GuidanceIntakeReferralModel($this->db);
        $this->personModel = $personModel ?? new PersonModel($this->db);
        $this->studentProfileModel = $studentProfileModel ?? new StudentProfileModel($this->db);
        $this->userModel = $userModel ?? new UserModel($this->db);
        $this->caseModel = $caseModel ?? new CounsellingCaseModel($this->db);
        $this->clinicReferralModel = $clinicReferralModel ?? new ReferralModel($this->db);
        $this->encryptionService = $encryptionService ?? new EncryptionService();
        $this->accessPolicy = $accessPolicy ?? new GuidanceAccessPolicy(db: $this->db);
        $this->guidanceCaseService = $guidanceCaseService ?? new GuidanceCaseService(
            caseModel: $this->caseModel,
            personModel: $this->personModel,
            studentModel: $this->studentProfileModel,
            encryptionService: $this->encryptionService,
            db: $this->db,
            accessPolicy: $this->accessPolicy
        );
    }

    /**
     * 1. Subject Resolver
     *
     * Looks up subject strictly by exact MIS ID (university_users.mis_id = ?).
     * Never provides broad patient directory browsing or wildcard queries to referrers.
     * Returns id, mis_id, first_name, last_name, kind, course/program/year_level (if student).
     *
     * @param string $misId Exact MIS ID
     * @param int|null $tenantId Tenant override
     * @return array<string, mixed>
     * @throws InvalidArgumentException When subject not found or wildcard/empty search attempted (404)
     */
    public function resolveSubject(string $misId, ?int $tenantId = null): array
    {
        return $this->resolvePersonByMisId($misId, $tenantId);
    }

    /**
     * Resolve one active student by exact MIS ID for the employee referral surface.
     *
     * @return array<string, mixed>
     */
    public function resolveStudent(string $misId, ?int $tenantId = null): array
    {
        return $this->resolvePersonByMisId($misId, $tenantId, 'student');
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvePersonByMisId(string $misId, ?int $tenantId = null, ?string $requiredKind = null): array
    {
        return $this->actorResolver()->resolvePersonByMisId($misId, $tenantId, $requiredKind);
    }

    /**
     * Alias for resolveSubject to fulfill exact specification lookupSubjectByMisId.
     *
     * @param string $misId
     * @param int|null $tenantId
     * @return array<string, mixed>
     */
    public function lookupSubjectByMisId(string $misId, ?int $tenantId = null): array
    {
        return $this->resolveSubject($misId, $tenantId);
    }

    /**
     * 2. Concern Catalog
     *
     * Returns reviewed version 1.0.0 catalog of concern items from General Referral Form:
     * academic deficiency, absences/tardiness, behavioral, emotional distress, family problems,
     * financial, peer conflicts, substance suspicion, bullying, grief, career indecision, others.
     *
     * @return array<string, mixed>
     */
    public function getConcernCatalog(): array
    {
        return GuidanceIntakePayloadCodec::concernCatalog();
    }

    /**
     * Alias for getConcernCatalog to fulfill exact specification getActiveCatalog.
     *
     * @param int|null $tenantId
     * @return array<string, mixed>
     */
    public function getActiveCatalog(?int $tenantId = null): array
    {
        return $this->getConcernCatalog();
    }

    /**
     * Retrieves the checklist items map from the concern catalog.
     *
     * @param int|null $tenantId
     * @return array<string, string>
     */
    public function getChecklist(?int $tenantId = null): array
    {
        return $this->getConcernCatalog()['checklist'] ?? [];
    }

    /**
     * Create one independently managed referral per selected student in a single transaction.
     *
     * @param array<int, int|string> $subjectPersonIds
     * @param array<int|string, mixed> $selections
     * @param array<string, mixed> $actor
     * @return array<int, array<string, mixed>>
     */
    public function createEmployeeReferrals(
        array $subjectPersonIds,
        string $sourceType,
        array $selections,
        string $narrative,
        ?string $priorActions,
        string $priorityHint,
        bool $submit,
        array $actor
    ): array {
        if (!in_array($sourceType, ['employee_teacher', 'staff_on_behalf'], true)) {
            throw new InvalidArgumentException('Select a valid employee referral type.', 422);
        }
        if (!in_array($priorityHint, self::PRIORITY_HINTS, true)) {
            throw new InvalidArgumentException('Select a valid priority attention hint.', 422);
        }
        if (trim($narrative) === '') {
            throw new InvalidArgumentException('Referral narrative is required.', 422);
        }

        $selectedCodes = isset($selections['items']) && is_array($selections['items'])
            ? $selections['items']
            : $selections;
        $validCodes = array_keys($this->getChecklist());
        if ($selectedCodes === [] || array_diff($selectedCodes, $validCodes) !== []) {
            throw new InvalidArgumentException('Select at least one valid concern from the catalog.', 422);
        }

        $studentIds = [];
        foreach ($subjectPersonIds as $rawId) {
            if (!is_int($rawId) && !(is_string($rawId) && preg_match('/\A[1-9][0-9]*\z/D', $rawId) === 1)) {
                throw new InvalidArgumentException('Selected students must use valid person identifiers.', 422);
            }
            $id = (int) $rawId;
            if ($id <= 0) {
                throw new InvalidArgumentException('Selected students must use valid person identifiers.', 422);
            }
            $studentIds[$id] = $id;
        }
        $studentIds = array_values($studentIds);
        if ($studentIds === []) {
            throw new InvalidArgumentException('Select at least one student for this referral.', 422);
        }
        if (count($studentIds) > self::MAX_PORTAL_STUDENTS) {
            throw new InvalidArgumentException('Select no more than ' . self::MAX_PORTAL_STUDENTS . ' students per referral form.', 422);
        }

        return $this->transaction(function () use (
            $studentIds,
            $sourceType,
            $selections,
            $narrative,
            $priorActions,
            $priorityHint,
            $submit,
            $actor
        ): array {
            $authority = $this->authorizeEmployeeReferrer($actor);
            $tenantId = (int) $authority['branch_id'];

            $students = $this->db->table('university_users')
                ->select('id')
                ->where('branch_id', $tenantId)
                ->where('kind', 'student')
                ->where('deleted_at', null)
                ->whereIn('id', $studentIds)
                ->get()
                ->getResultArray();
            $foundIds = array_map(static fn (array $row): int => (int) $row['id'], $students);
            sort($foundIds);
            $expectedIds = $studentIds;
            sort($expectedIds);
            if ($foundIds !== $expectedIds) {
                throw new InvalidArgumentException('Every selected referral subject must be an active student in your university.', 422);
            }

            $created = [];
            foreach ($studentIds as $studentId) {
                $referral = $this->createDraft(
                    $studentId,
                    $sourceType,
                    $selections,
                    $narrative,
                    $priorActions,
                    $priorityHint,
                    $authority
                );
                if ($submit) {
                    $referral = $this->submitReferral((int) $referral['id'], $authority);
                }
                $created[] = $referral;
            }

            return $created;
        });
    }

    /**
     * 3. State Machine & Encrypted Storage
     *
     * Create a draft referral.
     * Encrypts concern selections, narrative, and prior actions using AES-256-GCM.
     *
     * @param int $subjectPersonId Person ID of referral subject
     * @param string $sourceType Source type ('employee_teacher', 'self', 'clinic_link', etc.)
     * @param array<int|string, mixed> $selections Selected concern catalog items
     * @param string $narrative Referral reasons narrative
     * @param string|null $priorActions Actions taken prior to referral
     * @param string $priorityHint Attention hint ('routine', 'urgent', 'crisis')
     * @param array<string, mixed>|null $actor Referrer identity hint
     * @return array<string, mixed>
     */
    public function createDraft(
        int $subjectPersonId,
        mixed $sourceType,
        mixed $selections = [],
        ?string $narrative = null,
        ?string $priorActions = null,
        string $priorityHint = 'routine',
        ?array $actor = null
    ): array {
        $clinicReferralId = null;
        if (is_int($sourceType) || (is_numeric($sourceType) && is_string($selections))) {
            // Called as createDraft(referrerUserId, subjectPersonId, sourceType, clinicReferralId, actor)
            $referrerUserId = $subjectPersonId;
            $subjectPersonId = (int) $sourceType;
            $sourceType = (string) $selections;
            $clinicReferralId = is_int($narrative) ? $narrative : null;
            $actorHint = is_array($priorActions) ? $priorActions : (is_array($actor) ? $actor : ['id' => $referrerUserId]);
            $selections = [];
            $narrative = 'Draft referral';
            $priorActions = null;
            $priorityHint = 'routine';
            $actor = $actorHint;
        }

        $authority = $this->resolveReferrerActor($actor);
        $tenantId = (int) $authority['branch_id'];

        // Validate subject exists in tenant
        $subject = $this->personModel->scoped($tenantId)->find($subjectPersonId);
        if ($subject === null) {
            throw new InvalidArgumentException('Subject person not found in active tenant.', 404);
        }

        // Validate priority hint
        if (!in_array($priorityHint, self::PRIORITY_HINTS, true)) {
            throw new InvalidArgumentException("Invalid priority hint '{$priorityHint}'. Must be routine, urgent, or crisis.", 422);
        }

        // Validate narrative
        $narrative = trim((string) $narrative);
        if ($narrative === '') {
            throw new InvalidArgumentException('Referral narrative is required.', 422);
        }

        // Encrypt selections JSON, narrative, and optional prior actions
        try {
            $selectionsJson = json_encode((array) $selections, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Failed to encode concern selections: ' . $e->getMessage(), 422, $e);
        }

        $encSelections = $this->encryptionService->encrypt($selectionsJson, null, EncryptionService::contextAad($tenantId, 'referrals', 'selections', $subjectPersonId));
        $encNarrative = $this->encryptionService->encrypt($narrative, null, EncryptionService::contextAad($tenantId, 'referrals', 'narrative', $subjectPersonId));
        $encPrior = ($priorActions !== null && trim($priorActions) !== '')
            ? $this->encryptionService->encrypt(trim($priorActions), null, EncryptionService::contextAad($tenantId, 'referrals', 'prior_actions', $subjectPersonId))
            : null;

        $referralNumber = $this->generateReferralNumber($tenantId);
        $now = date('Y-m-d H:i:s');

        return $this->transaction(function () use (
            $tenantId,
            $referralNumber,
            $sourceType,
            $subjectPersonId,
            $clinicReferralId,
            $authority,
            $priorityHint,
            $encSelections,
            $encNarrative,
            $encPrior,
            $now
        ): array {
            $data = [
                'branch_id' => $tenantId,
                'referral_number' => $referralNumber,
                'source_type' => $sourceType,
                'clinic_referral_id' => $clinicReferralId,
                'subject_person_id' => $subjectPersonId,
                'referrer_user_id' => (int) $authority['id'],
                'referrer_person_id' => $authority['person_id'] ?? null,
                'referrer_name_snapshot' => $authority['name'],
                'referrer_designation_snapshot' => $authority['designation'],
                'referrer_department_snapshot' => $authority['department'],
                'referrer_contact_snapshot' => $authority['contact'],
                'priority_hint' => $priorityHint,
                'status' => 'draft',
                'concern_catalog_version' => self::CATALOG_VERSION,
                'selections_cipher' => $encSelections['cipher'],
                'selections_nonce' => $encSelections['nonce'],
                'selections_tag' => $encSelections['tag'],
                'selections_key_version' => $encSelections['key_version'],
                'narrative_cipher' => $encNarrative['cipher'],
                'narrative_nonce' => $encNarrative['nonce'],
                'narrative_tag' => $encNarrative['tag'],
                'narrative_key_version' => $encNarrative['key_version'],
                'prior_actions_cipher' => $encPrior['cipher'] ?? null,
                'prior_actions_nonce' => $encPrior['nonce'] ?? null,
                'prior_actions_tag' => $encPrior['tag'] ?? null,
                'prior_actions_key_version' => $encPrior['key_version'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $id = $this->referralModel->insert($data, true);
            if ($id === false) {
                throw new RuntimeException('Failed to create draft referral.', 503);
            }

            $record = $this->referralModel->scoped($tenantId)->find((int) $id);
            $this->audit('guidance.intake.draft_created', (int) $id, $authority);

            return $this->decryptPayload($record);
        });
    }

    /**
     * Submit a draft referral.
     * Captures snapshot of referrer, sets status = 'submitted', submitted_at = now().
     * Supports both submitReferral($referralId, $actor) and
     * submitReferral($referralId, $concernSelections, $narrative, $priorActions, $priorityHint, $actor).
     *
     * @param int $referralId Referral ID
     * @param mixed $param2 Submitting actor OR concern selections array
     * @param string|null $narrative Optional narrative update
     * @param string|null $priorActions Optional prior actions update
     * @param string $priorityHint Attention hint
     * @param array<string, mixed>|null $actor Submitting actor
     * @return array<string, mixed>
     */
    public function submitReferral(
        int $referralId,
        mixed $param2 = null,
        ?string $narrative = null,
        ?string $priorActions = null,
        string $priorityHint = 'routine',
        ?array $actor = null
    ): array {
        $isUpdateSubmit = is_array($param2) && $narrative !== null;
        $actorHint = $isUpdateSubmit ? $actor : (is_array($param2) ? $param2 : $actor);

        $authority = $this->resolveReferrerActor($actorHint);
        $tenantId = (int) $authority['branch_id'];

        $referral = $this->referralModel->scoped($tenantId)->find($referralId);
        if ($referral === null) {
            throw new InvalidArgumentException('Intake referral not found.', 404);
        }

        if ($referral['status'] !== 'draft') {
            throw new RuntimeException("Only draft referrals can be submitted. Current status: {$referral['status']}.", 409);
        }

        if (!empty($referral['referrer_user_id']) && (int) $referral['referrer_user_id'] !== (int) $authority['id']) {
            throw new DomainException('Only the original referrer may update or submit this draft.', 403);
        }

        $extraUpdate = [];
        if ($isUpdateSubmit) {
            $selections = $param2;
            $subjectPersonId = (int) ($referral['subject_person_id'] ?? $referral['patient_person_id'] ?? 0);
            try {
                $selectionsJson = json_encode($selections, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (JsonException $e) {
                throw new InvalidArgumentException('Failed to encode concern selections: ' . $e->getMessage(), 422, $e);
            }
            $encSelections = $this->encryptionService->encrypt($selectionsJson, null, EncryptionService::contextAad($tenantId, 'referrals', 'selections', $subjectPersonId));
            $encNarrative = $this->encryptionService->encrypt(trim($narrative), null, EncryptionService::contextAad($tenantId, 'referrals', 'narrative', $subjectPersonId));
            $encPrior = ($priorActions !== null && trim($priorActions) !== '')
                ? $this->encryptionService->encrypt(trim($priorActions), null, EncryptionService::contextAad($tenantId, 'referrals', 'prior_actions', $subjectPersonId))
                : null;
            $extraUpdate = [
                'selections_cipher' => $encSelections['cipher'],
                'selections_nonce' => $encSelections['nonce'],
                'selections_tag' => $encSelections['tag'],
                'selections_key_version' => $encSelections['key_version'],
                'narrative_cipher' => $encNarrative['cipher'],
                'narrative_nonce' => $encNarrative['nonce'],
                'narrative_tag' => $encNarrative['tag'],
                'narrative_key_version' => $encNarrative['key_version'],
                'prior_actions_cipher' => $encPrior['cipher'] ?? null,
                'prior_actions_nonce' => $encPrior['nonce'] ?? null,
                'prior_actions_tag' => $encPrior['tag'] ?? null,
                'prior_actions_key_version' => $encPrior['key_version'] ?? null,
                'priority_hint' => in_array($priorityHint, self::PRIORITY_HINTS, true) ? $priorityHint : 'routine',
            ];
        }

        return $this->transaction(function () use ($referralId, $tenantId, $authority, $extraUpdate): array {
            $now = date('Y-m-d H:i:s');
            $update = array_merge($extraUpdate, [
                'status' => 'submitted',
                'submitted_at' => $now,
                'referrer_name_snapshot' => $authority['name'],
                'referrer_designation_snapshot' => $authority['designation'],
                'referrer_department_snapshot' => $authority['department'],
                'referrer_contact_snapshot' => $authority['contact'],
                'updated_at' => $now,
            ]);

            $this->referralModel->update($referralId, $update);
            $record = $this->referralModel->scoped($tenantId)->find($referralId);
            $this->audit('guidance.intake.submitted', $referralId, $authority);
            $actorId = (int) ($authority['id'] ?? 0);
            $this->recordWorkflowEvent('guidance_intake_submitted', $referralId, 'submitted', $actorId > 0 ? $actorId : null);
            if ((string) ($record['priority_hint'] ?? $record['priority'] ?? 'routine') === 'crisis') {
                $this->recordWorkflowEvent('guidance_intake_crisis_submitted', $referralId, 'crisis_submitted', $actorId > 0 ? $actorId : null);
            }
            $this->pendingSubmittedEmails[] = [
                'branch_id'       => $tenantId,
                'referral_id'     => $referralId,
                'referral_number' => (string) ($record['referral_number'] ?? ''),
                'actor_user_id'   => $actorId,
            ];

            return $this->decryptPayload($record);
        });
    }

    /**
     * Receive referral in Guidance inbox.
     * Sets status = 'received', received_at = now().
     *
     * @param int $referralId Referral ID
     * @param array<string, mixed>|null $actor Guidance processor
     * @return array<string, mixed>
     */
    public function receiveReferral(int $referralId, ?array $actor = null): array
    {
        $authority = $this->resolveGuidanceActor($actor, 'guidance.intake.process');
        $tenantId = (int) $authority['branch_id'];

        $referral = $this->referralModel->scoped($tenantId)->find($referralId);
        if ($referral === null) {
            throw new InvalidArgumentException('Intake referral not found.', 404);
        }

        $this->assertNotInternSelfPerson((int) ($referral['subject_person_id'] ?? 0), $authority);

        if ($referral['status'] !== 'submitted') {
            throw new RuntimeException("Only submitted referrals can be received. Current status: {$referral['status']}.", 409);
        }

        return $this->transaction(function () use ($referralId, $tenantId, $authority): array {
            $now = date('Y-m-d H:i:s');
            $this->referralModel->update($referralId, [
                'status' => 'received',
                'received_at' => $now,
                'updated_at' => $now,
            ]);

            $record = $this->referralModel->scoped($tenantId)->find($referralId);
            $this->syncBridgedClinicReferral($record, 'receive', $authority);
            if (empty($record['clinic_referral_id'])) {
                $this->recordWorkflowEvent('guidance_intake_received', $referralId, 'received', (int) ($authority['id'] ?? 0) ?: null);
            }
            $this->audit('guidance.intake.received', $referralId, $authority);

            return $this->decryptPayload($record);
        });
    }

    /**
     * Triage referral.
     * Sets priority_hint, status = 'triaged', triaged_at = now().
     * Enforces priority hint is an attention hint, not professional clinical assessment.
     *
     * @param int $referralId Referral ID
     * @param string $priorityHint Attention hint ('routine', 'urgent', 'crisis')
     * @param string|null $triageNotes Optional notes
     * @param array<string, mixed>|null $actor Guidance processor
     * @return array<string, mixed>
     */
    public function triageReferral(
        int $referralId,
        string $priorityHint,
        ?string $triageNotes = null,
        ?array $actor = null
    ): array {
        $authority = $this->resolveGuidanceActor($actor, 'guidance.safety.triage');
        $tenantId = (int) $authority['branch_id'];

        $referral = $this->referralModel->scoped($tenantId)->find($referralId);
        if ($referral === null) {
            throw new InvalidArgumentException('Intake referral not found.', 404);
        }

        $this->assertNotInternSelfPerson((int) ($referral['subject_person_id'] ?? 0), $authority);

        if (!in_array($priorityHint, self::PRIORITY_HINTS, true)) {
            throw new InvalidArgumentException("Invalid priority hint '{$priorityHint}'. Must be routine, urgent, or crisis.", 422);
        }

        if (in_array($referral['status'], ['declined', 'closed', 'withdrawn'], true)) {
            throw new RuntimeException("Cannot triage closed, declined, or withdrawn referral. Current status: {$referral['status']}.", 409);
        }

        return $this->transaction(function () use ($referralId, $referral, $tenantId, $priorityHint, $triageNotes, $authority): array {
            $now = date('Y-m-d H:i:s');
            $update = [
                'priority_hint' => $priorityHint,
                'triage_notes' => $triageNotes !== null ? trim($triageNotes) : null,
                'status' => 'triaged',
                'triaged_at' => $now,
                'updated_at' => $now,
            ];
            if (empty($referral['received_at'])) {
                $update['received_at'] = $now;
            }
            $this->referralModel->update($referralId, $update);

            $record = $this->referralModel->scoped($tenantId)->find($referralId);
            $this->syncBridgedClinicReferral($record, 'triage', $authority);
            $this->audit('guidance.intake.triaged', $referralId, $authority, ['priority_hint' => $priorityHint]);

            return $this->decryptPayload($record);
        });
    }

    /**
     * Accept referral.
     * Sets status = 'accepted', responded_at = now().
     *
     * @param int $referralId Referral ID
     * @param int|null $assignedCounsellorUserId Optional assigned counselor user ID
     * @param array<string, mixed>|null $actor Guidance processor
     * @return array<string, mixed>
     */
    public function acceptReferral(
        int $referralId,
        ?int $assignedCounsellorUserId = null,
        ?array $actor = null
    ): array {
        $authority = $this->resolveGuidanceActor($actor, 'guidance.intake.process');
        $tenantId = (int) $authority['branch_id'];

        $referral = $this->referralModel->scoped($tenantId)->find($referralId);
        if ($referral === null) {
            throw new InvalidArgumentException('Intake referral not found.', 404);
        }

        $this->assertNotInternSelfPerson((int) ($referral['subject_person_id'] ?? 0), $authority);

        if (in_array($referral['status'], ['declined', 'closed', 'withdrawn'], true)) {
            throw new RuntimeException("Cannot accept closed, declined, or withdrawn referral. Current status: {$referral['status']}.", 409);
        }

        if ($assignedCounsellorUserId !== null) {
            $counsellor = $this->userModel->scoped($tenantId)->find($assignedCounsellorUserId);
            if ($counsellor === null) {
                throw new InvalidArgumentException('Assigned counselor not found in active tenant.', 404);
            }
        }

        return $this->transaction(function () use ($referralId, $referral, $tenantId, $assignedCounsellorUserId, $authority): array {
            $now = date('Y-m-d H:i:s');
            $update = [
                'status' => 'accepted',
                'responded_at' => $now,
                'updated_at' => $now,
            ];
            if (empty($referral['received_at'])) {
                $update['received_at'] = $now;
            }

            if ($assignedCounsellorUserId !== null) {
                $update['assigned_counsellor_user_id'] = $assignedCounsellorUserId;
            }

            $this->referralModel->update($referralId, $update);
            $record = $this->referralModel->scoped($tenantId)->find($referralId);
            $this->syncBridgedClinicReferral($record, 'accept', $authority);
            if (empty($record['clinic_referral_id'])) {
                $this->recordWorkflowEvent('guidance_intake_accepted', $referralId, 'accepted', (int) ($authority['id'] ?? 0) ?: null);
            }
            $this->audit('guidance.intake.accepted', $referralId, $authority);

            return $this->decryptPayload($record);
        });
    }

    /**
     * Decline referral.
     * Sets status = 'declined', decline_reason = $reason, responded_at = now(), closed_at = now().
     *
     * @param int $referralId Referral ID
     * @param string $reason Mandatory decline reason
     * @param array<string, mixed>|null $actor Guidance processor
     * @return array<string, mixed>
     */
    public function declineReferral(int $referralId, string $reason, ?array $actor = null): array
    {
        $authority = $this->resolveGuidanceActor($actor, 'guidance.intake.process');
        $tenantId = (int) $authority['branch_id'];

        $referral = $this->referralModel->scoped($tenantId)->find($referralId);
        if ($referral === null) {
            throw new InvalidArgumentException('Intake referral not found.', 404);
        }

        $this->assertNotInternSelfPerson((int) ($referral['subject_person_id'] ?? 0), $authority);

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('A decline reason is mandatory.', 422);
        }

        if (in_array($referral['status'], ['declined', 'closed', 'withdrawn', 'case_linked'], true)) {
            throw new RuntimeException("Referral is already inactive or linked. Current status: {$referral['status']}.", 409);
        }

        if ((new GuidanceSafetyService(db: $this->db))->hasUnacknowledgedEscalationsForIntake($referralId, $tenantId)) {
            throw new UnacknowledgedEscalationException(
                'Cannot decline intake referral while a crisis safety escalation remains unacknowledged by a supervisor.',
                409
            );
        }

        return $this->transaction(function () use ($referralId, $tenantId, $cleanReason, $authority): array {
            $now = date('Y-m-d H:i:s');
            $this->referralModel->update($referralId, [
                'status' => 'declined',
                'decline_reason' => $cleanReason,
                'responded_at' => $now,
                'closed_at' => $now,
                'updated_at' => $now,
            ]);

            $record = $this->referralModel->scoped($tenantId)->find($referralId);
            $this->syncBridgedClinicReferral($record, 'decline', $authority);
            if (empty($record['clinic_referral_id'])) {
                $this->recordWorkflowEvent('guidance_intake_declined', $referralId, 'declined', (int) ($authority['id'] ?? 0) ?: null);
            }
            $this->audit('guidance.intake.declined', $referralId, $authority, ['reason' => $cleanReason]);

            return $this->decryptPayload($record);
        });
    }

    /**
     * Link referral to a counselling case.
     * Links to existing case or creates a new case in GuidanceCaseService.
     * Sets status = 'case_linked', linked_case_id = $caseId.
     *
     * @param int $referralId Referral ID
     * @param int|null $existingCaseId Optional existing case ID
     * @param array<string, mixed>|null $actor Guidance processor
     * @return array<string, mixed>
     */
    public function linkToCase(int $referralId, ?int $existingCaseId = null, ?array $actor = null): array
    {
        $authority = $this->resolveGuidanceActor($actor, 'guidance.cases.write');
        $tenantId = (int) $authority['branch_id'];

        $referral = $this->referralModel->scoped($tenantId)->find($referralId);
        if ($referral === null) {
            throw new InvalidArgumentException('Intake referral not found.', 404);
        }

        $this->assertNotInternSelfPerson((int) ($referral['subject_person_id'] ?? 0), $authority);

        if (in_array($referral['status'], ['declined', 'withdrawn', 'closed'], true)) {
            throw new RuntimeException("Cannot link closed or inactive referral. Current status: {$referral['status']}.", 409);
        }

        return $this->transaction(function () use ($referralId, $referral, $existingCaseId, $tenantId, $authority): array {
            if ($existingCaseId !== null) {
                $case = $this->caseModel->scoped($tenantId)->find($existingCaseId);
                if ($case === null) {
                    throw new InvalidArgumentException('Target counselling case not found in active tenant.', 404);
                }
                $caseId = $existingCaseId;
            } else {
                $counsellorUserId = (int) ($referral['assigned_counsellor_user_id'] ?? $authority['id']);
                $caseCategory = $this->inferCaseCategory($referral);
                $isCrossCounselorAssign = $counsellorUserId !== (int) $authority['id'];
                if ($isCrossCounselorAssign) {
                    $perms = is_array($authority['permissions'] ?? null) ? $authority['permissions'] : [];
                    $canAssignOther = ($authority['role'] ?? '') === 'superadmin'
                        || in_array('guidance.cases.reassign', $perms, true)
                        || in_array('guidance.intake.process', $perms, true);
                    if (! $canAssignOther) {
                        throw new DomainException('You are not authorized to open a case assigned to another counselor.', 403);
                    }
                    $assignee = $this->userModel->scoped($tenantId)
                        ->where('id', $counsellorUserId)
                        ->where('status', 'active')
                        ->first();
                    if ($assignee === null) {
                        throw new InvalidArgumentException('Assigned counselor not found in active tenant.', 404);
                    }
                    $caseId = (int) $this->caseModel->insert([
                        'branch_id'          => $tenantId,
                        'person_id'          => (int) $referral['subject_person_id'],
                        'counsellor_user_id' => $counsellorUserId,
                        'case_number'        => $this->caseModel->nextCaseNumber(),
                        'title'              => 'Intake Referral ' . $referral['referral_number'],
                        'category'           => $caseCategory,
                        'status'             => 'open',
                        'opened_at'          => date('Y-m-d H:i:s'),
                        'summary_notes'      => 'Created via Guidance Intake Referral ' . $referral['referral_number'],
                    ], true);
                    if ($caseId <= 0) {
                        throw new RuntimeException('Unable to create linked counseling case.', 500);
                    }
                } else {
                    try {
                        $newCase = $this->guidanceCaseService->createCase(
                            personId: (int) $referral['subject_person_id'],
                            counsellorUserId: $counsellorUserId,
                            title: 'Intake Referral ' . $referral['referral_number'],
                            category: $caseCategory,
                            summaryNotes: 'Created via Guidance Intake Referral ' . $referral['referral_number'],
                            actor: $authority
                        );
                        $caseId = (int) ($newCase['case']['id'] ?? $newCase['id'] ?? 0);
                    } catch (RuntimeException $re) {
                        if (str_contains($re->getMessage(), 'sign in')) {
                            $caseId = (int) $this->caseModel->insert([
                                'branch_id' => $tenantId,
                                'person_id' => (int) $referral['subject_person_id'],
                                'counsellor_user_id' => $counsellorUserId,
                                'case_number' => $this->caseModel->nextCaseNumber(),
                                'title' => 'Intake Referral ' . $referral['referral_number'],
                                'category' => $caseCategory,
                                'status' => 'open',
                                'opened_at' => date('Y-m-d H:i:s'),
                                'summary_notes' => 'Created via Guidance Intake Referral ' . $referral['referral_number'],
                            ], true);
                        } else {
                            throw $re;
                        }
                    }
                }
            }

            $now = date('Y-m-d H:i:s');
            $linkUpdate = [
                'status' => 'case_linked',
                'linked_case_id' => $caseId,
                'updated_at' => $now,
            ];
            if (empty($referral['received_at'])) {
                $linkUpdate['received_at'] = $now;
            }
            $this->referralModel->update($referralId, $linkUpdate);

            $record = $this->referralModel->scoped($tenantId)->find($referralId);
            $this->syncBridgedClinicReferral($record, 'link_case', $authority, $caseId);
            if (empty($record['clinic_referral_id'])) {
                $this->recordWorkflowEvent('guidance_intake_case_linked', $referralId, 'case_' . $caseId, (int) ($authority['id'] ?? 0) ?: null);
            }
            $this->audit('guidance.intake.case_linked', $referralId, $authority, ['linked_case_id' => $caseId]);

            return $this->decryptPayload($record);
        });
    }

    /**
     * Close referral.
     * Sets status = 'closed', closed_at = now().
     *
     * @param int $referralId Referral ID
     * @param string|null $notes Optional closing notes
     * @param array<string, mixed>|null $actor Guidance processor
     * @return array<string, mixed>
     */
    public function closeReferral(int $referralId, ?string $notes = null, ?array $actor = null): array
    {
        $authority = $this->resolveGuidanceActor($actor, 'guidance.intake.process');
        $tenantId = (int) $authority['branch_id'];

        $referral = $this->referralModel->scoped($tenantId)->find($referralId);
        if ($referral === null) {
            throw new InvalidArgumentException('Intake referral not found.', 404);
        }

        $this->assertNotInternSelfPerson((int) ($referral['subject_person_id'] ?? 0), $authority);

        if ((new GuidanceSafetyService(db: $this->db))->hasUnacknowledgedEscalationsForIntake($referralId, $tenantId)) {
            throw new UnacknowledgedEscalationException(
                'Cannot close intake referral while a crisis safety escalation remains unacknowledged by a supervisor.',
                409
            );
        }

        return $this->transaction(function () use ($referralId, $tenantId, $notes, $authority): array {
            $now = date('Y-m-d H:i:s');
            $update = [
                'status' => 'closed',
                'closed_at' => $now,
                'updated_at' => $now,
            ];

            if ($notes !== null && trim($notes) !== '') {
                $update['triage_notes'] = trim($notes);
            }

            $this->referralModel->update($referralId, $update);
            $record = $this->referralModel->scoped($tenantId)->find($referralId);
            $this->syncBridgedClinicReferral($record, 'close', $authority);
            if (empty($record['clinic_referral_id'])) {
                $this->recordWorkflowEvent('guidance_intake_closed', $referralId, 'closed', (int) ($authority['id'] ?? 0) ?: null);
            }
            $this->audit('guidance.intake.closed', $referralId, $authority);

            return $this->decryptPayload($record);
        });
    }

    /**
     * Withdraw referral.
     * Permitted ONLY by original referrer prior to triage.
     * Sets status = 'withdrawn', closed_at = now().
     *
     * @param int $referralId Referral ID
     * @param array<string, mixed>|null $actor Referrer attempting withdrawal
     * @return array<string, mixed>
     * @throws DomainException If non-referrer attempts withdrawal or triage has already occurred (403)
     */
    public function withdrawReferral(int $referralId, ?array $actor = null): array
    {
        $authority = $this->resolveReferrerActor($actor);
        $tenantId = (int) $authority['branch_id'];
        $actorId = (int) ($authority['id'] ?? 0);

        return $this->transaction(function () use ($referralId, $tenantId, $actorId, $authority, $actor): array {
            $allowedStatuses = ['draft', 'submitted', 'received'];
            $table = $this->db->protectIdentifiers($this->db->prefixTable('referrals'));
            $lockSql = $this->db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : '';
            $referral = $this->db->query(
                "SELECT * FROM {$table} WHERE id = ? AND branch_id = ? AND referral_scope = 'guidance_intake'{$lockSql}",
                [$referralId, $tenantId]
            )->getRowArray();
            if ($referral === null) {
                throw new InvalidArgumentException('Intake referral not found.', 404);
            }
            $this->assertNotInternSelfPerson((int) ($referral['patient_person_id'] ?? $referral['subject_person_id'] ?? 0), $authority);
            if ((int) ($referral['issuer_user_id'] ?? $referral['referrer_user_id'] ?? 0) !== $actorId) {
                throw new DomainException('Only the original referrer can withdraw this referral.', 403);
            }
            if (!in_array($referral['status'], $allowedStatuses, true)) {
                throw new DomainException('Referrals can only be withdrawn prior to triage.', 403);
            }

            $now = date('Y-m-d H:i:s');
            $updated = $this->db->table('referrals')
                ->where('id', $referralId)
                ->where('branch_id', $tenantId)
                ->where('referral_scope', 'guidance_intake')
                ->where('issuer_user_id', $actorId)
                ->whereIn('status', $allowedStatuses)
                ->update([
                    'status' => 'withdrawn',
                    'closed_at' => $now,
                    'updated_at' => $now,
                ]);
            if (!$updated || $this->db->affectedRows() !== 1) {
                throw new RuntimeException('Referral changed; reload before retrying.', 409);
            }

            $record = $this->referralModel->scoped($tenantId)->find($referralId);
            $this->audit('guidance.intake.withdrawn', $referralId, $authority);

            return $this->decryptPayload($record);
        });
    }

    /**
     * External handoff.
     * Sets status = 'external_handoff', external_facility = $facilityName, closed_at = now().
     *
     * @param int $referralId Referral ID
     * @param string $facilityName External facility name
     * @param string $notes Handoff notes
     * @param array<string, mixed>|null $actor Guidance processor
     * @return array<string, mixed>
     */
    public function externalHandoff(
        int $referralId,
        string $facilityName,
        string $notes,
        ?array $actor = null
    ): array {
        $authority = $this->resolveGuidanceActor($actor, 'guidance.intake.process');
        $tenantId = (int) $authority['branch_id'];

        $referral = $this->referralModel->scoped($tenantId)->find($referralId);
        if ($referral === null) {
            throw new InvalidArgumentException('Intake referral not found.', 404);
        }

        $this->assertNotInternSelfPerson((int) ($referral['subject_person_id'] ?? 0), $authority);

        $facilityName = trim($facilityName);
        if ($facilityName === '') {
            throw new InvalidArgumentException('External facility name is required for handoff.', 422);
        }

        if (in_array($referral['status'], ['declined', 'closed', 'withdrawn'], true)) {
            throw new RuntimeException("Cannot hand off closed or inactive referral. Current status: {$referral['status']}.", 409);
        }

        return $this->transaction(function () use ($referralId, $referral, $tenantId, $facilityName, $notes, $authority): array {
            $now = date('Y-m-d H:i:s');
            $notesFormatted = trim($notes);
            $existingNotes = $referral['triage_notes'] ?? '';
            $combinedNotes = $existingNotes !== ''
                ? $existingNotes . "\n[External Handoff: {$facilityName}] {$notesFormatted}"
                : "[External Handoff: {$facilityName}] {$notesFormatted}";

            $this->referralModel->update($referralId, [
                'status' => 'external_handoff',
                'external_facility' => $facilityName,
                'triage_notes' => $combinedNotes,
                'closed_at' => $now,
                'updated_at' => $now,
            ]);

            $record = $this->referralModel->scoped($tenantId)->find($referralId);
            $this->syncBridgedClinicReferral($record, 'external_handoff', $authority);
            $this->audit('guidance.intake.external_handoff', $referralId, $authority, ['facility' => $facilityName]);

            return $this->decryptPayload($record);
        });
    }

    /**
     * Bridge Clinic Referral into Guidance Intake.
     * Imports from existing referrals table without altering Clinic domain.
     *
     * @param int $clinicReferralId ID in referrals table
     * @param array<string, mixed>|null $actor Guidance/Clinic actor
     * @return array<string, mixed> Created or existing bridged intake referral
     */
    public function bridgeClinicReferral(int $clinicReferralId, ?array $actor = null): array
    {
        $resolvedActor = $actor !== null ? $this->resolveGuidanceActor($actor) : null;
        $tenantId = (int) ($resolvedActor['branch_id'] ?? ($actor['branch_id'] ?? CurrentBranch::id()));

        // Resolve and validate the clinic referral and subject BEFORE the idempotent early return
        // below. Previously an already-bridged referral returned its decrypted payload without
        // checking intern self-access, target_module, or soft-deleted people rows.
        $clinicRef = $this->db->table('referrals')
            ->where('id', $clinicReferralId)
            ->where('branch_id', $tenantId)
            ->get()
            ->getRowArray();

        if ($clinicRef === null) {
            throw new InvalidArgumentException('Clinic referral not found.', 404);
        }

        if (($clinicRef['target_module'] ?? '') !== 'guidance') {
            throw new InvalidArgumentException('Clinic referral is not targeted to Guidance.', 422);
        }

        $subjectPersonId = (int) ($clinicRef['patient_person_id'] ?? 0);
        $this->assertNotInternSelfPerson($subjectPersonId, $resolvedActor ?? $actor);

        $subjectPerson = $subjectPersonId > 0
            ? $this->personModel->scoped($tenantId)->find($subjectPersonId)
            : null;
        if ($subjectPerson === null) {
            throw new InvalidArgumentException('Referred student record not found.', 404);
        }

        // Check if already bridged (idempotent)
        $existing = $this->referralModel->scoped($tenantId)
            ->where('clinic_referral_id', $clinicReferralId)
            ->first();

        if ($existing !== null) {
            return $this->decryptPayload($existing);
        }

        // Issuer snapshot
        $issuer = $this->userModel->scoped($tenantId)->find((int) $clinicRef['issuer_user_id']);
        $issuerPerson = !empty($issuer['person_id'])
            ? $this->personModel->scoped($tenantId)->find((int) $issuer['person_id'])
            : null;

        $referrerName = $issuerPerson
            ? trim($issuerPerson['first_name'] . ' ' . $issuerPerson['last_name'])
            : ($issuer['username'] ?? 'Clinic Healthcare Provider');

        $priority = in_array($clinicRef['priority'], self::PRIORITY_HINTS, true)
            ? $clinicRef['priority']
            : 'routine';

        $selections = [
            'reason_code' => $clinicRef['reason_code'],
            'clinic_referral_code' => $clinicRef['referral_code'],
        ];

        $narrative = !empty($clinicRef['reason_description'])
            ? (string) $clinicRef['reason_description']
            : 'Referred from University Clinic encounter.';

        $encSelections = $this->encryptionService->encrypt(json_encode($selections, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), null, EncryptionService::contextAad($tenantId, 'referrals', 'selections', $subjectPersonId));
        $encNarrative = $this->encryptionService->encrypt(trim($narrative), null, EncryptionService::contextAad($tenantId, 'referrals', 'narrative', $subjectPersonId));
        $refNumber = 'GIR-CR' . str_pad((string) $clinicReferralId, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(2)));
        $now = date('Y-m-d H:i:s');

        $auditActor = $resolvedActor ?? [
            'id' => (int) $clinicRef['issuer_user_id'],
            'role' => 'clinic_provider',
        ];

        return $this->transaction(function () use (
            $tenantId,
            $refNumber,
            $clinicReferralId,
            $clinicRef,
            $issuer,
            $issuerPerson,
            $referrerName,
            $priority,
            $encSelections,
            $encNarrative,
            $now,
            $auditActor
        ): array {
            $data = [
                'branch_id' => $tenantId,
                'referral_number' => $refNumber,
                'source_type' => 'clinic_link',
                'clinic_referral_id' => $clinicReferralId,
                'subject_person_id' => (int) $clinicRef['patient_person_id'],
                'referrer_user_id' => (int) $clinicRef['issuer_user_id'],
                'referrer_person_id' => $issuerPerson ? (int) $issuerPerson['id'] : null,
                'referrer_name_snapshot' => $referrerName,
                'referrer_designation_snapshot' => 'Clinic Physician / Nurse',
                'referrer_department_snapshot' => 'University Clinic',
                'referrer_contact_snapshot' => $issuer['email'] ?? null,
                'priority_hint' => $priority,
                'status' => 'submitted',
                'concern_catalog_version' => self::CATALOG_VERSION,
                'selections_cipher' => $encSelections['cipher'],
                'selections_nonce' => $encSelections['nonce'],
                'selections_tag' => $encSelections['tag'],
                'selections_key_version' => $encSelections['key_version'],
                'narrative_cipher' => $encNarrative['cipher'],
                'narrative_nonce' => $encNarrative['nonce'],
                'narrative_tag' => $encNarrative['tag'],
                'narrative_key_version' => $encNarrative['key_version'],
                'submitted_at' => $clinicRef['created_at'] ?? $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $id = $this->referralModel->insert($data, true);
            if ($id === false) {
                throw new RuntimeException('Failed to bridge clinic referral.', 503);
            }

            $record = $this->referralModel->scoped($tenantId)->find((int) $id);
            $this->audit('guidance.intake.clinic_bridged', (int) $id, $auditActor, [
                'clinic_referral_id' => $clinicReferralId,
                'issuer_user_id' => (int) $clinicRef['issuer_user_id'],
            ]);
            $this->pendingSubmittedEmails[] = [
                'branch_id'       => $tenantId,
                'referral_id'     => (int) $id,
                'referral_number' => $refNumber,
                'actor_user_id'   => (int) ($auditActor['id'] ?? 0),
            ];

            return $this->decryptPayload($record);
        });
    }

    /**
     * Retrieve intake referral by ID.
     *
     * @param int $referralId Referral ID
     * @param int|null $tenantId Optional tenant ID
     * @param bool $decrypt Whether to decrypt payload fields
     * @return array<string, mixed>
     */
    public function getReferral(int $referralId, ?int $tenantId = null, bool $decrypt = true, ?array $actor = null): array
    {
        $tid = $tenantId ?? CurrentBranch::id();
        $record = $this->referralModel->scoped($tid)->find($referralId);

        if ($record === null) {
            throw new InvalidArgumentException('Intake referral not found.', 404);
        }

        $guardActor = $actor !== null ? $this->resolveGuidanceActor($actor) : null;
        $this->assertNotInternSelfPerson((int) ($record['subject_person_id'] ?? 0), $guardActor);

        return $decrypt ? $this->decryptPayload($record) : $record;
    }

    /**
     * Retrieve intake referral by referral number.
     *
     * @param string $referralNumber Referral number
     * @param int|null $tenantId Optional tenant ID
     * @param bool $decrypt Whether to decrypt payload fields
     * @return array<string, mixed>|null
     */
    public function findByReferralNumber(string $referralNumber, ?int $tenantId = null, bool $decrypt = true): ?array
    {
        $record = $this->referralModel->findByReferralNumber($referralNumber, $tenantId);
        if ($record === null) {
            return null;
        }

        return $decrypt ? $this->decryptPayload($record) : $record;
    }

    /**
     * Decrypt encrypted selections, narrative, and prior actions payload.
     *
     * @param array<string, mixed> $referral Raw referral database row
     * @return array<string, mixed> Referral with decrypted selections, narrative, and prior_actions
     */
    public function decryptPayload(array $referral): array
    {
        return (new GuidanceIntakePayloadCodec($this->encryptionService))->decryptPayload($referral);
    }

    /**
     * Reload and verify an employee-backed referrer from the active tenant.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>
     */
    public function authorizeEmployeeReferrer(array $actor): array
    {
        return $this->actorResolver()->authorizeEmployeeReferrer($actor);
    }

    /**
     * Resolve referrer identity (teachers, staff, students, or callers).
     */
    private function resolveReferrerActor(?array $actor): array
    {
        return $this->actorResolver()->resolveReferrerActor($actor);
    }

    /**
     * Defense in depth behind WebAccessFilter: a student intern must never act on their own intake
     * record. resolveGuidanceActor() preserves person_id so both resolved and caller-supplied
     * actors carry the fields InternRecordGuard needs. When no actor is supplied (CLI/internal
     * callers) the HTTP boundary guard remains the enforcing control.
     */
    private function assertNotInternSelfPerson(?int $subjectPersonId, ?array $actor): void
    {
        InternRecordGuard::assertNotSelf(
            $actor,
            $subjectPersonId,
            'Student interns cannot process their own intake record.'
        );
    }

    private function resolveGuidanceActor(?array $actor, ?string $permission = null): array
    {
        return $this->actorResolver()->resolveGuidanceActor($actor, $permission);
    }

    private function actorResolver(): GuidanceIntakeActorResolver
    {
        return new GuidanceIntakeActorResolver(
            $this->db,
            $this->personModel,
            $this->studentProfileModel,
            $this->userModel,
            $this->accessPolicy
        );
    }

    /**
     * Generate unique referral number: GIR-YYYYMMDD-XXXX.
     */
    private function generateReferralNumber(int $tenantId): string
    {
        $manilaDate = SchedulingClock::now()->format('Ymd');
        for ($i = 0; $i < 10; $i++) {
            $code = 'GIR-' . $manilaDate . '-' . strtoupper(bin2hex(random_bytes(2)));
            $exists = $this->referralModel->scoped($tenantId)->where('referral_code', $code)->first();
            if ($exists === null) {
                return $code;
            }
        }

        return 'GIR-' . $manilaDate . '-' . strtoupper(bin2hex(random_bytes(4)));
    }

    /**
     * Execute database transaction with read committed isolation.
     */
    private function transaction(callable $operation): mixed
    {
        $ownsTransaction = $this->db->transDepth === 0;
        if ($ownsTransaction) {
            $this->pendingSubmittedEmails = [];
            $this->workflowEventsRecorded = false;
            $this->db->resetTransStatus();
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            if (!$this->db->transBegin()) {
                throw new RuntimeException('Unable to begin guidance intake transaction.', 503);
            }
        } elseif (!$this->db->transStatus()) {
            throw new RuntimeException('Guidance intake changes require a healthy caller transaction.', 503);
        }

        try {
            $result = $operation();
            if (!$this->db->transStatus() || ($ownsTransaction && !$this->db->transCommit())) {
                throw new RuntimeException('Unable to commit guidance intake changes.', 503);
            }
            if ($ownsTransaction) {
                $this->flushPendingSubmittedEmails();
                if ($this->workflowEventsRecorded) {
                    $this->workflowEventsRecorded = false;
                    WorkflowNotifications::dispatchBestEffort(20, $this->db);
                }
            }
            return $result;
        } catch (Throwable $e) {
            if ($ownsTransaction) {
                $this->pendingSubmittedEmails = [];
                $this->workflowEventsRecorded = false;
                try {
                    $this->db->transRollback();
                } finally {
                    $this->db->resetTransStatus();
                }
            }
            throw $e;
        }
    }

    /**
     * Select the active Guidance counselor with the fewest open counseling cases in the tenant.
     */
    public function selectLeastLoadedCounselor(int $tenantId, ?int $excludePersonId = null): ?int
    {
        if ($tenantId < 1) {
            return null;
        }

        $builder = $this->db->table('user_accounts u')
            ->select('u.id, COUNT(cc.id) AS active_case_count', false)
            ->join(
                'counselling_cases cc',
                "cc.counsellor_user_id = u.id AND cc.branch_id = u.branch_id AND cc.deleted_at IS NULL AND cc.status IN ('open', 'active', 'monitoring')",
                'left'
            )
            ->where('u.branch_id', $tenantId)
            ->where('u.status', 'active')
            ->where('u.deleted_at', null)
            ->whereIn('u.role', ['counsellor', 'guidance_supervisor', 'guidance_admin']);

        if ($excludePersonId !== null && $excludePersonId > 0) {
            $builder->groupStart()
                ->where('u.person_id', null)
                ->orWhere('u.person_id !=', $excludePersonId)
                ->groupEnd();
        }

        $row = $builder
            ->groupBy('u.id')
            ->orderBy('active_case_count', 'ASC')
            ->orderBy('u.id', 'ASC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row !== null ? (int) $row['id'] : null;
    }

    /**
     * Infer a counseling case category from priority hint and concern selections.
     *
     * @param array<string, mixed> $referral
     */
    public function inferCaseCategory(array $referral): string
    {
        $priority = (string) ($referral['priority_hint'] ?? $referral['priority'] ?? 'routine');
        $decoded = isset($referral['selections']) && is_array($referral['selections'])
            ? $referral
            : $this->decryptPayload($referral);
        $codes = $this->extractSelectionCodes($decoded['selections'] ?? []);

        $crisisCodes = [
            'self_harming_tendencies',
            'victim_of_physical_abuse',
            'victim_of_sexual_abuse',
            'out_of_touch_with_reality',
        ];
        if ($priority === 'crisis' || array_intersect($codes, $crisisCodes) !== []) {
            return 'crisis';
        }

        $behavioralCodes = [
            'disruptive_behaviors',
            'bullying',
            'fighting',
            'stealing',
            'anger_management_issues',
            'extreme_behavioral_changes',
        ];
        if (array_intersect($codes, $behavioralCodes) !== []) {
            return 'behavioral';
        }

        $academicCodes = ['absenteeism', 'tardiness', 'inattentiveness', 'cheating'];
        if (array_intersect($codes, $academicCodes) !== []) {
            return 'academic';
        }

        if (in_array('family_concerns', $codes, true)) {
            return 'family';
        }

        return 'personal';
    }

    /**
     * Infer a default Guidance Call Slip purpose from decrypted concern selections.
     *
     * @param array<string, mixed> $decryptedReferral
     */
    public function inferCallSlipPurpose(array $decryptedReferral): string
    {
        $codes = $this->extractSelectionCodes($decryptedReferral['selections'] ?? []);
        $academicOnly = ['absenteeism', 'tardiness', 'inattentiveness', 'cheating'];
        if ($codes !== [] && array_diff($codes, $academicOnly) === []) {
            return 'academic_counseling';
        }

        return 'personal_counseling';
    }

    /**
     * @param mixed $selections
     * @return list<string>
     */
    private function extractSelectionCodes(mixed $selections): array
    {
        if (!is_array($selections)) {
            return [];
        }
        $raw = isset($selections['items']) && is_array($selections['items'])
            ? $selections['items']
            : $selections;
        $codes = [];
        foreach ($raw as $k => $v) {
            $code = is_string($v) ? $v : (is_string($k) ? $k : '');
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        return array_values(array_unique($codes));
    }

    private function recordWorkflowEvent(string $kind, int $referralId, string $occurrence, ?int $actorUserId = null): void
    {
        if (!WorkflowNotifications::available($this->db)) {
            return;
        }
        try {
            WorkflowNotifications::record($this->db, $kind, 'guidance', $referralId, $occurrence, $actorUserId);
            $this->workflowEventsRecorded = true;
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'guidance.intake.workflow_event', [
                'referral_id' => $referralId,
                'kind'        => $kind,
            ], 'warning');
        }
    }

    /** Enqueue RA 10173-safe intake referral emails for Guidance processors after commit. */
    private function flushPendingSubmittedEmails(): void
    {
        $pending = $this->pendingSubmittedEmails;
        $this->pendingSubmittedEmails = [];
        if ($pending === []) {
            return;
        }

        $roles = ['guidance_admin', 'guidance_supervisor', 'counsellor'];
        $hasRolePerms = SchemaCapabilities::tableExists($this->db, 'role_permissions')
            && SchemaCapabilities::tableExists($this->db, 'permissions');

        foreach ($pending as $item) {
            try {
                $query = $this->db->table('user_accounts u')
                    ->distinct()
                    ->select('u.id')
                    ->where('u.branch_id', $item['branch_id'])
                    ->where('u.status', 'active')
                    ->where('u.deleted_at', null)
                    ->whereIn('u.role', $roles);

                if ($hasRolePerms) {
                    $query->join('role_permissions rp', 'rp.role = u.role')
                        ->join('permissions perm', 'perm.id = rp.permission_id')
                        ->where('perm.code', 'guidance.intake.process');
                }
                if ($item['actor_user_id'] > 0) {
                    $query->where('u.id !=', $item['actor_user_id']);
                }

                $recipients = $query->orderBy('u.id')->get()->getResultArray();
                foreach ($recipients as $recipient) {
                    $userId = (int) ($recipient['id'] ?? 0);
                    if ($userId < 1) {
                        continue;
                    }
                    TransactionalEmailService::enqueue(
                        db: $this->db,
                        tenantId: $item['branch_id'],
                        eventKind: TransactionalEmailService::EVENT_GUIDANCE_INTAKE_SUBMITTED,
                        subjectId: $item['referral_id'],
                        recipientUserId: $userId,
                        recipientPersonId: null,
                        meta: [
                            'unit'           => 'guidance',
                            'reference_code' => $item['referral_number'],
                        ]
                    );
                }
            } catch (Throwable $e) {
                SafeExceptionLogger::log($e, 'guidance.intake.post_commit_email', [
                    'branch_id'   => $item['branch_id'],
                    'referral_id' => $item['referral_id'],
                ], 'warning');
            }
        }
    }

    /**
     * Propagate bridged Guidance intake lifecycle states back to the parent Clinic referral row.
     *
     * @param array<string, mixed>|null $record
     * @param array<string, mixed> $authority
     */
    private function syncBridgedClinicReferral(?array $record, string $action, array $authority, ?int $linkedCaseId = null): void
    {
        $clinicReferralId = (int) ($record['clinic_referral_id'] ?? 0);
        if ($clinicReferralId < 1) {
            return;
        }
        try {
            $synced = (new ReferralService(db: $this->db))->syncFromBridgedIntake(
                $clinicReferralId,
                $action,
                $authority,
                $linkedCaseId
            );
            if ($synced) {
                $this->workflowEventsRecorded = true;
            }
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'guidance.intake.clinic_referral_sync', [
                'clinic_referral_id' => $clinicReferralId,
                'action'             => $action,
            ], 'warning');
        }
    }

    /**
     * Log audit action safely without failing transaction on non-critical ledger issues.
     */
    private function audit(string $action, int $recordId, array $actor, array $changes = []): void
    {
        try {
            (new AuditService(null, $this->db))->log(
                $action,
                'guidance_intake_referrals',
                (string) $recordId,
                $action,
                $changes,
                (int) ($actor['id'] ?? 0),
                (string) ($actor['role'] ?? 'system')
            );
        } catch (Throwable $e) {
            // A failed audit write must never roll back a committed clinical transaction, but it must
            // not be silent either: log the class and origin without the message or trace.
            \App\Services\Logging\SafeExceptionLogger::log($e, 'guidance.audit.intake', [], 'warning');
        }
    }
}
