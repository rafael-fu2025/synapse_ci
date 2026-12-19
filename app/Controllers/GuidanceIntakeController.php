<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\TablePage;
use App\Services\Access\InternRecordGuard;
use App\Services\AuthenticatedUser;
use App\Services\Guidance\GuidanceAccessPolicy;
use App\Services\Guidance\GuidanceCallSlipService;
use App\Services\Guidance\GuidanceIntakeService;
use App\Services\Guidance\GuidanceSafetyService;
use App\Services\PortalContext;
use App\Services\Scheduling\SchedulingClock;
use Closure;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class GuidanceIntakeController extends BaseController
{
    private GuidanceIntakeService $intakeService;
    private GuidanceSafetyService $safetyService;
    private GuidanceAccessPolicy $accessPolicy;
    private BaseConnection $db;
    private ?Closure $actorResolver = null;
    private ?Closure $portalActorResolver = null;

    public function __construct(
        ?GuidanceIntakeService $intakeService = null,
        ?GuidanceSafetyService $safetyService = null,
        ?GuidanceAccessPolicy $accessPolicy = null,
        ?BaseConnection $db = null,
        ?callable $actorResolver = null,
        ?callable $portalActorResolver = null
    ) {
        $this->db                  = $db ?? Database::connect();
        $this->intakeService       = $intakeService ?? new GuidanceIntakeService(db: $this->db);
        $this->safetyService       = $safetyService ?? new GuidanceSafetyService(db: $this->db);
        $this->accessPolicy        = $accessPolicy ?? new GuidanceAccessPolicy(db: $this->db);
        $this->actorResolver       = $actorResolver !== null ? Closure::fromCallable($actorResolver) : null;
        $this->portalActorResolver = $portalActorResolver !== null ? Closure::fromCallable($portalActorResolver) : null;
    }

    // -------------------------------------------------------------------------
    // Employee Portal Referral Submission
    // -------------------------------------------------------------------------

    /**
     * GET portal/referrals/create
     * Renders the General Referral intake form for employees referring students.
     */
    public function portalCreate()
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');

        try {
            $user     = $this->employeePortalActor();
            $tenantId = (int) $user['branch_id'];
            $catalog  = $this->intakeService->getConcernCatalog();

            // Referrer's own recent referrals across both Guidance and University Clinic
            $myReferrals = $this->db->table('referrals gir')
                ->select("gir.id, gir.referral_code AS referral_number, gir.referral_scope, gir.target_module, gir.source_type, gir.priority AS priority_hint, gir.status, gir.submitted_at, gir.created_at, p.first_name, p.last_name, p.mis_id")
                ->join('university_users p', 'p.id = gir.patient_person_id AND p.branch_id = gir.branch_id AND p.deleted_at IS NULL', 'left')
                ->where('gir.branch_id', $tenantId)
                ->where('gir.issuer_user_id', (int) $user['id'])
                ->groupStart()
                    ->where('gir.referral_scope', 'guidance_intake')
                    ->orGroupStart()
                        ->where('gir.referral_scope', 'cross_unit')
                        ->where('gir.source_module', 'employee')
                    ->groupEnd()
                ->groupEnd()
                ->orderBy('gir.id', 'DESC')
                ->limit(15)
                ->get()
                ->getResultArray();

            return view('portal/referrals/create', [
                'title'               => 'Student Referral',
                'pageTitle'           => 'Submit Student Referral',
                'catalog'             => $catalog,
                'clinicReasons'       => (new \App\Services\Referrals\ReferralService())->reasonOptions('clinic'),
                'priorityHints'       => GuidanceIntakeService::PRIORITY_HINTS,
                'myReferrals'         => $myReferrals,
                'user'                => $user,
                'breadcrumbs'         => [
                    ['label' => 'Campus Portal', 'url' => site_url('/portal')],
                    ['label' => 'Student Referral', 'url' => ''],
                ],
            ]);
        } catch (Throwable $error) {
            return $this->renderReadFailure($error, 'portalCreate');
        }
    }

    /**
     * POST portal/referrals/resolve-student
     * Resolves an active student strictly by exact MIS ID.
     */
    public function resolveStudent()
    {
        $this->response->setHeader('Cache-Control', 'no-store');

        try {
            $user     = $this->employeePortalActor();
            $tenantId = (int) $user['branch_id'];
            $person   = $this->intakeService->resolveStudent($this->postedMisId(), $tenantId);

            return $this->response->setStatusCode(200)->setJSON([
                'success' => true,
                'person'  => $person,
                'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
            ]);
        } catch (Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'resolveStudent');
            return $this->response->setStatusCode($status)->setJSON([
                'success' => false,
                'message' => $message,
                'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
            ]);
        }
    }

    /**
     * POST guidance/intake/resolve-subject
     * Resolves a person for an authorized Guidance intake workstation.
     */
    public function resolveSubject()
    {
        $this->response->setHeader('Cache-Control', 'no-store');

        try {
            $user     = $this->freshActor('guidance.intake.process');
            $tenantId = (int) $user['branch_id'];
            $person   = $this->intakeService->resolveSubject($this->postedMisId(), $tenantId);
            if (($user['role'] ?? '') === 'guidance_intern'
                && !empty($user['person_id'])
                && (int) ($person['id'] ?? 0) === (int) $user['person_id']) {
                throw new DomainException('Student interns cannot process their own intake record.', 403);
            }

            return $this->response->setStatusCode(200)->setJSON([
                'success' => true,
                'person'  => $person,
                'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
            ]);
        } catch (Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'resolveSubject');
            return $this->response->setStatusCode($status)->setJSON([
                'success' => false,
                'message' => $message,
                'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
            ]);
        }
    }

    /**
     * POST portal/referrals/store
     * Creates a draft referral or submits it live to Guidance.
     */
    public function portalStore()
    {
        return $this->mutateWithActor(
            fn (): array => $this->employeePortalActor(),
            function (array $actor): array {
                $tenantId       = (int) $actor['branch_id'];
                $action         = strtolower(trim((string) ($this->request->getPost('action') ?? 'submit')));
                $keepDraft      = $action === 'draft' || $this->request->getPost('keep_draft') === '1';
                $existingId     = (int) ($this->request->getPost('referral_id') ?? 0);

                if ($existingId > 0 && !$keepDraft) {
                    $existing = $this->intakeService->getReferral($existingId, $tenantId, false, $actor);
                    if ((int) $existing['referrer_user_id'] !== (int) $actor['id']) {
                        throw new DomainException('Only the original referrer may submit this draft.', 403);
                    }
                    $submitted = $this->intakeService->submitReferral($existingId, $actor);

                    return [
                        '/portal/referrals/create',
                        "Referral {$submitted['referral_number']} submitted to Guidance.",
                        $this->portalReferralsRefresh(['referral-list']),
                    ];
                }

                $targetDepartment = strtolower(trim((string) ($this->request->getPost('target_department') ?? 'guidance')));
                if (! in_array($targetDepartment, ['guidance', 'clinic'], true)) {
                    throw new DomainException('Select a valid target department (Guidance or University Clinic).', 422);
                }

                if ($targetDepartment === 'clinic') {
                    $subjectPersonIds = $this->parseSubjectPersonIds();
                    if ($subjectPersonIds === []) {
                        throw new DomainException('Add at least one student by exact MIS ID before submitting.', 422);
                    }
                    $clinicReasonCode = trim((string) ($this->request->getPost('clinic_reason_code') ?? ''));
                    $clinicReasons = (new \App\Services\Referrals\ReferralService())->reasonOptions('clinic');
                    if (! array_key_exists($clinicReasonCode, $clinicReasons)) {
                        throw new DomainException('Select a valid University Clinic referral reason.', 422);
                    }
                    $priorityHint = strtolower(trim((string) ($this->request->getPost('priority_hint') ?? 'routine')));
                    if (! in_array($priorityHint, GuidanceIntakeService::PRIORITY_HINTS, true)) {
                        $priorityHint = 'routine';
                    }
                    $narrative = trim((string) ($this->request->getPost('reasons_narrative') ?? ''));
                    $priorActions = trim((string) ($this->request->getPost('prior_actions_taken') ?? ''));
                    if ($narrative === '') {
                        throw new DomainException('Please describe the observed concern or medical issue.', 422);
                    }
                    $description = $priorActions !== '' ? ($narrative . "\n\nRemarks: " . $priorActions) : $narrative;
                    if (mb_strlen($description) > 2000) {
                        $description = mb_substr($description, 0, 2000);
                    }

                    $refModel = new \App\Models\ReferralModel();
                    $notificationService = new \App\Services\NotificationService();
                    $createdCodes = [];
                    $notifiedIds = [];

                    $this->db->transBegin();
                    try {
                        foreach ($subjectPersonIds as $personId) {
                            $student = $this->db->table('university_users')
                                ->where('branch_id', $tenantId)
                                ->where('id', $personId)
                                ->where('deleted_at', null)
                                ->get()
                                ->getRowArray();
                            if (! is_array($student)) {
                                throw new DomainException('One of the selected students could not be found.', 404);
                            }
                            $code = 'REF-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                            $refId = $refModel->insert([
                                'branch_id'          => $tenantId,
                                'referral_scope'     => 'cross_unit',
                                'referral_code'      => $code,
                                'patient_person_id'  => $personId,
                                'source_module'      => 'employee',
                                'target_module'      => 'clinic',
                                'issuer_user_id'     => (int) $actor['id'],
                                'priority'           => $priorityHint,
                                'reason_code'        => $clinicReasonCode,
                                'reason_description' => $description,
                                'status'             => 'submitted',
                            ], true);
                            if (! $refId) {
                                throw new DomainException('Unable to submit University Clinic referral.', 500);
                            }
                            $insertedRow = $this->db->table('referrals')
                                ->where('branch_id', $tenantId)
                                ->where('id', (int) $refId)
                                ->get()
                                ->getRowArray();
                            if (is_array($insertedRow)) {
                                foreach ($notificationService->notifyReferral($insertedRow) as $nid) {
                                    $notifiedIds[] = (int) $nid;
                                }
                            }
                            $createdCodes[] = $code;
                            (new \App\Services\Audit\AuditService())->log(
                                'referral.created',
                                'referrals',
                                (string) $refId,
                                'create',
                                ['referral_code' => $code, 'source_module' => 'employee', 'target_module' => 'clinic', 'priority' => $priorityHint],
                                (int) $actor['id'],
                                (string) ($actor['role'] ?? 'employee')
                            );
                        }
                        if (! $this->db->transStatus()) {
                            throw new DomainException('Unable to submit University Clinic referral.', 500);
                        }
                        $this->db->transCommit();
                    } catch (Throwable $txError) {
                        $this->db->transRollback();
                        throw $txError;
                    }

                    if ($notifiedIds !== []) {
                        try {
                            (new \App\Services\NotificationInvalidation($this->db))->publishCommitted($tenantId, $notifiedIds);
                        } catch (Throwable $notifyError) {
                            \App\Services\Logging\SafeExceptionLogger::log($notifyError, 'portal.referrals.clinic_notify', ['branch_id' => $tenantId], 'warning');
                        }
                    }

                    $count = count($createdCodes);

                    return [
                        '/portal/referrals/create',
                        $count === 1
                            ? "Referral {$createdCodes[0]} submitted to University Clinic."
                            : "{$count} referrals submitted to University Clinic.",
                        $this->portalReferralsRefresh(['referral-form', 'referral-list']),
                    ];
                }

                [$sourceType, $subjectPersonIds, $selections, $narrative, $priorActions, $priorityHint] = $this->parseValidatedEmployeeIntakeInput();

                $referrals = $this->intakeService->createEmployeeReferrals(
                    $subjectPersonIds,
                    $sourceType,
                    $selections,
                    $narrative,
                    $priorActions,
                    $priorityHint,
                    !$keepDraft,
                    $actor
                );
                $count = count($referrals);

                return [
                    '/portal/referrals/create',
                    $keepDraft
                        ? ($count === 1 ? 'Referral draft saved.' : "{$count} referral drafts saved.")
                        : ($count === 1 ? 'Referral submitted to Guidance.' : "{$count} referrals submitted to Guidance."),
                    $this->portalReferralsRefresh(['referral-form', 'referral-list']),
                ];
            },
            '/portal/referrals/create'
        );
    }

    /**
     * POST guidance/intake/staff-create
     * Creates a walk-in or teacher-accompanied referral recorded directly by Guidance staff.
     */
    public function staffCreate()
    {
        return $this->mutateWithActor(
            fn (): array => $this->freshActor('guidance.intake.process'),
            function (array $actor): array {
                $tenantId  = (int) $actor['branch_id'];
                $action    = strtolower(trim((string) ($this->request->getPost('action') ?? 'submit')));
                $keepDraft = $action === 'draft' || $this->request->getPost('keep_draft') === '1';

                [$sourceType, $subjectPersonId, $selections, $narrative, $priorActions, $priorityHint] = $this->parseValidatedIntakeInput(
                    $tenantId,
                    ['staff_on_behalf', 'employee_teacher'],
                    'staff_on_behalf'
                );
                if (($actor['role'] ?? '') === 'guidance_intern'
                    && !empty($actor['person_id'])
                    && $subjectPersonId === (int) $actor['person_id']) {
                    throw new DomainException('Student interns cannot process their own intake record.', 403);
                }

                $draft = $this->intakeService->createDraft(
                    $subjectPersonId,
                    $sourceType,
                    $selections,
                    $narrative,
                    $priorActions,
                    $priorityHint,
                    $actor
                );

                if ($keepDraft) {
                    return [
                        '/guidance/intake',
                        "Walk-in referral draft {$draft['referral_number']} saved.",
                        $this->refreshRegionsOrNavigate('guidance.intake.queue', ['walkin-form', 'queue'], site_url('/guidance/intake'), site_url('/guidance/intake')),
                    ];
                }

                $submitted = $this->intakeService->submitReferral((int) $draft['id'], $actor);

                return [
                    '/guidance/intake/' . (int) $submitted['id'],
                    "Referral {$submitted['referral_number']} submitted to Guidance intake queue.",
                    $this->refreshRegionsOrNavigate('guidance.intake.queue', ['walkin-form', 'queue'], site_url('/guidance/intake'), site_url('/guidance/intake')),
                ];
            },
            '/guidance/intake'
        );
    }

    /** @return list<int> */
    private function parseSubjectPersonIds(): array
    {
        $rawSubjectIds = $this->request->getPost('subject_person_ids') ?? [];
        if (!is_array($rawSubjectIds)) {
            throw new InvalidArgumentException('Select at least one student for this referral.', 422);
        }
        $subjectPersonIds = [];
        foreach ($rawSubjectIds as $rawId) {
            if (!is_int($rawId) && !(is_string($rawId) && preg_match('/\A[1-9][0-9]*\z/D', $rawId) === 1)) {
                throw new InvalidArgumentException('Selected students must use valid person identifiers.', 422);
            }
            $subjectPersonIds[(int) $rawId] = (int) $rawId;
        }
        $subjectPersonIds = array_values($subjectPersonIds);
        if ($subjectPersonIds === []) {
            throw new InvalidArgumentException('Select at least one student for this referral.', 422);
        }
        if (count($subjectPersonIds) > GuidanceIntakeService::MAX_PORTAL_STUDENTS) {
            throw new InvalidArgumentException('Select no more than ' . GuidanceIntakeService::MAX_PORTAL_STUDENTS . ' students per referral form.', 422);
        }

        return $subjectPersonIds;
    }

    /**
     * Parses the employee portal form, including its bounded list of student subjects.
     *
     * @return array{0: string, 1: array<int, int>, 2: array<int|string, mixed>, 3: string, 4: ?string, 5: string}
     */
    private function parseValidatedEmployeeIntakeInput(): array
    {
        $sourceType = trim((string) ($this->request->getPost('source_type') ?? 'employee_teacher'));
        if (!in_array($sourceType, ['employee_teacher', 'staff_on_behalf'], true)) {
            throw new InvalidArgumentException('Select a valid employee referral type.', 422);
        }

        $subjectPersonIds = $this->parseSubjectPersonIds();
        [$selections, $narrative, $priorActions, $priorityHint] = $this->parseSharedIntakeFields();

        return [$sourceType, $subjectPersonIds, $selections, $narrative, $priorActions, $priorityHint];
    }

    /**
     * Parses and validates shared General Referral concern-catalog and subject fields.
     *
     * @param array<int, string> $allowedSources
     * @return array{0: string, 1: int, 2: array<int|string, mixed>, 3: string, 4: ?string, 5: string}
     */
    private function parseValidatedIntakeInput(
        int $tenantId,
        array $allowedSources,
        string $defaultSource
    ): array {
        $sourceType = trim((string) ($this->request->getPost('source_type') ?? $defaultSource));
        if (!in_array($sourceType, $allowedSources, true)) {
            throw new InvalidArgumentException('Select a valid referral source type.', 422);
        }

        $subjectPersonId = (int) ($this->request->getPost('subject_person_id') ?? 0);
        if ($subjectPersonId <= 0) {
            $misId = trim((string) ($this->request->getPost('mis_id') ?? ''));
            if ($misId === '') {
                throw new InvalidArgumentException('Look up the student or employee using an exact MIS ID first.', 422);
            }
            $resolved        = $this->intakeService->resolveSubject($misId, $tenantId);
            $subjectPersonId = (int) $resolved['person_id'];
        }

        [$selections, $narrative, $priorActions, $priorityHint] = $this->parseSharedIntakeFields();

        return [$sourceType, $subjectPersonId, $selections, $narrative, $priorActions, $priorityHint];
    }

    /**
     * @return array{0: array<int|string, mixed>, 1: string, 2: ?string, 3: string}
     */
    private function parseSharedIntakeFields(): array
    {
        $catalog     = $this->intakeService->getConcernCatalog();
        $validCodes  = array_keys($catalog['checklist'] ?? []);
        $rawReasons  = $this->request->getPost('reasons') ?? $this->request->getPost('selections') ?? [];
        $reasonCodes = [];
        if (is_array($rawReasons)) {
            foreach ($rawReasons as $code) {
                if (is_string($code) && in_array($code, $validCodes, true)) {
                    $reasonCodes[] = $code;
                }
            }
        }
        $reasonCodes = array_values(array_unique($reasonCodes));
        if ($reasonCodes === []) {
            throw new InvalidArgumentException('Select at least one concern from the catalog.', 422);
        }

        $otherSpecify = trim((string) ($this->request->getPost('reasons_other_specify') ?? ''));
        $selections   = $otherSpecify !== ''
            ? ['items' => $reasonCodes, 'other_specify' => mb_substr($otherSpecify, 0, 500)]
            : $reasonCodes;

        $narrative = trim((string) ($this->request->getPost('reasons_narrative') ?? $this->request->getPost('narrative') ?? ''));
        if ($narrative === '') {
            throw new InvalidArgumentException('Referral narrative is required.', 422);
        }

        $priorActionsRaw = trim((string) ($this->request->getPost('remarks') ?? $this->request->getPost('prior_actions_taken') ?? $this->request->getPost('prior_actions') ?? ''));
        $priorActions    = $priorActionsRaw !== '' ? $priorActionsRaw : null;

        $priorityHint = trim((string) ($this->request->getPost('priority_hint') ?? 'routine'));
        if (!in_array($priorityHint, GuidanceIntakeService::PRIORITY_HINTS, true)) {
            throw new InvalidArgumentException('Select a valid priority attention hint.', 422);
        }

        return [$selections, $narrative, $priorActions, $priorityHint];
    }

    // -------------------------------------------------------------------------
    // Guidance Intake Triage & Queue
    // -------------------------------------------------------------------------

    /**
     * GET guidance/intake
     * Lists tenant-scoped guidance intake referrals and incoming Clinic referrals eligible for bridging.
     */
    public function index()
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');

        try {
            $actor    = $this->freshActor('guidance.intake.process');
            $tenantId = (int) $actor['branch_id'];
            $query = $this->request->getGet();
            $intakePage = TablePage::forList($query, 'intake_page');
            $incomingPage = TablePage::forList($query, 'incoming_page');

            $statusFilter   = trim((string) ($this->request->getGet('status') ?? ''));
            $priorityFilter = trim((string) ($this->request->getGet('priority_hint') ?? ''));

            $builder = $this->db->table('referrals gir')
                ->select('gir.id, gir.referral_code AS referral_number, gir.source_type, gir.clinic_referral_id, gir.patient_person_id AS subject_person_id, gir.referrer_name_snapshot, gir.referrer_department_snapshot, gir.priority AS priority_hint, gir.status, gir.assigned_user_id AS assigned_counsellor_user_id, gir.target_case_id AS linked_case_id, gir.submitted_at, gir.received_at, gir.triaged_at, gir.created_at, p.first_name, p.last_name, p.mis_id, p.kind, u.username as assigned_counsellor_username')
                ->join('university_users p', 'p.id = gir.patient_person_id AND p.branch_id = gir.branch_id AND p.deleted_at IS NULL', 'left')
                ->join('user_accounts u', 'u.id = gir.assigned_user_id AND u.branch_id = gir.branch_id', 'left')
                ->where('gir.branch_id', $tenantId)
                ->where('gir.referral_scope', 'guidance_intake');

            // Interns must never see their own referral in the staff triage queue. Applied before
            // the totals are counted so pagination cannot reveal that a hidden row exists.
            InternRecordGuard::excludeSelf($builder, $actor, 'gir.patient_person_id');

            $intakeTotal = (clone $builder)->countAllResults();
            if ($statusFilter !== '' && in_array($statusFilter, GuidanceIntakeService::STATUSES, true)) {
                $builder->where('gir.status', $statusFilter);
            }
            if ($priorityFilter !== '' && in_array($priorityFilter, GuidanceIntakeService::PRIORITY_HINTS, true)) {
                $builder->where('gir.priority', $priorityFilter);
            }
            $intakeFiltered = (clone $builder)->countAllResults();
            $intakePagination = $intakePage->metadata($intakeTotal, $intakeFiltered);

            $referrals = $builder
                ->orderBy("CASE gir.priority WHEN 'crisis' THEN 1 WHEN 'urgent' THEN 2 ELSE 3 END", '', false)
                ->orderBy('gir.created_at', 'DESC')
                ->orderBy('gir.id', 'DESC')
                ->limit($intakePagination['per_page'], ($intakePagination['page'] - 1) * $intakePagination['per_page'])
                ->get()
                ->getResultArray();

            // Incoming Clinic referrals targeting guidance (read-only view + bridge status)
            $incomingBuilder = $this->db->table('referrals r')
                ->select('r.id, r.referral_code, r.priority, r.reason_code, r.status, r.created_at, p.first_name, p.last_name, p.mis_id, u.username as issuer_name, gir.id as bridged_intake_id, gir.referral_code as bridged_referral_number')
                ->join('university_users p', 'p.id = r.patient_person_id AND p.branch_id = r.branch_id AND p.deleted_at IS NULL', 'left')
                ->join('user_accounts u', 'u.id = r.issuer_user_id AND u.branch_id = r.branch_id', 'left')
                ->join('referrals gir', "gir.clinic_referral_id = r.id AND gir.branch_id = r.branch_id AND gir.referral_scope = 'guidance_intake'", 'left')
                ->where('r.branch_id', $tenantId)
                ->where('r.referral_scope', 'cross_unit')
                ->where('r.target_module', 'guidance')
                ->whereIn('r.status', ['submitted', 'acknowledged']);
            // Interns must never see their own clinic referral in the incoming guidance queue either.
            InternRecordGuard::excludeSelf($incomingBuilder, $actor, 'r.patient_person_id');
            $incomingTotal = (clone $incomingBuilder)->countAllResults();
            $incomingPagination = $incomingPage->metadata($incomingTotal, $incomingTotal);
            $clinicReferrals = $incomingBuilder
                ->orderBy("CASE r.priority WHEN 'crisis' THEN 1 WHEN 'urgent' THEN 2 ELSE 3 END", '', false)
                ->orderBy('r.created_at', 'DESC')
                ->orderBy('r.id', 'DESC')
                ->limit($incomingPagination['per_page'], ($incomingPagination['page'] - 1) * $incomingPagination['per_page'])
                ->get()
                ->getResultArray();

            return view('guidance/intake/index', [
                'title'                => 'Guidance Intake & Safety Queue',
                'pageTitle'            => 'Guidance Intake Queue',
                'referrals'            => $referrals,
                'clinicReferrals'      => $clinicReferrals,
                'intakePagination'     => $intakePagination,
                'incomingPagination'   => $incomingPagination,
                'statuses'             => GuidanceIntakeService::STATUSES,
                'priorityHints'        => GuidanceIntakeService::PRIORITY_HINTS,
                'concernCatalog'       => $this->intakeService->getConcernCatalog(),
                'statusFilter'         => $statusFilter,
                'priorityFilter'       => $priorityFilter,
                'actor'                => $actor,
                'breadcrumbs'          => [
                    ['label' => 'Guidance', 'url' => site_url('/guidance')],
                    ['label' => 'Intake Queue', 'url' => ''],
                ],
            ]);
        } catch (Throwable $error) {
            return $this->renderReadFailure($error, 'index');
        }
    }

    /**
     * GET guidance/intake/(:num)
     * Renders decrypted intake referral detail, chronology, workflow actions, and safety triage/escalation panel.
     */
    public function show(int $id)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');

        try {
            $actor    = $this->freshActor('guidance.intake.process');
            $tenantId = (int) $actor['branch_id'];
            $referral = $this->intakeService->getReferral($id, $tenantId, true, $actor);

            $subjectPerson = $this->db->table('university_users')
                ->where('id', (int) $referral['subject_person_id'])
                ->where('branch_id', $tenantId)
                ->where('deleted_at', null)
                ->get()
                ->getRowArray();

            $studentProfile = ($subjectPerson !== null && ($subjectPerson['kind'] ?? '') === 'student')
                ? $subjectPerson
                : null;

            $counselors = $this->db->table('user_accounts u')
                ->select('u.id, u.username, u.role, p.first_name, p.last_name')
                ->join('university_users p', 'p.id = u.person_id AND p.branch_id = u.branch_id AND p.deleted_at IS NULL', 'left')
                ->where('u.branch_id', $tenantId)
                ->where('u.status', 'active')
                ->where('u.deleted_at', null)
                ->whereIn('u.role', ['counsellor', 'guidance_supervisor', 'guidance_admin'])
                ->orderBy('p.last_name', 'ASC')
                ->get()
                ->getResultArray();

            $candidateCases = $this->db->table('counselling_cases')
                ->select('id, branch_id, person_id, counsellor_user_id, case_number, title, status, category, opened_at')
                ->where('branch_id', $tenantId)
                ->where('person_id', (int) $referral['subject_person_id'])
                ->where('deleted_at', null)
                ->orderBy('id', 'DESC')
                ->limit(25)
                ->get()
                ->getResultArray();

            $existingCases = array_values(array_slice(array_filter(
                $candidateCases,
                fn (array $caseRow): bool => $this->accessPolicy->canReadCase($caseRow, $actor)
            ), 0, 10));

            $permissions        = $actor['permissions'] ?? [];
            $isSuper            = ($actor['role'] ?? '') === 'superadmin';
            $hasSafetyTriage    = $isSuper || in_array('guidance.safety.triage', $permissions, true);
            $isQualifiedSafety  = $hasSafetyTriage && $this->safetyService->canPerformSafetyAssessment((int) $actor['id'], $tenantId);

            $callSlipService          = new GuidanceCallSlipService(accessPolicy: $this->accessPolicy, db: $this->db);
            $hasCallSlipPerm          = $isSuper || in_array('guidance.call_slips.issue', $permissions, true);
            $actorEligibleForCallSlip = $this->isCallSlipEligible($callSlipService, (int) $actor['id'], $tenantId);
            $eligibleCounselorIds     = [];
            foreach ($counselors as $c) {
                $cid = (int) ($c['id'] ?? 0);
                if ($cid > 0 && $this->isCallSlipEligible($callSlipService, $cid, $tenantId)) {
                    $eligibleCounselorIds[] = $cid;
                }
            }
            $canIssueCallSlip = $hasCallSlipPerm && ($actorEligibleForCallSlip || $eligibleCounselorIds !== []);

            $issuedCallSlips = [];
            if (!empty($referral['subject_person_id'])) {
                $slipQuery = $this->db->table('guidance_call_slips')
                    ->select('id, call_slip_number, call_date, call_time, purpose, attendance_status, created_at')
                    ->where('branch_id', $tenantId)
                    ->where('person_id', (int) $referral['subject_person_id'])
                    ->where('deleted_at', null);
                if (!empty($referral['created_at'])) {
                    $slipQuery->where('created_at >=', (string) $referral['created_at']);
                }
                $issuedCallSlips = $slipQuery->orderBy('id', 'DESC')->limit(5)->get()->getResultArray();
            }

            $nowManila = SchedulingClock::now();
            $defaultCallDate = ((int) $nowManila->format('H')) < 15
                ? $nowManila->format('Y-m-d')
                : $nowManila->modify('next weekday')->format('Y-m-d');
            $defaultCallTime    = '09:00';
            $defaultCallPurpose = $this->intakeService->inferCallSlipPurpose($referral);

            $safetyHistory = null;
            $safetyDenied  = false;
            try {
                $safetyHistory = $this->safetyService->getSafetyHistory((int) $referral['subject_person_id'], $actor);
            } catch (DomainException) {
                $safetyDenied = true;
            }

            $catalog = $this->intakeService->getConcernCatalog();

            return view('guidance/intake/view', [
                'title'                    => 'Referral ' . $referral['referral_number'],
                'pageTitle'                => 'Intake Referral ' . $referral['referral_number'],
                'referral'                 => $referral,
                'subjectPerson'            => $subjectPerson,
                'studentProfile'           => $studentProfile,
                'counselors'               => $counselors,
                'existingCases'            => $existingCases,
                'catalogChecklist'         => $catalog['checklist'] ?? [],
                'priorityHints'            => GuidanceIntakeService::PRIORITY_HINTS,
                'riskLevels'               => GuidanceSafetyService::RISK_LEVELS,
                'escalationChannels'       => GuidanceSafetyService::ESCALATION_CHANNELS,
                'safetyHistory'            => $safetyHistory,
                'safetyDenied'             => $safetyDenied,
                'isQualifiedSafety'        => $isQualifiedSafety,
                'canLinkCase'              => $isSuper || in_array('guidance.cases.write', $permissions, true),
                'canIssueCallSlip'         => $canIssueCallSlip,
                'actorEligibleForCallSlip' => $actorEligibleForCallSlip,
                'eligibleCounselorIds'     => $eligibleCounselorIds,
                'issuedCallSlips'          => $issuedCallSlips,
                'callSlipPurposeLabels'    => GuidanceCallSlipService::PURPOSE_LABELS,
                'defaultCallDate'          => $defaultCallDate,
                'defaultCallTime'          => $defaultCallTime,
                'defaultCallPurpose'       => $defaultCallPurpose,
                'actor'                    => $actor,
                'breadcrumbs'              => [
                    ['label' => 'Guidance', 'url' => site_url('/guidance')],
                    ['label' => 'Intake Queue', 'url' => site_url('/guidance/intake')],
                    ['label' => $referral['referral_number'], 'url' => ''],
                ],
            ]);
        } catch (Throwable $error) {
            return $this->renderReadFailure($error, 'show', $id);
        }
    }

    /**
     * POST guidance/intake/(:num)/receive
     */
    public function receive(int $id)
    {
        return $this->mutateGuidance(function (array $actor) use ($id): array {
            $this->intakeService->receiveReferral($id, $actor);
            return [
                '/guidance/intake/' . $id,
                'Referral marked as received.',
                $this->intakeRefresh($id, ['header', 'receive-action', 'chronology']),
            ];
        }, '/guidance/intake/' . $id, 'guidance.intake.process');
    }

    /**
     * POST guidance/intake/(:num)/triage
     */
    public function triage(int $id)
    {
        return $this->mutateGuidance(function (array $actor) use ($id): array {
            $priorityHint = trim((string) $this->request->getPost('priority_hint'));
            if (!in_array($priorityHint, GuidanceIntakeService::PRIORITY_HINTS, true)) {
                throw new InvalidArgumentException('Select a valid priority attention hint.', 422);
            }
            $triageNotesRaw = trim((string) ($this->request->getPost('triage_notes') ?? ''));
            $triageNotes    = $triageNotesRaw !== '' ? $triageNotesRaw : null;

            $this->intakeService->triageReferral($id, $priorityHint, $triageNotes, $actor);

            return [
                '/guidance/intake/' . $id,
                'Intake priority attention hint and triage notes updated.',
                $this->intakeRefresh($id, ['header', 'payload', 'receive-action', 'triage-form', 'chronology']),
            ];
        }, '/guidance/intake/' . $id, 'guidance.safety.triage');
    }

    /**
     * POST guidance/intake/(:num)/accept
     */
    public function accept(int $id)
    {
        return $this->mutateGuidance(function (array $actor) use ($id): array {
            $tenantId    = (int) $actor['branch_id'];
            $permissions = $actor['permissions'] ?? [];
            $isSuper     = ($actor['role'] ?? '') === 'superadmin';

            $assignedRaw = trim((string) ($this->request->getPost('assigned_counsellor_user_id') ?? ''));
            $assignedId  = null;
            if ($assignedRaw === 'auto') {
                $referralBefore = $this->intakeService->getReferral($id, $tenantId, false, $actor);
                $assignedId     = $this->intakeService->selectLeastLoadedCounselor($tenantId, (int) ($referralBefore['subject_person_id'] ?? 0));
            } elseif ($assignedRaw !== '' && (int) $assignedRaw > 0) {
                $assignedId = (int) $assignedRaw;
            }

            $autoOpenCase      = in_array((string) ($this->request->getPost('auto_open_case') ?? ''), ['1', 'true', 'on', 'yes'], true);
            $existingRaw       = $this->request->getPost('existing_case_id');
            $existingCaseId    = ($existingRaw !== null && $existingRaw !== '' && (int) $existingRaw > 0) ? (int) $existingRaw : null;
            $autoIssueCallSlip = in_array((string) ($this->request->getPost('auto_issue_call_slip') ?? ''), ['1', 'true', 'on', 'yes'], true);

            if ($autoOpenCase && !$isSuper && !in_array('guidance.cases.write', $permissions, true)) {
                throw new DomainException('You are not authorized to open or link counseling cases.', 403);
            }

            $callSlipService   = null;
            $callSlipPayload   = null;
            $issuingCounselorId = null;
            if ($autoIssueCallSlip) {
                if (!$isSuper && !in_array('guidance.call_slips.issue', $permissions, true)) {
                    throw new DomainException('You are not authorized to issue guidance call slips.', 403);
                }

                $callDate         = trim((string) ($this->request->getPost('call_date') ?? ''));
                $callTime         = trim((string) ($this->request->getPost('call_time') ?? ''));
                $callPurpose      = trim((string) ($this->request->getPost('call_purpose') ?? ''));
                $callPurposeOther = trim((string) ($this->request->getPost('call_purpose_other') ?? ''));
                $deliveryNotes    = trim((string) ($this->request->getPost('call_delivery_notes') ?? ''));

                if ($callDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $callDate) || !strtotime($callDate)) {
                    throw new InvalidArgumentException('Valid call_date (YYYY-MM-DD) is required when issuing a Call Slip.', 422);
                }
                if ($callTime === '' || !preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $callTime)) {
                    throw new InvalidArgumentException('Valid call_time (HH:MM) is required when issuing a Call Slip.', 422);
                }
                if (!in_array($callPurpose, GuidanceCallSlipService::VALID_PURPOSES, true)) {
                    throw new InvalidArgumentException('Select a valid Call Slip purpose.', 422);
                }
                if ($callPurpose === 'others' && $callPurposeOther === '') {
                    throw new InvalidArgumentException('Specify the Call Slip purpose when Others is selected.', 422);
                }

                $callSlipService = new GuidanceCallSlipService(accessPolicy: $this->accessPolicy, db: $this->db);
                $actorId = (int) $actor['id'];
                if ($this->isCallSlipEligible($callSlipService, $actorId, $tenantId)) {
                    $issuingCounselorId = $actorId;
                } elseif ($assignedId !== null && $this->isCallSlipEligible($callSlipService, $assignedId, $tenantId)) {
                    $issuingCounselorId = $assignedId;
                } else {
                    throw new DomainException('Professional eligibility required: active qualified practitioner profile not found to issue a call slip.', 403);
                }

                $callSlipPayload = [
                    'call_date'                    => $callDate,
                    'call_time'                    => $callTime,
                    'purpose'                      => $callPurpose,
                    'purpose_other'                => $callPurposeOther !== '' ? $callPurposeOther : null,
                    'delivery_notes'               => $deliveryNotes !== '' ? $deliveryNotes : null,
                    'issuing_counselor_user_id'    => $issuingCounselorId,
                    'appointment_provider_user_id' => $assignedId ?? $issuingCounselorId,
                    'actor'                        => $actor,
                ];
            }

            $accepted = $this->intakeService->acceptReferral($id, $assignedId, $actor);

            $linkedCaseId = !empty($accepted['linked_case_id']) ? (int) $accepted['linked_case_id'] : null;
            if ($autoOpenCase && $linkedCaseId === null) {
                $linked       = $this->intakeService->linkToCase($id, $existingCaseId, $actor);
                $linkedCaseId = !empty($linked['linked_case_id']) ? (int) $linked['linked_case_id'] : null;
            }

            $callSlipNumber = null;
            if ($autoIssueCallSlip && $callSlipService !== null && $callSlipPayload !== null) {
                $callSlipPayload['person_id'] = (int) $accepted['subject_person_id'];
                $slip           = $callSlipService->issueCallSlip($callSlipPayload, $tenantId);
                $callSlipNumber = (string) ($slip['call_slip_number'] ?? '');
            }

            $message = 'Referral accepted into Guidance caseload.';
            if ($autoOpenCase && $linkedCaseId !== null && $callSlipNumber !== null && $callSlipNumber !== '') {
                $message = "Referral accepted, linked to Counseling Case #{$linkedCaseId}, Call Slip {$callSlipNumber} issued, and confirmed appointment scheduled.";
            } elseif ($autoOpenCase && $linkedCaseId !== null) {
                $message = "Referral accepted and linked to Counseling Case #{$linkedCaseId}.";
            } elseif ($callSlipNumber !== null && $callSlipNumber !== '') {
                $message = "Referral accepted, Call Slip {$callSlipNumber} issued, and confirmed appointment scheduled.";
            }

            return [
                '/guidance/intake/' . $id,
                $message,
                $this->intakeRefresh($id),
            ];
        }, '/guidance/intake/' . $id, 'guidance.intake.process');
    }

    private function isCallSlipEligible(GuidanceCallSlipService $service, int $userId, int $tenantId): bool
    {
        try {
            $service->assertPractitionerEligibility($userId, $tenantId);
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    /**
     * POST guidance/intake/(:num)/decline
     */
    public function decline(int $id)
    {
        return $this->mutateGuidance(function (array $actor) use ($id): array {
            $this->requireConfirmation();
            $reason = trim((string) ($this->request->getPost('decline_reason') ?? $this->request->getPost('reason') ?? ''));
            if ($reason === '') {
                throw new InvalidArgumentException('A decline reason is required.', 422);
            }

            $this->intakeService->declineReferral($id, $reason, $actor);

            return [
                '/guidance/intake/' . $id,
                'Referral declined.',
                $this->intakeRefresh($id),
            ];
        }, '/guidance/intake/' . $id, 'guidance.intake.process');
    }

    /**
     * POST guidance/intake/(:num)/link-case
     */
    public function linkCase(int $id)
    {
        return $this->mutateGuidance(function (array $actor) use ($id): array {
            $existingRaw    = $this->request->getPost('existing_case_id');
            $existingCaseId = ($existingRaw !== null && $existingRaw !== '') ? (int) $existingRaw : null;
            if ($existingCaseId !== null && $existingCaseId <= 0) {
                $existingCaseId = null;
            }

            $linked = $this->intakeService->linkToCase($id, $existingCaseId, $actor);

            return [
                '/guidance/intake/' . $id,
                'Referral linked to Counseling Case #' . ($linked['linked_case_id'] ?? ''),
                $this->intakeRefresh($id),
            ];
        }, '/guidance/intake/' . $id, 'guidance.cases.write');
    }

    /**
     * POST guidance/intake/(:num)/withdraw
     * Permitted only by the original employee referrer prior to triage.
     */
    public function withdraw(int $id)
    {
        return $this->mutateWithActor(
            fn (): array => $this->employeePortalActor(),
            function (array $actor) use ($id): array {
                $this->requireConfirmation();
                $tenantId = (int) $actor['branch_id'];

                $clinicRef = $this->db->table('referrals')
                    ->where('branch_id', $tenantId)
                    ->where('id', $id)
                    ->where('referral_scope', 'cross_unit')
                    ->where('source_module', 'employee')
                    ->where('target_module', 'clinic')
                    ->get()
                    ->getRowArray();

                if (is_array($clinicRef)) {
                    if ((int) ($clinicRef['issuer_user_id'] ?? 0) !== (int) $actor['id']) {
                        throw new DomainException('Only the original referrer may withdraw this referral.', 403);
                    }
                    if (($clinicRef['status'] ?? '') !== 'submitted') {
                        throw new DomainException('Clinic referrals can only be withdrawn before Clinic acknowledges them.', 409);
                    }
                    $this->db->table('referrals')
                        ->where('branch_id', $tenantId)
                        ->where('id', $id)
                        ->where('status', 'submitted')
                        ->update(['status' => 'withdrawn', 'closed_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
                    (new \App\Services\Audit\AuditService())->log(
                        'referral.withdrawn',
                        'referrals',
                        (string) $id,
                        'withdraw',
                        ['referral_code' => $clinicRef['referral_code'] ?? '', 'target_module' => 'clinic'],
                        (int) $actor['id'],
                        (string) ($actor['role'] ?? 'employee')
                    );

                    return [
                        '/portal/referrals/create',
                        'University Clinic referral withdrawn prior to acknowledgment.',
                        $this->portalReferralsRefresh(['referral-list']),
                    ];
                }

                $this->intakeService->withdrawReferral($id, $actor);

                $isGuidanceStaff = PortalContext::isRolePermitted((string) ($actor['role'] ?? ''), PortalContext::PORTAL_GUIDANCE);
                $redirect        = $isGuidanceStaff ? '/guidance/intake/' . $id : '/portal/referrals/create';

                return [
                    $redirect,
                    'Referral withdrawn prior to triage.',
                    $isGuidanceStaff ? $this->intakeRefresh($id) : $this->portalReferralsRefresh(['referral-list']),
                ];
            },
            '/portal/referrals/create'
        );
    }

    /**
     * Compatibility route for an original employee referrer using the Guidance-host URL.
     */
    public function withdrawGuidance(int $id)
    {
        return $this->mutateWithActor(
            fn (): array => $this->employeePortalActor(),
            function (array $actor) use ($id): array {
                $this->requireConfirmation();
                $this->intakeService->withdrawReferral($id, $actor);

                return [
                    '/guidance/intake/' . $id,
                    'Referral withdrawn prior to triage.',
                    $this->intakeRefresh($id),
                ];
            },
            '/guidance/intake/' . $id
        );
    }

    /**
     * POST guidance/intake/(:num)/external-handoff
     */
    public function externalHandoff(int $id)
    {
        return $this->mutateGuidance(function (array $actor) use ($id): array {
            $this->requireConfirmation();
            $facility = trim((string) ($this->request->getPost('external_facility') ?? $this->request->getPost('facility_name') ?? ''));
            $notes    = trim((string) ($this->request->getPost('handoff_notes') ?? $this->request->getPost('notes') ?? ''));
            if ($facility === '') {
                throw new InvalidArgumentException('External facility name is required.', 422);
            }

            $this->intakeService->externalHandoff($id, $facility, $notes, $actor);

            return [
                '/guidance/intake/' . $id,
                'External handoff recorded.',
                $this->intakeRefresh($id),
            ];
        }, '/guidance/intake/' . $id, 'guidance.intake.process');
    }

    /**
     * POST guidance/intake/bridge-clinic/(:num)
     */
    public function bridgeClinic(int $clinicReferralId)
    {
        return $this->mutateGuidance(function (array $actor) use ($clinicReferralId): array {
            $bridged = $this->intakeService->bridgeClinicReferral($clinicReferralId, $actor);
            $target  = '/guidance/intake/' . (int) $bridged['id'];

            return [
                $target,
                "Clinic referral bridged as {$bridged['referral_number']}.",
                $this->navigationRefresh($target, 'guidance.intake.queue'),
            ];
        }, '/guidance/intake', 'guidance.intake.process');
    }

    // -------------------------------------------------------------------------
    // Safety Triage & Crisis Escalation Endpoints
    // -------------------------------------------------------------------------

    /**
     * POST guidance/safety/assess
     * Records an immutable clinical safety assessment (requires qualified practitioner eligibility).
     */
    public function recordSafetyAssessment()
    {
        $intakeReferralId = (int) ($this->request->getPost('intake_referral_id') ?? 0);
        $caseId           = (int) ($this->request->getPost('case_id') ?? 0);
        $fallback         = $intakeReferralId > 0
            ? '/guidance/intake/' . $intakeReferralId
            : ($caseId > 0 ? '/guidance/cases/' . $caseId : '/guidance/intake');

        return $this->mutateGuidance(function (array $actor) use ($intakeReferralId, $caseId, $fallback): array {
            $personId = (int) ($this->request->getPost('person_id') ?? 0);
            if ($personId <= 0) {
                throw new InvalidArgumentException('Subject person_id is required.', 422);
            }

            $riskLevel = trim((string) ($this->request->getPost('risk_level') ?? ''));
            if (!in_array($riskLevel, GuidanceSafetyService::RISK_LEVELS, true)) {
                throw new InvalidArgumentException('Select a valid clinical risk level.', 422);
            }

            $selfHarm     = in_array((string) $this->request->getPost('self_harm_risk'), ['1', 'true', 'on', 'yes'], true);
            $harmToOthers = in_array((string) $this->request->getPost('harm_to_others_risk'), ['1', 'true', 'on', 'yes'], true);

            $rawIndicators = $this->request->getPost('indicators');
            if (is_string($rawIndicators)) {
                $indicators = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n|,/', $rawIndicators) ?: [])));
            } elseif (is_array($rawIndicators)) {
                $indicators = array_values(array_filter(array_map(static fn ($v): string => is_string($v) ? trim($v) : '', $rawIndicators)));
            } else {
                $indicators = [];
            }

            $immediateActions = trim((string) ($this->request->getPost('immediate_actions_taken') ?? ''));
            if ($immediateActions === '') {
                throw new InvalidArgumentException('Immediate clinical actions taken is required.', 422);
            }

            $safetyPlanRaw = trim((string) ($this->request->getPost('safety_plan') ?? ''));
            $safetyPlan    = $safetyPlanRaw !== '' ? $safetyPlanRaw : null;

            $this->safetyService->recordSafetyAssessment(
                $personId,
                $riskLevel,
                $selfHarm,
                $harmToOthers,
                $indicators,
                $immediateActions,
                $safetyPlan,
                $intakeReferralId > 0 ? $intakeReferralId : null,
                $caseId > 0 ? $caseId : null,
                $actor
            );

            return [
                $fallback,
                'Authoritative clinical safety assessment recorded.',
                $intakeReferralId > 0 ? $this->intakeRefresh($intakeReferralId, ['safety']) : null,
            ];
        }, $fallback, 'guidance.safety.triage');
    }

    /**
     * POST guidance/safety/escalate
     * Dispatches a crisis escalation event (enforces practitioner eligibility).
     */
    public function recordEscalation()
    {
        $intakeReferralId = (int) ($this->request->getPost('intake_referral_id') ?? 0);
        $caseId           = (int) ($this->request->getPost('case_id') ?? 0);
        $fallback         = $intakeReferralId > 0
            ? '/guidance/intake/' . $intakeReferralId
            : ($caseId > 0 ? '/guidance/cases/' . $caseId : '/guidance/intake');

        return $this->mutateGuidance(function (array $actor) use ($intakeReferralId, $fallback): array {
            $tenantId = (int) $actor['branch_id'];

            // Enforce practitioner eligibility
            $this->safetyService->assertProfessionalEligibility((int) $actor['id'], $tenantId);

            $assessmentId = (int) ($this->request->getPost('safety_assessment_id') ?? 0);
            if ($assessmentId <= 0) {
                throw new InvalidArgumentException('Select the linked clinical safety assessment.', 422);
            }

            $channel = trim((string) ($this->request->getPost('escalation_channel') ?? $this->request->getPost('channel') ?? ''));
            if (!in_array($channel, GuidanceSafetyService::ESCALATION_CHANNELS, true)) {
                throw new InvalidArgumentException('Select a valid crisis escalation channel.', 422);
            }

            $recipient = trim((string) ($this->request->getPost('recipient_agency_or_person') ?? $this->request->getPost('recipient') ?? ''));
            $summary   = trim((string) ($this->request->getPost('summary_notes') ?? $this->request->getPost('summary') ?? ''));
            if ($recipient === '' || $summary === '') {
                throw new InvalidArgumentException('Recipient and handover summary notes are required.', 422);
            }

            $this->safetyService->recordEscalation($assessmentId, $channel, $recipient, $summary, $actor);

            return [
                $fallback,
                'Crisis safety escalation logged and internal Guidance supervisors notified. Confirm any required external/offline SOP contact directly.',
                $intakeReferralId > 0 ? $this->intakeRefresh($intakeReferralId, ['safety']) : null,
            ];
        }, $fallback, 'guidance.safety.triage');
    }

    /**
     * POST guidance/safety/escalations/(:num)/ack
     * Acknowledges receipt of a logged safety escalation.
     */
    public function acknowledgeEscalation(int $id)
    {
        $intakeReferralId = (int) ($this->request->getPost('intake_referral_id') ?? 0);
        $caseId           = (int) ($this->request->getPost('case_id') ?? 0);
        $fallback         = $intakeReferralId > 0
            ? '/guidance/intake/' . $intakeReferralId
            : ($caseId > 0 ? '/guidance/cases/' . $caseId : '/guidance/intake');

        return $this->mutateGuidance(function (array $actor) use ($id, $intakeReferralId, $fallback): array {
            $tenantId = (int) $actor['branch_id'];
            $this->safetyService->assertProfessionalEligibility((int) $actor['id'], $tenantId);

            $acknowledgedBy = trim((string) ($this->request->getPost('acknowledged_by') ?? ($actor['name'] ?? '')));
            if ($acknowledgedBy === '') {
                throw new InvalidArgumentException('Acknowledging officer or respondent name is required.', 422);
            }

            $this->safetyService->acknowledgeEscalation($id, $acknowledgedBy, $actor);

            return [
                $fallback,
                'Safety escalation acknowledgement recorded.',
                $intakeReferralId > 0 ? $this->intakeRefresh($intakeReferralId, ['safety']) : null,
            ];
        }, $fallback, 'guidance.safety.triage');
    }

    // -------------------------------------------------------------------------
    // Shared Helpers
    // -------------------------------------------------------------------------

    private function employeePortalActor(): array
    {
        return $this->intakeService->authorizeEmployeeReferrer($this->portalActor());
    }

    private function postedMisId(): string
    {
        $misId = (string) ($this->request->getPost('mis_id') ?? '');
        if ($misId === '' && str_contains(strtolower($this->request->getHeaderLine('Content-Type')), 'application/json')) {
            $json = $this->request->getJSON(true);
            if (is_array($json)) {
                $misId = (string) ($json['mis_id'] ?? '');
            }
        }
        return $misId;
    }

    private function portalActor(): array
    {
        if ($this->portalActorResolver !== null) {
            $user = ($this->portalActorResolver)();
            if (!is_array($user)) {
                throw new RuntimeException(AuthenticatedUser::AUTHENTICATION_MESSAGE, 401);
            }
            return $user;
        }

        $user = (new AuthenticatedUser())->current();
        if ($user === null) {
            throw new RuntimeException(AuthenticatedUser::AUTHENTICATION_MESSAGE, 401);
        }

        return $user;
    }

    private function freshActor(?string $permission = null): array
    {
        if ($this->actorResolver !== null) {
            $actor = ($this->actorResolver)($permission);
            if (!is_array($actor)) {
                throw new RuntimeException(AuthenticatedUser::AUTHENTICATION_MESSAGE, 401);
            }
            return $actor;
        }

        try {
            return $this->accessPolicy->current($permission);
        } catch (RuntimeException $error) {
            if ((int) $error->getCode() === 401 || str_contains(strtolower($error->getMessage()), 'sign in')) {
                throw new RuntimeException(AuthenticatedUser::AUTHENTICATION_MESSAGE, 401, $error);
            }
            throw $error;
        }
    }

    private function requireConfirmation(): void
    {
        if ($this->request->getPost('confirmed') !== '1') {
            throw new InvalidArgumentException('Explicit confirmation is required.', 422);
        }
    }

    private function wantsJson(): bool
    {
        return $this->request->isAJAX()
            || strtolower($this->request->getHeaderLine('HX-Request')) === 'true'
            || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'application/json')
            || $this->request->is('json');
    }

    private function safeFailure(Throwable $error, string $operation, int $recordId = 0): array
    {
        $status = (int) $error->getCode();
        if (!in_array($status, [401, 403, 404, 409, 422], true)) {
            $status = 500;
            log_message('error', 'Guidance intake error: operation={operation} record_id={record_id} exception={exception_class} code={error_code}', [
                'operation'       => $operation,
                'record_id'       => $recordId,
                'exception_class' => get_class($error),
                'error_code'      => $error->getCode(),
            ]);
        }

        if ($status === 403 && $error instanceof DomainException && str_contains($error->getMessage(), 'Professional eligibility')) {
            return [403, 'Clinical safety triage requires an active qualified guidance practitioner profile.'];
        }
        if ($status === 403 && $error instanceof DomainException && str_contains($error->getMessage(), 'withdrawn prior to triage')) {
            return [403, 'Referrals can only be withdrawn before Guidance triage begins. Contact the Guidance Center to update or cancel a triaged referral.'];
        }
        if ($status === 403 && $error instanceof DomainException && str_contains($error->getMessage(), 'original referrer')) {
            return [403, 'Only the original referrer may update or submit this draft referral.'];
        }
        if ($error instanceof \App\Services\Guidance\UnacknowledgedEscalationException) {
            return [409, 'This intake referral cannot be closed or declined while a crisis safety escalation remains unacknowledged by a supervisor.'];
        }
        if ($status === 422 && ($error instanceof InvalidArgumentException || $error instanceof DomainException)) {
            $msg = trim($error->getMessage());
            return [422, $msg !== '' ? $msg : 'Please check the required fields and try again.'];
        }
        if ($status === 404 && in_array($operation, ['resolveSubject', 'resolveStudent'], true)) {
            $noun = $operation === 'resolveStudent' ? 'student' : 'person';
            return [404, "No matching {$noun} found for that exact MIS ID. Directory searches and wildcards are not permitted."];
        }

        return [$status, match ($status) {
            401 => AuthenticatedUser::AUTHENTICATION_MESSAGE,
            403 => 'You are not authorized to perform this action.',
            404 => 'The requested referral or safety record was not found.',
            409 => 'The record could not be updated in its current state. Refresh and try again.',
            422 => 'Please check the required fields and try again.',
            default => 'Unable to complete the intake request. Please try again later.',
        }];
    }

    private function renderReadFailure(Throwable $error, string $operation, int $recordId = 0)
    {
        [$status, $message] = $this->safeFailure($error, $operation, $recordId);
        if ($status === 401 && !$this->wantsJson()) {
            return AuthenticatedUser::denied($this->request, false, $message, '/auth/login');
        }
        if ($this->wantsJson()) {
            return $this->response->setStatusCode($status)
                ->setHeader('Cache-Control', 'private, no-store')
                ->setJSON(['success' => false, 'message' => $message]);
        }

        return $this->response->setStatusCode($status)
            ->setHeader('Cache-Control', 'private, no-store')
            ->setContentType('text/html')
            ->setBody('<div class="alert alert-danger m-3">' . esc($message) . '</div>');
    }

    private function mutateGuidance(callable $operation, string $fallback, string $permission)
    {
        return $this->mutateWithActor(fn (): array => $this->freshActor($permission), $operation, $fallback);
    }

    private function mutateWithActor(callable $actorProvider, callable $operation, string $fallback)
    {
        try {
            [$url, $message, $refresh] = array_pad($operation($actorProvider()), 3, null);
        } catch (Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'mutation');
            if ($this->wantsJson()) {
                return $this->response->setStatusCode($status)
                    ->setHeader('Cache-Control', 'no-store')
                    ->setJSON([
                        'success' => false,
                        'message' => $message,
                        'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
                    ]);
            }
            if ($status === 401) {
                return AuthenticatedUser::denied($this->request, false, $message, '/auth/login');
            }
            return ($status === 422 ? redirect()->back() : redirect()->to($fallback))->with('error', $message);
        }

        $url = site_url($url);
        if ($this->wantsJson()) {
            if ($this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') {
                session()->setFlashdata('success', $message);
            }
            $payload = [
                'success'  => true,
                'message'  => $message,
                'redirect' => $url,
                'csrf'     => ['name' => csrf_token(), 'hash' => csrf_hash()],
            ];
            if ($refresh !== null) {
                $payload['refresh'] = $refresh;
            }
            return $this->response->setStatusCode(200)
                ->setHeader('Cache-Control', 'no-store')
                ->setJSON($payload);
        }

        return redirect()->to($url)->with('success', $message);
    }

    /** @param list<string> $regions */
    private function intakeRefresh(
        int $referralId,
        array $regions = ['header', 'payload', 'receive-action', 'triage-form', 'workflow-forms', 'chronology']
    ): ?array {
        return $this->refreshRegionsOrNavigate(
            'guidance.intake.' . $referralId,
            $regions,
            site_url('/guidance/intake/' . $referralId),
            site_url('/guidance/intake/' . $referralId)
        );
    }

    /** @param list<string> $regions */
    private function portalReferralsRefresh(array $regions = ['referral-form', 'referral-list']): ?array
    {
        $target = site_url('/portal/referrals/create');

        return $this->refreshRegionsOrNavigate('portal.referrals', $regions, $target, $target);
    }

    private function workspaceRefresh(string $url, string $rolloutOwner): ?array
    {
        $target = site_url($url);

        return $this->refreshRegionsOrNavigate($rolloutOwner, ['workspace'], $target, $target);
    }

    private function navigationRefresh(string $url, string $rolloutOwner): ?array
    {
        if (!config(\Config\RefreshRegions::class)->enables($rolloutOwner)) {
            return null;
        }

        return $this->refreshNavigation(site_url($url));
    }
}
