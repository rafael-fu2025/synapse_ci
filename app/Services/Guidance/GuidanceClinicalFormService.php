<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Models\CounsellingCaseModel;
use App\Models\CounsellingNoteModel;
use App\Models\CounsellingSessionModel;
use App\Models\GuidanceAppointmentModel;
use App\Models\GuidanceEpisodeModel;
use App\Models\GuidanceFormAttestationModel;
use App\Models\GuidanceFormDefinitionModel;
use App\Models\GuidanceFormDefinitionRevisionModel;
use App\Models\GuidanceFormDraftModel;
use App\Models\GuidanceFormInstanceModel;
use App\Models\GuidanceFormRevisionModel;
use App\Models\GuidancePractitionerProfileModel;
use App\Models\GuidanceSupervisionAssignmentModel;
use App\Models\PersonModel;
use App\Models\StudentProfileModel;
use App\Models\UserModel;
use App\Services\Audit\AuditService;
use App\Services\Crypto\EncryptionService;
use App\Services\Crypto\GuidanceFormCipher;
use App\Services\Scheduling\SchedulingClock;
use App\Services\CurrentBranch;
use App\Services\Email\TransactionalEmailService;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Service managing clinical controlled guidance forms:
 * - Psychosocial Support Interview (F-OGC-GPS-PIF-008-00)
 * - Psychosocial Support Contact (F-OGC-GPS-PCF-008-00)
 * - Counseling Contact Sheet (F-OGC-GCS-CCF-009-00)
 *
 * Implements strict clinical practitioner credential checks, associate co-sign workflow,
 * AES-256-GCM cipher encryption with bound AAD, and integration with counseling cases and sessions.
 */
class GuidanceClinicalFormService
{
    public const FORM_PSYCHOSOCIAL_INTERVIEW = 'psychosocial_support_interview';
    public const FORM_PSYCHOSOCIAL_CONTACT   = 'psychosocial_support_contact';
    public const FORM_COUNSELING_CONTACT     = 'counseling_contact_sheet';

    public const CANONICAL_FORM_KEYS = [
        self::FORM_PSYCHOSOCIAL_INTERVIEW => 'F-OGC-GPS-PIF-008-00',
        self::FORM_PSYCHOSOCIAL_CONTACT   => 'F-OGC-GPS-PCF-008-00',
        self::FORM_COUNSELING_CONTACT     => 'F-OGC-GCS-CCF-009-00',
    ];

    public const FORM_CODES_TO_KEYS = [
        'F-OGC-GPS-PIF-008-00' => self::FORM_PSYCHOSOCIAL_INTERVIEW,
        'F-OGC-GPS-PCF-008-00' => self::FORM_PSYCHOSOCIAL_CONTACT,
        'F-OGC-GCS-CCF-009-00' => self::FORM_COUNSELING_CONTACT,
    ];

    private GuidanceFormInstanceModel $instanceModel;
    private GuidanceFormDraftModel $draftModel;
    private GuidanceFormRevisionModel $revisionModel;
    private GuidanceFormAttestationModel $attestationModel;
    private GuidancePractitionerProfileModel $profileModel;
    private GuidanceSupervisionAssignmentModel $supervisionModel;
    private CounsellingCaseModel $caseModel;
    private CounsellingSessionModel $sessionModel;
    private CounsellingNoteModel $noteModel;
    private GuidanceEpisodeModel $episodeModel;
    private GuidanceAppointmentModel $appointmentModel;
    private PersonModel $personModel;
    private StudentProfileModel $studentModel;
    private UserModel $userModel;

    private GuidancePractitionerService $practitionerService;
    private GuidanceAccessPolicy $accessPolicy;
    private GuidanceFormContextPolicy $contextPolicy;
    private GuidanceFormDefinitionService $definitionService;
    private FormAttestationService $attestationService;
    private GuidanceFormCipher $cipher;
    private EncryptionService $encryptionService;
    private BaseConnection $db;

    public function __construct(
        ?GuidanceFormInstanceModel $instanceModel = null,
        ?GuidanceFormDraftModel $draftModel = null,
        ?GuidanceFormRevisionModel $revisionModel = null,
        ?GuidanceFormAttestationModel $attestationModel = null,
        ?GuidancePractitionerProfileModel $profileModel = null,
        ?GuidanceSupervisionAssignmentModel $supervisionModel = null,
        ?CounsellingCaseModel $caseModel = null,
        ?CounsellingSessionModel $sessionModel = null,
        ?CounsellingNoteModel $noteModel = null,
        ?GuidanceEpisodeModel $episodeModel = null,
        ?GuidanceAppointmentModel $appointmentModel = null,
        ?PersonModel $personModel = null,
        ?StudentProfileModel $studentModel = null,
        ?UserModel $userModel = null,
        ?GuidancePractitionerService $practitionerService = null,
        ?GuidanceAccessPolicy $accessPolicy = null,
        ?GuidanceFormDefinitionService $definitionService = null,
        ?FormAttestationService $attestationService = null,
        ?GuidanceFormCipher $cipher = null,
        ?EncryptionService $encryptionService = null,
        ?BaseConnection $db = null
    ) {
        $models = array_filter([
            $instanceModel,
            $draftModel,
            $revisionModel,
            $attestationModel,
            $profileModel,
            $supervisionModel,
            $caseModel,
            $sessionModel,
            $noteModel,
            $episodeModel,
            $appointmentModel,
            $personModel,
            $studentModel,
            $userModel,
        ]);

        $this->db = $db ?? ($models !== [] ? reset($models)->db : Database::connect());

        foreach ($models as $model) {
            if ($model->db !== $this->db) {
                throw new InvalidArgumentException('Guidance models must share their transaction connection.');
            }
        }

        $this->instanceModel       = $instanceModel ?? new GuidanceFormInstanceModel($this->db);
        $this->draftModel          = $draftModel ?? new GuidanceFormDraftModel($this->db);
        $this->revisionModel       = $revisionModel ?? new GuidanceFormRevisionModel($this->db);
        $this->attestationModel    = $attestationModel ?? new GuidanceFormAttestationModel($this->db);
        $this->profileModel        = $profileModel ?? new GuidancePractitionerProfileModel($this->db);
        $this->supervisionModel    = $supervisionModel ?? new GuidanceSupervisionAssignmentModel($this->db);
        $this->caseModel           = $caseModel ?? new CounsellingCaseModel($this->db);
        $this->sessionModel        = $sessionModel ?? new CounsellingSessionModel($this->db);
        $this->noteModel           = $noteModel ?? new CounsellingNoteModel($this->db);
        $this->episodeModel        = $episodeModel ?? new GuidanceEpisodeModel($this->db);
        $this->appointmentModel    = $appointmentModel ?? new GuidanceAppointmentModel($this->db);
        $this->personModel         = $personModel ?? new PersonModel($this->db);
        $this->studentModel        = $studentModel ?? new StudentProfileModel($this->db);
        $this->userModel           = $userModel ?? new UserModel($this->db);

        $this->accessPolicy        = $accessPolicy ?? new GuidanceAccessPolicy(db: $this->db);
        $this->contextPolicy       = new GuidanceFormContextPolicy(db: $this->db);
        $this->practitionerService = $practitionerService ?? new GuidancePractitionerService(
            profileModel: $this->profileModel,
            supervisionModel: $this->supervisionModel,
            userModel: $this->userModel,
            accessPolicy: $this->accessPolicy,
            db: $this->db
        );
        $this->definitionService   = $definitionService ?? new GuidanceFormDefinitionService(
            new GuidanceFormDefinitionModel($this->db), new GuidanceFormDefinitionRevisionModel($this->db)
        );
        $this->attestationService  = $attestationService ?? new FormAttestationService($this->attestationModel);
        $this->cipher              = $cipher ?? new GuidanceFormCipher();
        $this->encryptionService   = $encryptionService ?? new EncryptionService();
    }

    /**
     * Resolves canonical form key from internal key or ISO form code.
     */
    public function resolveCanonicalKey(string $formKey): string
    {
        $trimmed = trim($formKey);
        if (isset(self::CANONICAL_FORM_KEYS[$trimmed])) {
            return $trimmed;
        }
        if (isset(self::FORM_CODES_TO_KEYS[$trimmed])) {
            return self::FORM_CODES_TO_KEYS[$trimmed];
        }
        $upper = strtoupper($trimmed);
        $shortAliases = [
            'PIF-008' => 'psychosocial_support_interview',
            'PCF-008' => 'psychosocial_support_contact',
            'CCF-009' => 'counseling_contact_sheet',
        ];
        if (isset($shortAliases[$upper])) {
            return $shortAliases[$upper];
        }
        foreach (self::FORM_CODES_TO_KEYS as $code => $key) {
            if (strtoupper($code) === $upper) {
                return $key;
            }
        }

        throw new InvalidArgumentException("Invalid clinical form key: {$formKey}", 422);
    }

    /**
     * Creates a new clinical controlled form draft.
     *
     * Validates author practitioner credentials, active standing, and authoring permissions.
     * Encrypts clinical fields using GuidanceFormCipher.
     *
     * @param string $formKey Clinical form key or code
     * @param array<string, mixed> $data Form payload and optional linkage IDs
     * @param int|null $tenantId
     * @param array<string, mixed>|null $actor
     * @return array<string, mixed> Created instance with status 'draft'
     */
    public function createClinicalDraft(
        string $formKey,
        array $data,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $canonicalKey = $this->resolveCanonicalKey($formKey);

        $authority = $this->resolveClinicalAuthorAuthority($actor ?? ($data['actor'] ?? null), $tenantId);
        $tid = (int) $authority['branch_id'];
        $actorId = (int) $authority['id'];

        // Resolve the real definition, then validate every supplied and inferred link.
        // Inference belongs to creation only; saved instance context is never repaired.
        try {
            $defBundle = $this->definitionService->getActiveDefinition($canonicalKey, $tid);
        } catch (InvalidArgumentException) {
            $this->definitionService->syncManifestToDatabase($tid);
            $defBundle = $this->definitionService->getActiveDefinition($canonicalKey, $tid);
        }
        $def = $defBundle['definition'];
        $rev = $defBundle['revision'];
        $context = $this->contextPolicy->assertCreationAccess(array_intersect_key($data, array_flip([
            'person_id', 'case_id', 'session_id', 'episode_id', 'appointment_id', 'referral_id', 'intake_id',
        ])) + [
            'form_definition_id' => $def['id'], 'definition_revision_id' => $rev['id'],
        ], $authority);
        $authority = $context['authority'];
        $personId = $context['person_id'];
        $caseId = $context['case_id'];
        $sessionId = $context['session_id'];
        $episodeId = $context['episode_id'];
        $appointmentId = $context['appointment_id'];
        $referralId = $context['referral_id'];
        $intakeId = $context['intake_id'];
        $person = $this->personModel->scoped($tid)->find($personId);
        $schemaVersion = (string) ($rev['schema_version'] ?? '1.0.0');

        // Populate default values for required fields if omitted
        $formData = $this->prepareClinicalFormData($canonicalKey, $data, $person, $tid);

        // Validate data against schema
        $schema = json_decode((string) ($rev['schema_json'] ?? '{}'), true) ?: [];
        $errors = $this->definitionService->validateFormData($schema, $formData);
        if (!empty($errors)) {
            throw new InvalidArgumentException('Clinical form validation failed: ' . json_encode($errors), 422);
        }

        $year = SchedulingClock::now()->format('Y');
        $instanceNumber = sprintf('OGC-%s-%06d', $year, random_int(1, 999999));

        $instanceInsert = [
            'branch_id'              => $tid,
            'form_definition_id'     => (int) $def['id'],
            'definition_revision_id' => (int) $rev['id'],
            'person_id'              => $personId,
            'case_id'                => $caseId,
            'episode_id'             => $episodeId,
            'session_id'             => $sessionId,
            'appointment_id'         => $appointmentId,
            'referral_id'            => $referralId,
            'intake_id'              => $intakeId,
            'instance_number'        => $instanceNumber,
            'status'                 => 'draft',
            'created_by_user_id'     => $actorId,
        ];

        $instanceId = $this->instanceModel->insert($instanceInsert);
        if ($instanceId === false) {
            throw new RuntimeException('Failed to create clinical form instance.', 500);
        }
        $instanceId = (int) $instanceId;

        // Canonical JSON encode
        $canonicalJson = json_encode($formData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        // Encrypt with GuidanceFormCipher (revisionNumber = 0 for drafts)
        $encrypted = $this->cipher->encrypt(
            $canonicalJson,
            $tid,
            $instanceId,
            (int) $rev['id'],
            0,
            $schemaVersion
        );

        $draftId = $this->draftModel->upsertForInstance($tid, $instanceId, [
            'version'              => 1,
            'draft_cipher'         => $encrypted['cipher'],
            'draft_nonce'          => $encrypted['nonce'],
            'draft_tag'            => $encrypted['tag'],
            'draft_key_version'    => $encrypted['key_version'],
            'draft_schema_version' => $schemaVersion,
            'updated_by_user_id'   => $actorId,
        ]);

        if ($draftId <= 0) {
            throw new RuntimeException('Failed to store clinical form draft.', 500);
        }

        // Link appointment if provided
        if ($appointmentId !== null) {
            $apptTable = \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'guidance_appointments')
                ? 'guidance_appointments'
                : 'appointments';
            $this->db->table($apptTable)
                ->where('id', $appointmentId)
                ->where('branch_id', $tid)
                ->update(['form_instance_id' => $instanceId]);
        }

        $instance = $this->instanceModel->scoped($tid)->find($instanceId);
        $instance['draft_id'] = (int) $draftId;
        $instance['data'] = $formData;

        return $instance;
    }

    /**
     * Submit an associate draft for supervisor co-signature.
     *
     * Sets status to 'pending_cosign', records submission timestamp and assigned supervisor.
     *
     * @param int $formInstanceId
     * @param string|null $submissionNotes
     * @param int|null $tenantId
     * @param array<string, mixed>|null $actor
     * @return array<string, mixed>
     */
    public function submitForCoSign(
        int $formInstanceId,
        ?string $submissionNotes = null,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];

        $instance = $this->instanceModel->scoped($tid)->find($formInstanceId);
        if ($instance === null) {
            throw new InvalidArgumentException('Clinical form instance not found.', 404);
        }

        $context = $this->assertInstanceCaseAccess($instance, $authority, true);
        $authority = $context['authority'];

        if ($instance['status'] !== 'draft') {
            throw new DomainException("Only draft instances can be submitted for co-sign.", 409);
        }

        $authorUserId = (int) $instance['created_by_user_id'];
        $supervision = $context['supervision'];
        if ($supervision === null) {
            throw new DomainException('No active supervisor assignment found for associate author.', 422);
        }

        $supervisorUserId = (int) $supervision['supervisor_user_id'];
        if (!$this->accessPolicy->canFinalizeDirectly($supervisorUserId, $tid)) {
            throw new DomainException('Co-signer must have active licensed/supervisor standing.', 403);
        }
        $now = date('Y-m-d H:i:s');

        $this->instanceModel->update($formInstanceId, [
            'status'                      => 'pending_cosign',
            'assigned_supervisor_user_id' => $supervisorUserId,
            'submitted_for_cosign_at'     => $now,
            'submission_notes'            => $submissionNotes,
            'updated_at'                  => $now,
        ]);

        $updated = $this->instanceModel->scoped($tid)->find($formInstanceId) ?? [];

        // Post-commit async transactional email to assigned supervisor (neutral link-back only, zero clinical content).
        if ($this->db->transDepth === 0 && $supervisorUserId > 0) {
            TransactionalEmailService::enqueue(
                db: $this->db,
                tenantId: $tid,
                eventKind: TransactionalEmailService::EVENT_GUIDANCE_COSIGN_REQUESTED,
                subjectId: $formInstanceId,
                recipientUserId: $supervisorUserId,
                recipientPersonId: null,
                meta: [
                    'unit'           => 'guidance',
                    'reference_code' => (string) ($updated['instance_number'] ?? $instance['instance_number'] ?? ''),
                ]
            );
        }

        return $updated;
    }

    /**
     * Supervisor co-signs and finalizes a pending_cosign clinical form.
     *
     * Actor must be the assigned supervisor with active standing.
     * Creates supervisor attestation with role 'cosigner' and marks status 'finalized'.
     *
     * @param int $formInstanceId
     * @param string $attestationStatement
     * @param string|null $supervisorNotes
     * @param int|null $tenantId
     * @param array<string, mixed>|null $actor
     * @return array<string, mixed>
     */
    public function coSignAndFinalize(
        int $formInstanceId,
        string $attestationStatement,
        ?string $supervisorNotes = null,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];
        $actorId = (int) $authority['id'];

        $instance = $this->instanceModel->scoped($tid)->find($formInstanceId);
        if ($instance === null) {
            throw new InvalidArgumentException('Clinical form instance not found.', 404);
        }

        $context = $this->assertInstanceCaseAccess($instance, $authority, true, true);
        $authority = $context['authority'];

        if ($instance['status'] === 'finalized') {
            throw new DomainException('Clinical form instance is already finalized.', 409);
        }

        if ($instance['status'] !== 'pending_cosign' && $instance['status'] !== 'draft') {
            throw new DomainException("Cannot co-sign instance in status '{$instance['status']}'.", 409);
        }

        $authorUserId = (int) $instance['created_by_user_id'];

        // Associate counselors cannot co-sign or directly finalize associate records
        if ($actorId === $authorUserId) {
            $authorProfile = $this->practitionerService->getPractitionerProfile($authorUserId, $tid);
            if (($authorProfile['credential_tier'] ?? '') === 'counselor_associate') {
                throw new DomainException('Associate counselors require supervisor co-signature', 403);
            }
        }

        // Supervisor must have active licensed/supervisor standing
        if (!$this->practitionerService->canFinalizeDirectly($actorId, $tid)) {
            throw new DomainException('Co-signer must have active licensed/supervisor standing.', 403);
        }

        // Stored assigned_supervisor_user_id is historical metadata, not current authority.
        if (!$context['is_current_supervisor']) {
            throw new DomainException('Actor must be assigned supervisor with active standing.', 403);
        }
        $perms = $authority['permissions'] ?? [];
        if (!in_array('guidance.clinical.cosign', $perms, true)
            && !in_array('guidance.counseling.cosign', $perms, true)
            && !in_array('guidance.psychosocial.cosign', $perms, true)) {
            throw new DomainException('Actor lacks clinical co-sign permission.', 403);
        }

        // Retrieve and decrypt draft
        $draft = $this->draftModel->findByInstance($tid, $formInstanceId);
        if ($draft === null) {
            throw new DomainException('Cannot finalize a form instance without saved draft data.', 422);
        }

        $revRow = $this->db->table('guidance_form_definitions')
            ->where('id', (int) $instance['definition_revision_id'])
            ->where('branch_id', $tid)
            ->get()->getRowArray();

        $schemaVersion = (string) ($revRow['schema_version'] ?? '1.0.0');

        $plaintext = $this->cipher->decrypt(
            (string) $draft['draft_cipher'],
            (string) $draft['draft_nonce'],
            (string) $draft['draft_tag'],
            (int) $draft['draft_key_version'],
            $tid,
            $formInstanceId,
            (int) $instance['definition_revision_id'],
            0,
            $schemaVersion
        );

        $data = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);

        // Normalize keys and compute snapshot hash
        ksort($data);
        $canonicalJson = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $snapshotHash = hash('sha256', $canonicalJson);

        // Encrypt immutable revision (revisionNumber = 1)
        $revisionNumber = 1;
        $encrypted = $this->cipher->encrypt(
            $canonicalJson,
            $tid,
            $formInstanceId,
            (int) $instance['definition_revision_id'],
            $revisionNumber,
            $schemaVersion
        );

        $ownsTx = $this->db->transDepth === 0;
        if ($ownsTx) {
            $this->db->resetTransStatus();
            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Unable to start co-sign finalization transaction.', 503);
            }
        }
        try {
            $revisionId = (int) $this->revisionModel->insert([
                'branch_id'              => $tid,
                'form_instance_id'       => $formInstanceId,
                'revision_number'        => $revisionNumber,
                'revision_type'          => 'initial',
                'snapshot_hash'          => $snapshotHash,
                'snapshot_cipher'        => $encrypted['cipher'],
                'snapshot_nonce'         => $encrypted['nonce'],
                'snapshot_tag'           => $encrypted['tag'],
                'snapshot_key_version'   => $encrypted['key_version'],
                'schema_version'         => $schemaVersion,
                'definition_revision_id' => (int) $instance['definition_revision_id'],
                'created_by_user_id'     => $actorId,
            ]);

            $statementHash = hash('sha256', trim($attestationStatement));
            $now = date('Y-m-d H:i:s');

            // Create supervisor attestation with role 'cosigner'
            $attestationId = (int) $this->attestationModel->insert([
                'branch_id'                  => $tid,
                'form_instance_id'           => $formInstanceId,
                'form_revision_id'           => $revisionId,
                'signer_user_id'             => $actorId,
                'signer_person_id'           => !empty($authority['person_id']) ? (int) $authority['person_id'] : null,
                'signer_role'                => 'cosigner',
                'signer_auth_version'        => (int) ($authority['auth_version'] ?? 1),
                'credential_snapshot'        => json_encode([
                    'supervisor_user_id' => $actorId,
                    'associate_user_id'  => $authorUserId,
                    'role'               => 'cosigner',
                ], JSON_UNESCAPED_SLASHES),
                'attestation_statement_hash' => $statementHash,
                'snapshot_hash'              => $snapshotHash,
                'attested_at'                => $now,
                'attestation_method'         => 'account_attestation',
            ]);

            $retentionDue = date('Y-m-d H:i:s', strtotime('+5 years'));

            $this->instanceModel->update($formInstanceId, [
                'status'               => 'finalized',
                'finalized_by_user_id' => $actorId,
                'finalized_at'         => $now,
                'supervisor_notes'     => $supervisorNotes,
                'retention_due_at'     => $retentionDue,
                'updated_at'           => $now,
            ]);

            // Clean up mutable draft
            $this->draftModel->clearForInstance($tid, $formInstanceId);

            if ($ownsTx && (!$this->db->transStatus() || !$this->db->transCommit())) {
                throw new \RuntimeException('Unable to commit co-sign finalization transaction.', 503);
            }
        } catch (\Throwable $e) {
            if ($ownsTx) {
                try {
                    $this->db->transRollback();
                } finally {
                    $this->db->resetTransStatus();
                }
            }
            throw $e;
        }

        $attestation = $this->attestationModel->find($attestationId);
        $finalizedInstance = $this->instanceModel->scoped($tid)->find($formInstanceId);

        return [
            'status'         => 'finalized',
            'instance_id'    => $formInstanceId,
            'instance'       => $finalizedInstance,
            'revision_id'    => $revisionId,
            'snapshot_hash'  => $snapshotHash,
            'attestation'    => $attestation,
            'cosigned'       => true,
        ];
    }

    /**
     * Author or active supervisor recalls a pending_cosign form back to draft for edits.
     *
     * @return array<string, mixed>
     */
    public function recallPendingCoSign(
        int $formInstanceId,
        ?string $reason = null,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];
        $actorId = (int) $authority['id'];

        $instance = $this->instanceModel->scoped($tid)->find($formInstanceId);
        if ($instance === null) {
            throw new InvalidArgumentException('Clinical form instance not found.', 404);
        }

        $context = $this->assertInstanceCaseAccess($instance, $authority, true, true);
        $authority = $context['authority'];

        if (($instance['status'] ?? '') !== 'pending_cosign') {
            throw new DomainException('Only forms awaiting supervisor co-sign can be recalled to draft.', 409);
        }

        $isAuthor = (int) ($instance['created_by_user_id'] ?? 0) === $actorId;
        if (!$isAuthor && !$context['is_current_supervisor']) {
            throw new DomainException('Only the associate author or their active supervisor may recall a pending co-sign form.', 403);
        }

        $now = date('Y-m-d H:i:s');
        $note = trim((string) ($reason ?? ''));
        $update = [
            'status'                  => 'draft',
            'submitted_for_cosign_at' => null,
            'updated_at'              => $now,
        ];
        if ($note !== '') {
            $update['supervisor_notes'] = $note;
        }
        $this->instanceModel->update($formInstanceId, $update);
        $this->auditRead('guidance.clinical_form.recalled_to_draft', 'guidance_form_instances', $formInstanceId, $authority);

        return $this->instanceModel->scoped($tid)->find($formInstanceId) ?? [];
    }

    /**
     * Assigned supervisor or covering supervisor with co-sign authority returns a pending_cosign form to draft.
     *
     * @return array<string, mixed>
     */
    public function returnForRevision(
        int $formInstanceId,
        string $reason,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A revision reason is required when returning a form to draft.', 422);
        }

        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];
        $actorId = (int) $authority['id'];

        $instance = $this->instanceModel->scoped($tid)->find($formInstanceId);
        if ($instance === null) {
            throw new InvalidArgumentException('Clinical form instance not found.', 404);
        }

        if (($instance['status'] ?? '') !== 'pending_cosign') {
            throw new DomainException('Only forms awaiting supervisor co-sign can be returned for revision.', 409);
        }

        $perms = $authority['permissions'] ?? [];
        $hasCosign = ($authority['role'] ?? '') === 'superadmin'
            || in_array('guidance.clinical.cosign', $perms, true)
            || in_array('guidance.counseling.cosign', $perms, true)
            || in_array('guidance.psychosocial.cosign', $perms, true);
        if (!$hasCosign || !$this->practitionerService->canFinalizeDirectly($actorId, $tid)) {
            throw new DomainException('Returning a clinical form for revision requires active supervisor co-sign standing.', 403);
        }

        $now = date('Y-m-d H:i:s');
        $this->instanceModel->update($formInstanceId, [
            'status'                  => 'draft',
            'submitted_for_cosign_at' => null,
            'supervisor_notes'        => $reason,
            'updated_at'              => $now,
        ]);
        $this->auditRead('guidance.clinical_form.returned_for_revision', 'guidance_form_instances', $formInstanceId, $authority);

        return $this->instanceModel->scoped($tid)->find($formInstanceId) ?? [];
    }

    /**
     * Reassigns supervision for the associate author of a stalled pending_cosign form to an active eligible supervisor,
     * atomically routing all of the associate's pending_cosign forms to the covering supervisor.
     *
     * @return array<string, mixed>
     */
    public function reassignPendingCoSignSupervisor(
        int $formInstanceId,
        int $newSupervisorUserId,
        string $reason,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A reason is required to reassign supervisor coverage.', 422);
        }

        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];
        $perms = $authority['permissions'] ?? [];
        $allowed = ($authority['role'] ?? '') === 'superadmin'
            || in_array('guidance.governance.manage', $perms, true)
            || in_array('guidance.forms.manage', $perms, true)
            || in_array('guidance.clinical.cosign', $perms, true);
        if (!$allowed) {
            throw new DomainException('Reassigning co-sign supervision requires supervisor or governance authority.', 403);
        }

        $instance = $this->instanceModel->scoped($tid)->find($formInstanceId);
        if ($instance === null) {
            throw new InvalidArgumentException('Clinical form instance not found.', 404);
        }
        if (($instance['status'] ?? '') !== 'pending_cosign') {
            throw new DomainException('Only forms awaiting supervisor co-sign can be reassigned.', 409);
        }
        if (!$this->practitionerService->canFinalizeDirectly($newSupervisorUserId, $tid)) {
            throw new InvalidArgumentException('Selected covering supervisor must hold active licensed/supervisor standing.', 422);
        }

        $authorUserId = (int) ($instance['created_by_user_id'] ?? 0);
        if ($authorUserId <= 0 || $authorUserId === $newSupervisorUserId) {
            throw new InvalidArgumentException('Covering supervisor must differ from the associate author.', 422);
        }

        $this->practitionerService->assignSupervisor($authorUserId, $newSupervisorUserId, true, $authority);
        $this->auditRead('guidance.clinical_form.cosign_supervisor_reassigned', 'guidance_form_instances', $formInstanceId, $authority);

        return $this->instanceModel->scoped($tid)->find($formInstanceId) ?? [];
    }

    /**
     * Licensed counselor or supervisor finalizes a clinical form directly.
     *
     * Validates actor practitioner eligibility.
     * Associate Counselors CANNOT directly finalize (throws 403 DomainException).
     * Creates author attestation with role 'primary_counselor' and marks status 'finalized'.
     *
     * @param int $formInstanceId
     * @param string $attestationStatement
     * @param int|null $tenantId
     * @param array<string, mixed>|null $actor
     * @return array<string, mixed>
     */
    public function finalizeDirectly(
        int $formInstanceId,
        string $attestationStatement,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];
        $actorId = (int) $authority['id'];

        $instance = $this->instanceModel->scoped($tid)->find($formInstanceId);
        if ($instance === null) {
            throw new InvalidArgumentException('Clinical form instance not found.', 404);
        }

        $authority = $this->assertInstanceCaseAccess($instance, $authority, true)['authority'];

        if ($instance['status'] === 'finalized') {
            throw new DomainException('Clinical form instance is already finalized.', 409);
        }

        if ($instance['status'] !== 'draft') {
            throw new DomainException('Forms awaiting supervisor co-signature must be finalized via co-signature.', 409);
        }

        // Validate practitioner profile & standing
        $profile = $this->practitionerService->getPractitionerProfile($actorId, $tid);
        if ($profile === null) {
            throw new DomainException('Clinical record finalization requires an active practitioner profile.', 403);
        }

        if ((int) ($profile['is_active'] ?? 0) !== 1 || ($profile['professional_standing'] ?? '') !== 'active') {
            throw new DomainException('Practitioner is not in active professional standing.', 403);
        }

        if (!empty($profile['credential_expiry']) && strtotime((string) $profile['credential_expiry']) < strtotime(date('Y-m-d'))) {
            throw new DomainException('Practitioner credentials have expired.', 403);
        }

        $tier = (string) ($profile['credential_tier'] ?? '');

        // Associate Counselors CANNOT directly finalize
        if ($tier === 'counselor_associate') {
            throw new DomainException('Associate counselors require supervisor co-signature', 403);
        }

        if (!in_array($tier, ['licensed_counselor', 'guidance_supervisor'], true)) {
            throw new DomainException('Clinical record direct finalization requires licensed counselor or supervisor standing.', 403);
        }

        // Forms authored by an associate counselor must be co-signed by their assigned supervisor rather than bypassed by another case owner
        $authorId = (int) ($instance['created_by_user_id'] ?? 0);
        if ($authorId > 0) {
            $authorProfile = $this->practitionerService->getPractitionerProfile($authorId, $tid);
            if ($authorProfile !== null && ($authorProfile['credential_tier'] ?? '') === 'counselor_associate') {
                throw new DomainException('Associate-authored clinical forms require assigned supervisor co-signature.', 403);
            }
        }

        // Validate permission
        $perms = $authority['permissions'] ?? [];
        if (!in_array('guidance.clinical.author', $perms, true)
            && !in_array('guidance.counseling.author', $perms, true)
            && !in_array('guidance.psychosocial.author', $perms, true)) {
            throw new DomainException('Actor lacks clinical author permission.', 403);
        }

        // Retrieve and decrypt draft
        $draft = $this->draftModel->findByInstance($tid, $formInstanceId);
        if ($draft === null) {
            throw new DomainException('Cannot finalize a form instance without saved draft data.', 422);
        }

        $revRow = $this->db->table('guidance_form_definitions')
            ->where('id', (int) $instance['definition_revision_id'])
            ->where('branch_id', $tid)
            ->get()->getRowArray();

        $schemaVersion = (string) ($revRow['schema_version'] ?? '1.0.0');

        $plaintext = $this->cipher->decrypt(
            (string) $draft['draft_cipher'],
            (string) $draft['draft_nonce'],
            (string) $draft['draft_tag'],
            (int) $draft['draft_key_version'],
            $tid,
            $formInstanceId,
            (int) $instance['definition_revision_id'],
            0,
            $schemaVersion
        );

        $data = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);

        // Normalize keys and compute snapshot hash
        ksort($data);
        $canonicalJson = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $snapshotHash = hash('sha256', $canonicalJson);

        // Encrypt immutable revision (revisionNumber = 1)
        $revisionNumber = 1;
        $encrypted = $this->cipher->encrypt(
            $canonicalJson,
            $tid,
            $formInstanceId,
            (int) $instance['definition_revision_id'],
            $revisionNumber,
            $schemaVersion
        );

        $ownsTx = $this->db->transDepth === 0;
        if ($ownsTx) {
            $this->db->resetTransStatus();
            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Unable to start direct finalization transaction.', 503);
            }
        }
        try {
            $revisionId = (int) $this->revisionModel->insert([
                'branch_id'              => $tid,
                'form_instance_id'       => $formInstanceId,
                'revision_number'        => $revisionNumber,
                'revision_type'          => 'initial',
                'snapshot_hash'          => $snapshotHash,
                'snapshot_cipher'        => $encrypted['cipher'],
                'snapshot_nonce'         => $encrypted['nonce'],
                'snapshot_tag'           => $encrypted['tag'],
                'snapshot_key_version'   => $encrypted['key_version'],
                'schema_version'         => $schemaVersion,
                'definition_revision_id' => (int) $instance['definition_revision_id'],
                'created_by_user_id'     => $actorId,
            ]);

            $statementHash = hash('sha256', trim($attestationStatement));
            $now = date('Y-m-d H:i:s');

            // Create author attestation with role 'primary_counselor'
            $attestationId = (int) $this->attestationModel->insert([
                'branch_id'                  => $tid,
                'form_instance_id'           => $formInstanceId,
                'form_revision_id'           => $revisionId,
                'signer_user_id'             => $actorId,
                'signer_person_id'           => !empty($authority['person_id']) ? (int) $authority['person_id'] : null,
                'signer_role'                => 'primary_counselor',
                'signer_auth_version'        => (int) ($authority['auth_version'] ?? 1),
                'credential_snapshot'        => json_encode([
                    'tier'           => $tier,
                    'license_number' => $profile['license_number'] ?? null,
                    'role'           => 'primary_counselor',
                ], JSON_UNESCAPED_SLASHES),
                'attestation_statement_hash' => $statementHash,
                'snapshot_hash'              => $snapshotHash,
                'attested_at'                => $now,
                'attestation_method'         => 'account_attestation',
            ]);

            $retentionDue = date('Y-m-d H:i:s', strtotime('+5 years'));

            $this->instanceModel->update($formInstanceId, [
                'status'               => 'finalized',
                'finalized_by_user_id' => $actorId,
                'finalized_at'         => $now,
                'retention_due_at'     => $retentionDue,
                'updated_at'           => $now,
            ]);

            // Clean up mutable draft
            $this->draftModel->clearForInstance($tid, $formInstanceId);

            if ($ownsTx && (!$this->db->transStatus() || !$this->db->transCommit())) {
                throw new \RuntimeException('Unable to commit direct finalization transaction.', 503);
            }
        } catch (\Throwable $e) {
            if ($ownsTx) {
                try {
                    $this->db->transRollback();
                } finally {
                    $this->db->resetTransStatus();
                }
            }
            throw $e;
        }

        $attestation = $this->attestationModel->find($attestationId);
        $finalizedInstance = $this->instanceModel->scoped($tid)->find($formInstanceId);

        return [
            'status'        => 'finalized',
            'instance_id'   => $formInstanceId,
            'instance'      => $finalizedInstance,
            'revision_id'   => $revisionId,
            'snapshot_hash' => $snapshotHash,
            'attestation'   => $attestation,
        ];
    }

    /**
     * Retrieves decrypted draft for a clinical form instance.
     *
     * @return array<string, mixed>
     */
    public function getClinicalDraft(int $instanceId, ?int $tenantId = null, ?array $actor = null): array
    {
        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];

        $instance = $this->instanceModel->scoped($tid)->find($instanceId);
        if ($instance === null || !empty($instance['deleted_at'])) {
            throw new InvalidArgumentException('Clinical form instance not found.', 404);
        }

        $authority = $this->assertInstanceCaseAccess($instance, $authority, false, true)['authority'];

        $draft = $this->draftModel->findByInstance($tid, $instanceId);
        if ($draft === null) {
            // The instance may still release confidential submission/supervisor notes.
            $this->auditRead('guidance.clinical_form.draft_read', 'guidance_form_instances', $instanceId, $authority);
            return [
                'instance' => $instance,
                'draft'    => null,
                'data'     => [],
            ];
        }

        $revRow = $this->db->table('guidance_form_definitions')
            ->where('id', (int) $instance['definition_revision_id'])
            ->where('branch_id', $tid)
            ->get()->getRowArray();

        $schemaVersion = (string) ($revRow['schema_version'] ?? '1.0.0');

        $plaintext = $this->cipher->decrypt(
            (string) $draft['draft_cipher'],
            (string) $draft['draft_nonce'],
            (string) $draft['draft_tag'],
            (int) $draft['draft_key_version'],
            $tid,
            $instanceId,
            (int) $instance['definition_revision_id'],
            0,
            $schemaVersion
        );

        $data = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
        $this->auditRead('guidance.clinical_form.draft_read', 'guidance_form_instances', $instanceId, $authority);

        return [
            'instance' => $instance,
            'draft'    => $draft,
            'data'     => $data,
        ];
    }

    /**
     * Retrieves decrypted finalized revision and attestations for a clinical form instance.
     *
     * @return array<string, mixed>
     */
    public function getFinalizedClinicalForm(
        int $instanceId,
        ?int $revisionNumber = 1,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];

        $instance = $this->instanceModel->scoped($tid)->find($instanceId);
        if ($instance === null || !empty($instance['deleted_at'])) {
            throw new InvalidArgumentException('Clinical form instance not found.', 404);
        }

        $authority = $this->assertInstanceCaseAccess($instance, $authority, false, true)['authority'];

        $revNum = $revisionNumber ?? 1;
        $revRow = $this->revisionModel->scoped($tid)
            ->where('form_instance_id', $instanceId)
            ->where('revision_number', $revNum)
            ->first();

        if ($revRow === null) {
            throw new InvalidArgumentException("Finalized revision {$revNum} not found.", 404);
        }

        $schemaVersion = (string) ($revRow['schema_version'] ?? '1.0.0');

        $plaintext = $this->cipher->decrypt(
            (string) $revRow['snapshot_cipher'],
            (string) $revRow['snapshot_nonce'],
            (string) $revRow['snapshot_tag'],
            (int) $revRow['snapshot_key_version'],
            $tid,
            $instanceId,
            (int) $revRow['definition_revision_id'],
            $revNum,
            $schemaVersion
        );

        $data = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
        $this->auditRead('guidance.clinical_form.finalized_read', 'guidance_form_instances', $instanceId, $authority);

        // Fetch attestations
        $attestations = $this->attestationModel->scoped($tid)
            ->where('form_revision_id', (int) $revRow['id'])
            ->findAll();

        return [
            'instance'     => $instance,
            'revision'     => $revRow,
            'data'         => $data,
            'attestations' => $attestations,
        ];
    }

    /**
     * Retrieves unified clinical history for a counseling case.
     *
     * Returns controlled forms (interviews, contact forms, contact sheets) alongside legacy session notes.
     *
     * @param int $caseId
     * @param int|null $tenantId
     * @param array<string, mixed>|null $actor
     * @param \App\Libraries\TablePage|null $formsPage Optional display paging; legacy history arrays remain complete.
     * @return array<string, mixed>
     */
    public function getClinicalHistoryForCase(
        int $caseId,
        ?int $tenantId = null,
        ?array $actor = null,
        ?\App\Libraries\TablePage $formsPage = null
    ): array {
        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];

        $case = $this->caseModel->scoped($tid)->find($caseId);
        if ($case === null) {
            throw new InvalidArgumentException('Counseling case not found.', 404);
        }

        $person = $this->personModel->scoped($tid)->find((int) $case['person_id']);
        if ($person === null) {
            throw new InvalidArgumentException('Person not found in active tenant.', 404);
        }
        if (!in_array('guidance.cases.read', $authority['permissions'] ?? [], true)
            && !in_array('guidance.cases.read_any', $authority['permissions'] ?? [], true)) {
            throw new DomainException('Guidance permission forbidden.', 403);
        }
        $this->accessPolicy->assertCanReadCase($case, $authority);

        // Fetch controlled form instances linked to this case
        $instancesBuilder = $this->instanceModel->scoped($tid)
            ->where('case_id', $caseId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'deleted_at', 'guidance_form_instances')) {
            $instancesBuilder->where('deleted_at', null);
        }
        $instances = $instancesBuilder
            ->orderBy('id', 'ASC')
            ->findAll();

        $interviews = [];
        $contactForms = [];
        $contactSheets = [];
        $allForms = [];

        foreach ($instances as $inst) {
            try {
                $context = $this->assertInstanceCaseAccess($inst, $authority, false, true);
            } catch (DomainException | InvalidArgumentException $exception) {
                if (!in_array($exception->getCode(), [403, 404, 422], true)) throw $exception;
                continue;
            }
            $instId = (int) $inst['id'];
            $def = $context['definition'];

            $formKey = (string) ($def['internal_key'] ?? '');
            $formCode = (string) ($def['form_code'] ?? '');

            $formData = [];
            $attestations = [];

            if ($inst['status'] === 'finalized') {
                $finalized = $this->getFinalizedClinicalForm($instId, 1, $tid, $authority);
                $formData = $finalized['data'];
                $attestations = $finalized['attestations'];
            } else {
                $draftBundle = $this->getClinicalDraft($instId, $tid, $authority);
                $formData = $draftBundle['data'];
            }

            $formEntry = array_merge($inst, [
                'internal_key'    => $formKey,
                'form_code'       => $formCode,
                'canonical_title' => $def['canonical_title'] ?? '',
                'data'            => $formData,
                'attestations'    => $attestations,
            ]);

            $allForms[] = $formEntry;

            if ($formKey === self::FORM_PSYCHOSOCIAL_INTERVIEW || $formCode === 'F-OGC-GPS-PIF-008-00') {
                $interviews[] = $formEntry;
            } elseif ($formKey === self::FORM_PSYCHOSOCIAL_CONTACT || $formCode === 'F-OGC-GPS-PCF-008-00') {
                $contactForms[] = $formEntry;
            } elseif ($formKey === self::FORM_COUNSELING_CONTACT || $formCode === 'F-OGC-GCS-CCF-009-00') {
                $contactSheets[] = $formEntry;
            }
        }

        // Fetch legacy session notes in one batched query across all sessions instead of N+1.
        $sessions = $this->sessionModel->scoped($tid)
            ->where('case_id', $caseId)
            ->orderBy('session_number', 'ASC')
            ->findAll();

        $notesBySession = [];
        $sessionIds = array_values(array_map(static fn (array $session): int => (int) $session['id'], $sessions));
        if ($sessionIds !== []) {
            $allNotes = $this->noteModel->scoped($tid)
                ->whereIn('session_id', $sessionIds)
                ->orderBy('session_id', 'ASC')
                ->orderBy('version', 'ASC')
                ->findAll();
            foreach ($allNotes as $note) {
                $notesBySession[(int) $note['session_id']][] = $note;
            }
        }

        $legacyNotes = [];
        foreach ($sessions as $session) {
            $sessId = (int) $session['id'];
            $notes = $notesBySession[$sessId] ?? [];

            $sessionHasPlaintext = false;
            foreach ($notes as $note) {
                $decryptedText = null;
                if (!empty($note['notes_cipher'])) {
                    try {
                        $decryptedText = $this->encryptionService->decrypt(
                            $note['notes_cipher'],
                            $note['notes_nonce'],
                            $note['notes_tag'],
                            (int) $note['notes_key_version']
                        );
                        $sessionHasPlaintext = true;
                    } catch (\Throwable $error) {
                        \App\Services\Logging\SafeExceptionLogger::log($error, 'guidance.clinical_form.session_note_decrypt', [
                            'branch_id'  => $tid,
                            'session_id' => $sessId,
                        ], 'warning');
                        $decryptedText = '[Encrypted note unavailable]';
                    }
                }

                $legacyNotes[] = array_merge($note, [
                    'session'        => $session,
                    'decrypted_text' => $decryptedText,
                ]);
            }
            if ($sessionHasPlaintext) {
                $this->auditRead('guidance.session.note_history_read', 'patient_charts', $sessId, $authority);
            }
        }

        // Unified timeline
        $timeline = [];
        foreach ($allForms as $f) {
            $timeline[] = [
                'type'       => 'controlled_form',
                'form_key'   => $f['internal_key'],
                'form_code'  => $f['form_code'],
                'date'       => $f['created_at'],
                'status'     => $f['status'],
                'record'     => $f,
            ];
        }
        foreach ($legacyNotes as $n) {
            $timeline[] = [
                'type'       => 'session_note',
                'session_id' => $n['session_id'],
                'date'       => $n['created_at'],
                'version'    => $n['version'],
                'record'     => $n,
            ];
        }

        usort($timeline, static fn ($a, $b) => strcmp((string) ($a['date'] ?? ''), (string) ($b['date'] ?? '')));

        // Page only the display list after every existing context exclusion and audited read.
        // The categorized histories and unified timeline keep their legacy complete contents.
        $controlledForms = $allForms;
        $formsPagination = null;
        if ($formsPage !== null) {
            $total = count($allForms);
            $formsPagination = $formsPage->metadata($total, $total);
            $controlledForms = array_slice($allForms, ($formsPagination['page'] - 1) * $formsPage->perPage, $formsPage->perPage);
        }

        return [
            'case_id'              => $caseId,
            'case'                 => $case,
            'controlled_forms'     => $controlledForms,
            'interviews'           => $interviews,
            'contact_forms'        => $contactForms,
            'contact_sheets'       => $contactSheets,
            'legacy_session_notes' => $legacyNotes,
            'session_notes'        => $legacyNotes,
            'timeline'             => $timeline,
        ] + ($formsPagination === null ? [] : ['formsPagination' => $formsPagination]);
    }

    /**
     * Ties session closing directly to the controlled contact sheet (F-OGC-GCS-CCF-009-00)
     * without duplicate data entry.
     *
     * @param int $sessionId
     * @param array<string, mixed> $formData
     * @param int|null $tenantId
     * @param array<string, mixed>|null $actor
     * @return array<string, mixed>
     */
    public function attachContactSheetToSession(
        int $sessionId,
        array $formData,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];

        $session = $this->sessionModel->scoped($tid)->find($sessionId);
        if ($session === null) {
            throw new InvalidArgumentException("Counseling session {$sessionId} not found.", 404);
        }

        $case = $this->caseModel->scoped($tid)->find((int) $session['case_id']);
        if ($case === null) {
            throw new InvalidArgumentException("Counseling case for session {$sessionId} not found.", 404);
        }

        // Authorize the supplied session graph before reading a legacy note. Session
        // appointments live in the shared scheduler; do not copy their ID into a form's
        // guidance_appointments link.
        $authority = $this->resolveClinicalAuthorAuthority($authority, $tid);
        $this->accessPolicy->assertCanWriteCase($case, $authority);
        $person = $this->personModel->scoped($tid)->find((int) $case['person_id']);
        if ($person === null) {
            throw new InvalidArgumentException('Person not found in active tenant.', 404);
        }
        foreach (['session_id' => $sessionId, 'case_id' => (int) $case['id'], 'person_id' => (int) $case['person_id']] as $field => $id) {
            if (isset($formData[$field]) && (int) $formData[$field] !== $id) {
                throw new InvalidArgumentException('Contact sheet context is inconsistent.', 422);
            }
        }
        $legacyNoteRead = false;
        // If presenting_concerns is missing, check if legacy note exists to avoid duplicate data entry
        if (empty($formData['presenting_concerns'])) {
            if (!empty($formData['concerns_discussed'])) {
                $formData['presenting_concerns'] = (string) $formData['concerns_discussed'];
            } else {
                $existingNote = $this->noteModel->scoped($tid)
                    ->where('session_id', $sessionId)
                    ->orderBy('id', 'DESC')
                    ->first();

                if ($existingNote !== null && !empty($existingNote['notes_cipher'])) {
                    try {
                        $formData['presenting_concerns'] = $this->encryptionService->decrypt(
                            $existingNote['notes_cipher'],
                            $existingNote['notes_nonce'],
                            $existingNote['notes_tag'],
                            (int) $existingNote['notes_key_version']
                        );
                        $legacyNoteRead = true;
                    } catch (\Throwable $error) {
                        // Fallback to default. An unreadable legacy clinical note must stay
                        // distinguishable from an empty one (CWE-390).
                        \App\Services\Logging\SafeExceptionLogger::log($error, 'guidance.clinical_form.legacy_note_decrypt', [], 'warning');
                    }
                }
            }
        }

        if ($legacyNoteRead) {
            $this->auditRead('guidance.session.note_read', 'patient_charts', $sessionId, $authority);
        }

        // Populate contact sheet attributes (aligned with 9.1. F-OGC-GCS-CCF-009-00)
        $mappedSessionType = (string) ($formData['session_type'] ?? $session['session_type'] ?? 'individual');
        if (in_array($mappedSessionType, ['regular', 'closure', ''], true)) {
            $mappedSessionType = 'individual';
        }
        $formData['session_date'] ??= date('Y-m-d', strtotime($session['started_at'] ?? 'now'));
        $formData['time_started'] ??= $formData['time_start'] ?? date('H:i:s', strtotime($session['started_at'] ?? 'now'));
        $formData['time_ended'] ??= $formData['time_end'] ?? date('H:i:s');
        $formData['referral_source'] ??= 'counselor_initiated';
        $formData['session_type'] = $mappedSessionType;
        $formData['presenting_concerns'] ??= 'Session counseling consultation.';
        $formData['intervention_plan'] ??= $formData['interventions_and_responses'] ?? 'Applied supportive counseling techniques; client responded well.';
        $formData['privacy_consent_acknowledged'] ??= true;
        unset($formData['session_number'], $formData['time_start'], $formData['time_end'], $formData['concerns_discussed'], $formData['counseling_goals'], $formData['interventions_and_responses'], $formData['homework_and_commitments'], $formData['next_schedule']);

        // Linkages
        $formData['session_id']     = $sessionId;
        $formData['case_id']        = (int) $case['id'];
        $formData['person_id']       = (int) $case['person_id'];
        $formData['appointment_id'] ??= null;

        // Check if existing contact sheet draft is already attached to this session
        $existingInstance = $this->instanceModel->scoped($tid)
            ->where('session_id', $sessionId)
            ->where('status', 'draft')
            ->first();

        if ($existingInstance !== null) {
            $formInstance = $this->updateClinicalDraft((int) $existingInstance['id'], $formData, $tid, $authority);
            $instanceId = (int) $existingInstance['id'];
        } else {
            $formInstance = $this->createClinicalDraft(self::FORM_COUNSELING_CONTACT, $formData, $tid, $authority);
            $instanceId = (int) $formInstance['id'];
        }

        // Close session if not already completed
        if ($session['status'] !== 'completed') {
            $this->sessionModel->scoped($tid)->update($sessionId, [
                'status'   => 'completed',
                'ended_at' => date('Y-m-d H:i:s'),
            ]);
            $session = $this->sessionModel->scoped($tid)->find($sessionId);
        }

        // Check if caller requested finalization or submission for co-sign
        if (!empty($formData['finalize']) || !empty($formData['attestation_statement'])) {
            $statement = (string) ($formData['attestation_statement'] ?? 'Counseling contact sheet verified and signed.');
            $profile = $this->practitionerService->getPractitionerProfile((int) $authority['id'], $tid);
            $isAssociate = ($profile['credential_tier'] ?? '') === 'counselor_associate';

            if ($isAssociate) {
                $formInstance = $this->submitForCoSign($instanceId, $formData['submission_notes'] ?? null, $tid, $authority);
            } else {
                $finalized = $this->finalizeDirectly($instanceId, $statement, $tid, $authority);
                $formInstance = $finalized['instance'];
            }
        }

        return [
            'session'          => $session,
            'contact_sheet'    => $formInstance,
            'form_instance_id' => $instanceId,
            'status'           => $formInstance['status'] ?? 'draft',
        ];
    }

    /**
     * Updates an existing clinical form draft with new encrypted data.
     *
     * @param int $instanceId
     * @param array<string, mixed> $data
     * @param int|null $tenantId
     * @param array<string, mixed>|null $actor
     * @return array<string, mixed>
     */
    public function updateClinicalDraft(
        int $instanceId,
        array $data,
        ?int $tenantId = null,
        ?array $actor = null
    ): array {
        $authority = $this->resolveClinicalAuthorAuthority($actor, $tenantId);
        $tid = (int) $authority['branch_id'];
        $actorId = (int) $authority['id'];

        $instance = $this->instanceModel->scoped($tid)->find($instanceId);
        if ($instance === null || !empty($instance['deleted_at'])) {
            throw new InvalidArgumentException('Clinical form instance not found.', 404);
        }

        $authority = $this->assertInstanceCaseAccess($instance, $authority, true)['authority'];

        if ($instance['status'] !== 'draft') {
            throw new DomainException('Cannot modify non-draft clinical form instance.', 409);
        }

        $revRow = $this->db->table('guidance_form_definitions')
            ->where('id', (int) $instance['definition_revision_id'])
            ->where('branch_id', $tid)
            ->get()->getRowArray();

        $schemaVersion = (string) ($revRow['schema_version'] ?? '1.0.0');
        $schema = json_decode((string) ($revRow['schema_json'] ?? '{}'), true) ?: [];

        // Decrypt current draft and merge
        $currentDraft = $this->getClinicalDraft($instanceId, $tid, $authority);
        $mergedData = array_merge($currentDraft['data'] ?? [], $data);

        $errors = $this->definitionService->validateFormData($schema, $mergedData);
        if (!empty($errors)) {
            throw new InvalidArgumentException('Clinical form validation failed: ' . json_encode($errors), 422);
        }

        $canonicalJson = json_encode($mergedData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $encrypted = $this->cipher->encrypt(
            $canonicalJson,
            $tid,
            $instanceId,
            (int) $instance['definition_revision_id'],
            0,
            $schemaVersion
        );

        $existingDraft = $this->draftModel->findByInstance($tid, $instanceId);
        if ($existingDraft !== null) {
            $this->draftModel->upsertForInstance($tid, $instanceId, [
                'draft_cipher'         => $encrypted['cipher'],
                'draft_nonce'          => $encrypted['nonce'],
                'draft_tag'            => $encrypted['tag'],
                'draft_key_version'    => $encrypted['key_version'],
                'draft_schema_version' => $schemaVersion,
                'updated_by_user_id'   => $actorId,
            ]);
        }

        $instance['data'] = $mergedData;
        return $instance;
    }

    /**
     * Resolves actor identity safely and ensures clinical author credentials & standing.
     *
     * @param array<string, mixed>|null $actor
     * @param int|null $tenantId
     * @return array<string, mixed>
     */
    private function resolveClinicalAuthorAuthority(?array $actor, ?int $tenantId = null): array
    {
        $authority = $this->resolveActorIdentity($actor, $tenantId);
        $tid = (int) $authority['branch_id'];
        $actorId = (int) $authority['id'];

        $profile = $this->practitionerService->getPractitionerProfile($actorId, $tid);
        if ($profile === null) {
            throw new DomainException('Clinical record authoring requires an active practitioner profile.', 403);
        }

        if ((int) ($profile['is_active'] ?? 0) !== 1 || ($profile['professional_standing'] ?? '') !== 'active') {
            throw new DomainException('Practitioner is not in active professional standing.', 403);
        }

        if (!empty($profile['credential_expiry']) && strtotime((string) $profile['credential_expiry']) < strtotime(date('Y-m-d'))) {
            throw new DomainException('Practitioner credentials have expired.', 403);
        }

        $perms = $authority['permissions'] ?? [];
        if (!in_array('guidance.clinical.author', $perms, true)
            && !in_array('guidance.counseling.author', $perms, true)
            && !in_array('guidance.psychosocial.author', $perms, true)) {
            throw new DomainException('Actor lacks clinical author permission.', 403);
        }

        return $authority;
    }

    /**
     * Resolves authenticated actor identity without checking practitioner profiles.
     *
     * @param array<string, mixed>|null $actor
     * @param int|null $tenantId
     * @return array<string, mixed>
     */
    private function resolveActorIdentity(?array $actor, ?int $tenantId = null): array
    {
        $tid = $tenantId ?? ($actor['branch_id'] ?? CurrentBranch::id());
        try {
            return $this->accessPolicy->resolve($actor, null, lock: false);
        } catch (DomainException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            if ($actor !== null && isset($actor['id'])) {
                return $this->accessPolicy->authorize([
                    'id'        => (int) $actor['id'],
                    'branch_id' => $tid,
                ], null, lock: false);
            }
            throw new DomainException('An authenticated guidance account is required.', 403, $e);
        }
    }

    /**
     * Prepares clinical form data with sensible defaults for missing fields.
     *
     * @param string $canonicalKey
     * @param array<string, mixed> $data
     * @param array<string, mixed> $person
     * @param int $tenantId
     * @return array<string, mixed>
     */
    private function prepareClinicalFormData(
        string $canonicalKey,
        array $data,
        array $person,
        int $tenantId
    ): array {
        $clean = $data;
        unset($clean['actor'], $clean['_actor'], $clean['person_id'], $clean['case_id'], $clean['session_id'], $clean['appointment_id'], $clean['episode_id'], $clean['referral_id'], $clean['intake_id']);

        $fullName = trim(($person['first_name'] ?? '') . ' ' . ($person['last_name'] ?? ''));

        if ($canonicalKey === self::FORM_PSYCHOSOCIAL_INTERVIEW) {
            $student = $this->studentModel->scoped($tenantId)->where('person_id', (int) $person['id'])->first();
            $clean['client_type'] ??= 'walk_in';
            $clean['interview_date'] ??= date('Y-m-d');
            $clean['interview_time'] ??= date('H:i');
            $clean['student_name'] ??= $fullName !== '' ? $fullName : 'Student Name';
            $clean['student_id'] ??= $student['student_id'] ?? $person['mis_id'] ?? 'S-' . $person['id'];
            $programPart = trim((string) ($student['program'] ?? $student['course'] ?? ''));
            $yearPart = trim((string) ($student['year_level'] ?? ''));
            $combinedCourseYear = trim($programPart . ($yearPart !== '' ? ' - Year ' . $yearPart : ''));
            $clean['course_year'] ??= $combinedCourseYear !== '' ? $combinedCourseYear : 'N/A';
            $clean['presenting_concerns'] ??= 'Student presenting with academic adjustment concerns.';
            $clean['concern_severity'] ??= 'not_so_serious';
            $clean['privacy_consent_acknowledged'] ??= true;
        } elseif ($canonicalKey === self::FORM_PSYCHOSOCIAL_CONTACT) {
            $student = $this->studentModel->scoped($tenantId)->where('person_id', (int) $person['id'])->first();
            $programPart = trim((string) ($student['program'] ?? $student['course'] ?? ''));
            $yearPart = trim((string) ($student['year_level'] ?? ''));
            $combinedCourseYear = trim($programPart . ($yearPart !== '' ? ' - Year ' . $yearPart : ''));
            $clean['department'] ??= ($programPart !== '' ? $programPart : 'Office of the Guidance Center');
            $clean['session_date'] ??= date('Y-m-d');
            $clean['student_name'] ??= $fullName !== '' ? $fullName : 'Student Name';
            $clean['student_id'] ??= $student['student_id'] ?? $person['mis_id'] ?? 'S-' . $person['id'];
            $clean['course_year'] ??= $combinedCourseYear !== '' ? $combinedCourseYear : 'N/A';
            $clean['referral_source'] ??= 'walk_in';
            $clean['session_type'] ??= 'individual';
            $clean['presenting_concerns'] ??= 'Student presenting for psychosocial support contact session.';
            $clean['intervention_plan'] ??= 'Active listening, validation, and supportive coping guidance.';
            $clean['privacy_consent_acknowledged'] ??= true;
        } elseif ($canonicalKey === self::FORM_COUNSELING_CONTACT) {
            $student = $this->studentModel->scoped($tenantId)->where('person_id', (int) $person['id'])->first();
            $programPart = trim((string) ($student['program'] ?? $student['course'] ?? ''));
            $yearPart = trim((string) ($student['year_level'] ?? ''));
            $combinedCourseYear = trim($programPart . ($yearPart !== '' ? ' - Year ' . $yearPart : ''));
            $clean['department'] ??= ($programPart !== '' ? $programPart : 'Office of the Guidance Center');
            $clean['session_date'] ??= date('Y-m-d');
            $clean['student_name'] ??= $fullName !== '' ? $fullName : 'Student Name';
            $clean['student_id'] ??= $student['student_id'] ?? $person['mis_id'] ?? 'S-' . $person['id'];
            $clean['course_year'] ??= $combinedCourseYear !== '' ? $combinedCourseYear : 'N/A';
            $clean['referral_source'] ??= 'walk_in';
            if (in_array((string) ($clean['session_type'] ?? ''), ['regular', 'closure', ''], true)) {
                $clean['session_type'] = 'individual';
            }
            $clean['session_type'] ??= 'individual';
            $clean['presenting_concerns'] ??= 'Student presenting for counseling session.';
            $clean['intervention_plan'] ??= 'Supportive counseling intervention and coping strategies.';
            $clean['privacy_consent_acknowledged'] ??= true;
        }

        return $clean;
    }

    /** Validate the full stored graph before a form read, write, or supervisor exception. */
    private function assertInstanceCaseAccess(
        array $instance,
        array $authority,
        bool $write,
        bool $allowAssignedSupervisor = false
    ): array {
        return $this->contextPolicy->assertInstanceAccess($instance, $authority, $write, $allowAssignedSupervisor);
    }

    /** Same-connection metadata-only append; audit failure cannot become an empty success. */
    private function auditRead(string $event, string $entity, int $id, array $authority): void
    {
        try {
            (new AuditService(null, $this->db))->log(
                $event, $entity, (string) $id, 'read', [],
                (int) $authority['id'], (string) $authority['role']
            );
        } catch (\Throwable $exception) {
            throw new RuntimeException('Unable to audit guidance clinical read.', 503, $exception);
        }
    }
}
