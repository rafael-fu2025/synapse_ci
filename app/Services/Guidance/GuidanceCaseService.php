<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Models\CounsellingCaseModel;
use App\Models\CounsellingNoteModel;
use App\Models\CounsellingSessionModel;
use App\Models\EmployeeProfileModel;
use App\Models\GuidanceFollowupModel;
use App\Models\PersonModel;
use App\Models\StudentProfileModel;
use App\Services\Access\InternRecordGuard;
use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use App\Services\Database\SchemaCapabilities;
use App\Services\Scheduling\QueueService;
use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class GuidanceCaseService
{
    public const SESSION_TYPES = ['intake', 'regular', 'crisis', 'follow_up', 'termination'];
    private CounsellingCaseModel $caseModel;
    private CounsellingSessionModel $sessionModel;
    private CounsellingNoteModel $noteModel;
    private GuidanceFollowupModel $followupModel;
    private PersonModel $personModel;
    private StudentProfileModel $studentModel;
    private EncryptionService $encryptionService;
    private QueueService $queueService;
    private GuidanceAccessPolicy $accessPolicy;
    private BaseConnection $db;

    public function __construct(
        ?CounsellingCaseModel $caseModel = null,
        ?CounsellingSessionModel $sessionModel = null,
        ?CounsellingNoteModel $noteModel = null,
        ?GuidanceFollowupModel $followupModel = null,
        ?PersonModel $personModel = null,
        ?StudentProfileModel $studentModel = null,
        ?EncryptionService $encryptionService = null,
        ?QueueService $queueService = null,
        ?BaseConnection $db = null,
        ?GuidanceAccessPolicy $accessPolicy = null
    ) {
        $models = array_filter([$caseModel, $sessionModel, $noteModel, $followupModel, $personModel, $studentModel]);
        $this->db = $db ?? ($models !== [] ? reset($models)->db : \Config\Database::connect());
        foreach ($models as $model) {
            if ($model->db !== $this->db) {
                throw new InvalidArgumentException('Guidance models must share their transaction connection.');
            }
        }
        $this->caseModel = $caseModel ?? new CounsellingCaseModel($this->db);
        $this->sessionModel = $sessionModel ?? new CounsellingSessionModel($this->db);
        $this->noteModel = $noteModel ?? new CounsellingNoteModel($this->db);
        $this->followupModel = $followupModel ?? new GuidanceFollowupModel($this->db);
        $this->personModel = $personModel ?? new PersonModel($this->db);
        $this->studentModel = $studentModel ?? new StudentProfileModel($this->db);
        $this->encryptionService = $encryptionService ?? new EncryptionService();
        $this->queueService = $queueService ?? new QueueService(null, null, $this->db);
        $this->accessPolicy = $accessPolicy ?? new GuidanceAccessPolicy(db: $this->db);
    }

    /** Refresh the current transport identity without trusting cached grants. */
    public function currentActor(?string $permission = null): array
    {
        return $this->accessPolicy->current($permission);
    }

    /** Require mutation authority before selecting or locking a target record. */
    private function mutationActor(?array $actor, string $permission, ?int $expectedActorId = null): array
    {
        return $this->accessPolicy->resolve($actor, $permission, $expectedActorId, true);
    }

    public function createCase(
        int $personId,
        int $counsellorUserId,
        string $title,
        string $category = 'personal',
        ?string $summaryNotes = null,
        ?array $actor = null
    ): array {
        return $this->transaction(function () use ($personId, $counsellorUserId, $title, $category, $summaryNotes, $actor): array {
            $authority = $this->writeActor($actor, $counsellorUserId, 'guidance.cases.create', true);
            $counsellorUserId = (int) $authority['id'];
            $this->person($personId);
            if (trim($title) === '' || mb_strlen($title) > 255
                || !in_array($category, ['academic', 'personal', 'career', 'crisis', 'behavioral', 'family'], true)) {
                throw new InvalidArgumentException('Provide a valid case title and category.', 422);
            }
            $id = $this->caseModel->insert([
                'branch_id' => CurrentBranch::id(), 'person_id' => $personId,
                'counsellor_user_id' => $counsellorUserId, 'case_number' => $this->caseModel->nextCaseNumber(),
                'title' => trim($title), 'category' => $category, 'status' => 'open',
                'opened_at' => date('Y-m-d H:i:s'), 'summary_notes' => $summaryNotes ? trim($summaryNotes) : null,
            ]);
            $this->must($id !== false);
            // Return only the case just created, without requiring a separate read grant.
            return $this->caseDetails($this->caseRow((int) $id));
        });
    }

    public function openSession(
        int $caseId,
        int $counsellorUserId,
        string $sessionType = 'regular',
        ?int $queueEntryId = null,
        ?int $appointmentId = null,
        ?array $actor = null
    ): array {
        return $this->transaction(function () use ($caseId, $counsellorUserId, $sessionType, $queueEntryId, $appointmentId, $actor): array {
            if (!in_array($sessionType, self::SESSION_TYPES, true)) {
                throw new InvalidArgumentException('Invalid counseling session type.', 422);
            }
            $authority = $this->mutationActor($actor, 'guidance.cases.create', $counsellorUserId);
            $case = $this->caseRow($caseId, true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.create', $counsellorUserId, true);
            $counsellorUserId = (int) $authority['id'];
            $ticket = $queueEntryId === null ? null : $this->lockTicket($queueEntryId);
            if ($case['status'] === 'closed') {
                throw new RuntimeException('Closed cases cannot open new sessions.', 409);
            }
            if ($ticket === null && $this->current('patient_charts', "case_id = ? AND status = 'in_progress' AND deleted_at IS NULL", [$caseId]) !== null) {
                throw new RuntimeException('Close the active counseling session before starting a new one.', 409);
            }
            $this->person((int) $case['person_id']);
            if ($ticket !== null) {
                if ((int) $ticket['person_id'] !== (int) $case['person_id']
                    || ($appointmentId !== null && (int) ($ticket['appointment_id'] ?? 0) !== $appointmentId)) {
                    throw new InvalidArgumentException('Queue ticket does not match this case or appointment.', 422);
                }
                $appointmentId = !empty($ticket['appointment_id']) ? (int) $ticket['appointment_id'] : null;
                $existing = $this->current('patient_charts', 'queue_entry_id = ?', [$queueEntryId]);
                if ($existing !== null) {
                    if ((int) $existing['case_id'] !== $caseId || $existing['deleted_at'] !== null
                        || $existing['status'] !== 'in_progress') {
                        throw new RuntimeException('Queue ticket already has a different or closed session.', 409);
                    }
                    $this->queueService->startConsultation($queueEntryId, 'guidance');
                    return $existing;
                }
                $this->queueService->startConsultation($queueEntryId, 'guidance');
            }
            $appointmentRow = null;
            if ($appointmentId !== null) {
                $appointmentRow = $this->appointment($appointmentId, (int) $case['person_id']);
            }
            // Include deleted history and use a current read, not COUNT or a stale snapshot.
            $table = $this->table('patient_charts');
            $last = $this->db->query("SELECT session_number FROM {$table}
                WHERE branch_id = ? AND case_id = ? ORDER BY session_number DESC LIMIT 1 FOR UPDATE",
                [CurrentBranch::id(), $caseId])->getRowArray();
            $number = (int) ($last['session_number'] ?? 0) + 1;
            if ($number > 4294967295) {
                throw new RuntimeException('Session numbering is exhausted.', 409);
            }
            $id = $this->sessionModel->insert([
                'branch_id' => CurrentBranch::id(), 'case_id' => $caseId,
                'appointment_id' => $appointmentId, 'queue_entry_id' => $queueEntryId,
                'session_number' => $number, 'session_type' => $sessionType,
                'counsellor_user_id' => $counsellorUserId, 'status' => 'in_progress',
                'started_at' => date('Y-m-d H:i:s'),
            ]);
            $this->must($id !== false);
            $this->must($this->caseModel->scoped()->update($caseId, ['status' => 'active']));
            if ($appointmentRow !== null
                && $this->isCoveringOtherScheduledStaff($appointmentRow, $authority)
                && SchemaCapabilities::tableExists($this->db, 'audit_logs')) {
                $this->audit('session', (int) $id, 'covered_appointment', $authority);
            }
            return $this->getSession((int) $id);
        });
    }

    /** Read-only picker boundary; intake revalidates the ticket under locks. */
    public function getTicketForSessionSelection(int $queueEntryId, ?array $actor = null): array
    {
        $authority = $this->accessPolicy->resolve($actor, 'guidance.cases.create');
        $ticket = $this->db->table('queue_entries')->where('branch_id', $authority['branch_id'])
            ->where('unit', 'guidance')->where('id', $queueEntryId)->get()->getRowArray();
        if ($ticket === null) {
            throw new InvalidArgumentException('Guidance queue ticket not found.', 404);
        }
        $this->person((int) $ticket['person_id']);
        InternRecordGuard::assertNotSelf(
            $authority,
            (int) $ticket['person_id'],
            'Student interns cannot access their own guidance records on staff workstations.'
        );
        if ($ticket['queue_date'] !== \App\Services\Scheduling\SchedulingClock::today()
            || !in_array($ticket['status'], ['called', 'in_consultation'], true)) {
            throw new RuntimeException('Only called or active tickets today may open a session.', 409);
        }
        // Only gate on case-read policy when this specific ticket already has an active session,
        // so another counselor cannot inspect or resume an already-started session owned by
        // someone else. Fresh tickets may be covered by any authorized counselor under their own
        // isolated case without exposing another counselor's open case for the same student.
        $existingSessionBuilder = $this->db->table('patient_charts')
            ->select('case_id')
            ->where('branch_id', $authority['branch_id'])
            ->where('queue_entry_id', $queueEntryId)
            ->where('deleted_at', null);
        if (SchemaCapabilities::fieldExists($this->db, 'chart_type', 'patient_charts')) {
            $existingSessionBuilder->where('chart_type', 'counselling_session');
        }
        $existingSession = $existingSessionBuilder->orderBy('id', 'DESC')->get(1)->getRowArray();
        if ($existingSession !== null && !empty($existingSession['case_id'])) {
            $sessionCase = $this->db->table('counselling_cases')
                ->where('branch_id', $authority['branch_id'])
                ->where('id', (int) $existingSession['case_id'])
                ->where('deleted_at', null)
                ->get()
                ->getRowArray();
            if ($sessionCase !== null) {
                $this->accessPolicy->readCase($sessionCase, $authority);
            }
        }
        return $ticket;
    }

    /** Atomically find/create an owned case and start/resume this guidance ticket. */
    public function openSessionForTicket(
        int $queueEntryId,
        int $counsellorUserId,
        string $sessionType = 'regular',
        ?array $actor = null
    ): array {
        if (!in_array($sessionType, self::SESSION_TYPES, true)) {
            throw new InvalidArgumentException('Invalid counseling session type.', 422);
        }
        return $this->transaction(function () use ($queueEntryId, $counsellorUserId, $sessionType, $actor): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.create', $counsellorUserId);
            $counsellorUserId = (int) $authority['id'];
            $ticket = $this->lockTicket($queueEntryId);
            InternRecordGuard::assertNotSelf(
                $authority,
                (int) $ticket['person_id'],
                'Student interns cannot access their own guidance records on staff workstations.'
            );
            // WebAccessFilter already rejects a stale ticket for `guidance/cases/start-for-ticket/{id}`;
            // repeating it here keeps the rule in the domain layer so it does not depend on a path
            // regex. lockTicket() itself must stay date-agnostic because closeSession() legitimately
            // locks a ticket from an earlier day.
            if ($ticket['queue_date'] !== \App\Services\Scheduling\SchedulingClock::today()) {
                throw new RuntimeException('The queue ticket is not active today.', 409);
            }
            if (!in_array($ticket['status'], ['called', 'in_consultation'], true)) {
                throw new RuntimeException('Only called or active queue tickets may open a session.', 409);
            }
            // The tenant mutex serializes guidance writers, so this read is stable without
            // taking a session lock before the case lock (openSession locks case then session).
            $sessions = $this->table('patient_charts');
            $existing = $this->db->query("SELECT * FROM {$sessions} WHERE branch_id = ? AND queue_entry_id = ?",
                [CurrentBranch::id(), $queueEntryId])->getRowArray();
            if ($existing !== null) {
                $case = $this->caseRow((int) $existing['case_id'], true);
                $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.create', $counsellorUserId, true);
                return $this->openSession((int) $case['id'], $counsellorUserId, $sessionType, $queueEntryId,
                    actor: $authority);
            }
            $cases = $this->table('counselling_cases');
            $case = $this->db->query("SELECT * FROM {$cases} WHERE branch_id = ? AND person_id = ?
                AND counsellor_user_id = ? AND deleted_at IS NULL
                AND status IN ('open', 'active', 'monitoring') ORDER BY id DESC LIMIT 1 FOR UPDATE",
                [CurrentBranch::id(), $ticket['person_id'], $counsellorUserId])->getRowArray();
            if ($case === null) {
                $case = $this->createCase((int) $ticket['person_id'], $counsellorUserId,
                    'Intake Guidance Session ' . date('Y-m-d'), 'personal', actor: $authority)['case'];
            }
            return $this->openSession((int) $case['id'], $counsellorUserId, $sessionType, $queueEntryId,
                actor: $authority);
        });
    }

    public function saveDraftNotes(
        int $sessionId,
        string $plaintext,
        int $userId,
        ?array $actor = null
    ): array {
        return $this->transaction(function () use ($sessionId, $plaintext, $userId, $actor): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.write', $userId);
            $candidate = $this->sessionRow($sessionId);
            $case = $this->caseRow((int) $candidate['case_id'], true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.write', $userId, true);
            $session = $this->lockedSession($sessionId, $candidate);
            $this->assertSessionOpenForNotes($session);
            $userId = (int) $authority['id'];
            $payload = $this->notePayload($sessionId, $plaintext, $userId) + ['version' => 0, 'is_draft' => 1];
            $draft = $this->current('counselling_notes', 'session_id = ? AND is_draft = 1', [$sessionId]);
            if ($draft !== null) {
                $id = (int) $draft['id'];
                $this->must($this->noteModel->scoped()->where('session_id', $sessionId)->where('is_draft', 1)->update($id, $payload));
            } else {
                $id = $this->noteModel->insert($payload);
                $this->must($id !== false);
            }
            return $this->noteModel->scoped()->find($id);
        });
    }

    public function finalizeSessionNotes(
        int $sessionId,
        string $plaintext,
        int $userId,
        ?array $actor = null
    ): array {
        return $this->transaction(function () use ($sessionId, $plaintext, $userId, $actor): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.write', $userId);
            $candidate = $this->sessionRow($sessionId);
            $case = $this->caseRow((int) $candidate['case_id'], true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.write', $userId, true);
            $counsellorId = (int) ($case['counsellor_user_id'] ?? 0);
            $actorUserId = (int) ($authority['id'] ?? 0);
            if ($counsellorId > 0) {
                $pTable = $this->table('unit_staff');
                // Check ANY profile record (including deactivated/expired) so an inactive or expired
                // credential cannot silently bypass practitioner finalization eligibility checks.
                $lookupIds = array_values(array_unique(array_filter([$counsellorId, $actorUserId], static fn (int $v): bool => $v > 0)));
                $placeholders = implode(',', array_fill(0, count($lookupIds), '?'));
                $hasProfile = $this->db->query(
                    "SELECT id FROM {$pTable} WHERE branch_id = ? AND user_id IN ({$placeholders}) LIMIT 1",
                    array_merge([CurrentBranch::id()], $lookupIds)
                )->getRowArray();
                if ($hasProfile !== null) {
                    $this->accessPolicy->assertCanFinalizeNote($authority, $counsellorId, CurrentBranch::id());
                }
            }
            $session = $this->lockedSession($sessionId, $candidate);
            $this->assertSessionOpenForNotes($session);
            $userId = (int) $authority['id'];
            $table = $this->table('counselling_notes');
            $latest = $this->db->query("SELECT * FROM {$table} WHERE branch_id = ? AND session_id = ? AND is_draft = 0
                ORDER BY version DESC, id DESC LIMIT 1 FOR UPDATE", [CurrentBranch::id(), $sessionId])->getRowArray();
            $version = (int) ($latest['version'] ?? 0) + 1;
            if ($version > 4294967295) {
                throw new RuntimeException('Note version numbering is exhausted.', 409);
            }
            $id = $this->noteModel->insert($this->notePayload($sessionId, $plaintext, $userId) + [
                'version' => $version, 'is_draft' => 0, 'supersedes_note_id' => $latest['id'] ?? null,
            ]);
            $this->must($id !== false);
            $this->must($this->db->table('counselling_notes')->where('branch_id', CurrentBranch::id())
                ->where('session_id', $sessionId)->where('is_draft', 1)->delete());
            return $this->noteModel->scoped()->find($id);
        });
    }

    /** Refresh read authority before ciphertext retrieval, including when no note exists. */
    public function getDecryptedSessionNote(int $sessionId): ?array
    {
        $session = $this->getSession($sessionId);
        [, $actor] = $this->authorizedCase((int) $session['case_id'], 'guidance.cases.read');
        $note = $this->noteModel->getDraftNote($sessionId) ?? $this->noteModel->getLatestFinalNote($sessionId);
        if ($note === null) {
            return null;
        }
        $noteAad = EncryptionService::contextAad(CurrentBranch::id(), 'counselling_notes', 'notes', $sessionId);
        $plaintext = $this->encryptionService->decryptWithLegacyFallback($note['notes_cipher'], $note['notes_nonce'], $note['notes_tag'], (int) $note['notes_key_version'], $noteAad);
        // Never release plaintext unless the same-connection audit append succeeds.
        $this->audit('session', $sessionId, 'note_read', $actor);
        return [
            'text' => $plaintext,
            'version' => (int) $note['version'], 'is_draft' => (bool) $note['is_draft'],
            'created_at' => $note['created_at'], 'author_id' => (int) $note['created_by_user_id'],
        ];
    }

    public function getSession(int $sessionId): array
    {
        $session = $this->sessionModel->scoped()->find($sessionId);
        if ($session === null) {
            throw new InvalidArgumentException('Counseling session not found.', 404);
        }
        $this->caseRow((int) $session['case_id']);
        return $session;
    }

    public function closeSession(int $sessionId, ?array $actor = null, ?string $evaluationType = null): array
    {
        $dispatchMeta = null;
        $closed = $this->transaction(function () use ($sessionId, $actor, &$dispatchMeta): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.write');
            $candidate = $this->sessionRow($sessionId);
            $case = $this->caseRow((int) $candidate['case_id'], true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.write', null, true);
            $ticket = !empty($candidate['queue_entry_id']) ? $this->lockTicket((int) $candidate['queue_entry_id']) : null;
            $session = $this->lockedSession($sessionId, $candidate);
            if (($session['queue_entry_id'] ?? null) != ($candidate['queue_entry_id'] ?? null)) {
                throw new RuntimeException('Session changed. Reload before closing.', 409);
            }
            if ($session['status'] === 'completed') {
                return $session;
            }
            if ($session['status'] !== 'in_progress') {
                throw new RuntimeException('Only an active session may be closed.', 409);
            }
            if ($ticket !== null) {
                if ((int) $ticket['person_id'] !== (int) $case['person_id']
                    || (int) ($ticket['appointment_id'] ?? 0) !== (int) ($session['appointment_id'] ?? 0)) {
                    throw new RuntimeException('Session queue linkage is inconsistent.', 409);
                }
                $this->queueService->completeConsultation((int) $ticket['id'], 'guidance', false);
            }
            $this->must($this->sessionModel->scoped()->update($sessionId, ['status' => 'completed', 'ended_at' => date('Y-m-d H:i:s')]));
            $result = $this->getSession($sessionId);
            $dispatchMeta = [
                'session'  => $result,
                'case'     => $case,
                'actor_id' => (int) ($authority['id'] ?? 0),
            ];
            return $result;
        });

        if ($dispatchMeta !== null) {
            try {
                (new GuidanceEvaluationDispatchService($this->db))->onGuidanceSessionCompleted(
                    $dispatchMeta['session'],
                    $dispatchMeta['case'],
                    $dispatchMeta['actor_id'],
                    $evaluationType
                );
            } catch (\Throwable $error) {
                // Never fail session closure if evaluation invitation or SMTP fails. The closure is
                // already committed, but a silently dropped follow-up invitation is a real clinical
                // workflow loss and must stay visible (CWE-390).
                \App\Services\Logging\SafeExceptionLogger::log($error, 'guidance.case.evaluation_dispatch', [
                    'actor_id' => $dispatchMeta['actor_id'] ?? 0,
                ]);
            }
        }

        \App\Services\DashboardCache::forgetGuidance();

        return $closed;
    }

    public function closeCase(
        int $caseId,
        ?string $summaryNotes = null,
        bool $confirmed = false,
        ?string $closureDisposition = null,
        ?array $actor = null
    ): array {
        if (!$confirmed) {
            throw new InvalidArgumentException('Explicit case closure confirmation is required.', 422);
        }
        return $this->transaction(function () use ($caseId, $closureDisposition, $actor): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.write');
            $case = $this->caseRow($caseId, true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.write', null, true);
            $this->assertNoActiveSessions($caseId);
            if ((new GuidanceSafetyService(db: $this->db))->hasUnacknowledgedEscalationsForCase($caseId, CurrentBranch::id())) {
                throw new UnacknowledgedEscalationException(
                    'Cannot close counseling case while a crisis safety escalation remains unacknowledged by a supervisor.',
                    409
                );
            }
            if ($case['status'] !== 'closed') {
                // summaryNotes remains a compatible legacy argument, never an intake overwrite.
                $changes = ['status' => 'closed', 'closed_at' => date('Y-m-d H:i:s'), 'closed_by' => (int) $authority['id']]
                    + $this->outcomePayload('closure_disposition', $closureDisposition);
                $this->must($this->caseModel->scoped()->update($caseId, $changes));
                $this->audit('case', $caseId, 'closed', $authority);
            }
            return $this->caseDetails($this->caseRow($caseId));
        });
    }

    public function monitorCase(int $caseId, ?array $actor = null): array
    {
        return $this->transaction(function () use ($caseId, $actor): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.write');
            $case = $this->caseRow($caseId, true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.write', null, true);
            if (!in_array($case['status'], ['open', 'active'], true)) {
                throw new RuntimeException('Only open or active cases may enter monitoring.', 409);
            }
            $this->assertNoActiveSessions($caseId);
            $this->must($this->caseModel->scoped()->update($caseId, ['status' => 'monitoring']));
            $this->audit('case', $caseId, 'monitoring', $authority);
            return $this->caseDetails($this->caseRow($caseId));
        });
    }

    private function assertNoActiveSessions(int $caseId): void
    {
        // The tenant and case locks serialize this check with openSession().
        if ($this->current('patient_charts', "case_id = ? AND status = 'in_progress' AND deleted_at IS NULL", [$caseId]) !== null) {
            throw new RuntimeException('Close all in-progress sessions before changing case status.', 409);
        }
    }

    /** Refresh authority before retrieving any historical ciphertext. */
    public function getDecryptedSessionNoteHistory(int $sessionId, bool $auditRead = true): array
    {
        $session = $this->getSession($sessionId);
        [, $actor] = $this->authorizedCase((int) $session['case_id'], 'guidance.cases.read');
        $history = [];
        $noteAad = EncryptionService::contextAad(CurrentBranch::id(), 'counselling_notes', 'notes', $sessionId);
        foreach ($this->noteModel->getVersionHistory($sessionId) as $note) {
            $history[] = [
                'id' => (int) $note['id'],
                'version' => (int) $note['version'], 'is_draft' => false,
                'created_at' => $note['created_at'], 'author_name' => $note['author_name'],
                'text' => $this->encryptionService->decryptWithLegacyFallback($note['notes_cipher'], $note['notes_nonce'], $note['notes_tag'], (int) $note['notes_key_version'], $noteAad),
            ];
        }
        // Fail closed if the metadata-only audit append cannot be persisted.
        if ($auditRead) {
            $this->audit('session', $sessionId, 'note_history_read', $actor);
        }
        return $history;
    }

    /** Append a superseding encrypted note version for the latest finalized entry while open. */
    public function updateSessionNote(
        int $sessionId,
        int $noteId,
        string $plaintext,
        int $userId,
        ?array $actor = null
    ): array {
        return $this->transaction(function () use ($sessionId, $noteId, $plaintext, $userId, $actor): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.write', $userId);
            $candidate = $this->sessionRow($sessionId);
            $case = $this->caseRow((int) $candidate['case_id'], true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.write', $userId, true);
            $session = $this->lockedSession($sessionId, $candidate);
            $this->assertSessionOpenForNotes($session);

            $existing = $this->current('counselling_notes', 'id = ? AND session_id = ? AND is_draft = 0', [$noteId, $sessionId]);
            if ($existing === null) {
                throw new InvalidArgumentException('Session note not found.', 404);
            }

            $latest = $this->db->query(
                'SELECT * FROM ' . $this->table('counselling_notes') . ' WHERE branch_id = ? AND session_id = ? AND is_draft = 0 ORDER BY version DESC, id DESC LIMIT 1 FOR UPDATE',
                [CurrentBranch::id(), $sessionId]
            )->getRowArray();
            if ($latest === null || (int) $existing['id'] !== (int) $latest['id']) {
                throw new RuntimeException('Only the latest finalized note version can be superseded.', 409);
            }

            $nextVersion = (int) $latest['version'] + 1;
            if ($nextVersion > 4294967295) {
                throw new RuntimeException('Note version numbering is exhausted.', 409);
            }

            $newId = $this->noteModel->insert($this->notePayload($sessionId, $plaintext, (int) $authority['id']) + [
                'version'            => $nextVersion,
                'is_draft'           => 0,
                'supersedes_note_id' => (int) $existing['id'],
            ]);
            $this->must($newId !== false);
            $this->audit('session', $sessionId, 'note_superseded', $authority);

            return $this->noteModel->scoped()->find((int) $newId) ?? [];
        });
    }

    /** Remove only an unfinalized draft note; finalized counseling notes are immutable (409). */
    public function deleteSessionNote(
        int $sessionId,
        int $noteId,
        int $userId,
        ?array $actor = null
    ): void {
        $this->transaction(function () use ($sessionId, $noteId, $userId, $actor): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.write', $userId);
            $candidate = $this->sessionRow($sessionId);
            $case = $this->caseRow((int) $candidate['case_id'], true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.write', $userId, true);
            $session = $this->lockedSession($sessionId, $candidate);
            $this->assertSessionOpenForNotes($session);

            $existing = $this->current('counselling_notes', 'id = ? AND session_id = ?', [$noteId, $sessionId]);
            if ($existing === null) {
                throw new InvalidArgumentException('Session note not found.', 404);
            }
            if ((int) ($existing['is_draft'] ?? 0) === 0) {
                throw new RuntimeException('Finalized counseling notes are immutable and cannot be deleted.', 409);
            }

            $this->must($this->db->table('counselling_notes')
                ->where('branch_id', CurrentBranch::id())
                ->where('session_id', $sessionId)
                ->where('id', $noteId)
                ->where('is_draft', 1)
                ->delete());
            $this->audit('session', $sessionId, 'note_draft_deleted', $authority);

            return [];
        });
    }

    /**
     * Decrypt outcome text only after fresh case authorization.
     *
     * Kept out of caseDetails() so ordinary packages and portal/referral surfaces
     * never carry confidential completion or closure plaintext.
     *
     * @return array{closure_disposition: ?string, completion_notes: array<int, string>}
     */
    public function getDecryptedCaseOutcomes(int $caseId): array
    {
        [$case, $actor] = $this->authorizedCase($caseId, 'guidance.cases.read');
        $closure = $this->decryptOutcome($case, 'closure_disposition');
        $notes = [];
        foreach ($this->followupModel->getForCase($caseId) as $followup) {
            $text = $this->decryptOutcome($followup, 'completion_notes');
            if ($text !== null) {
                $notes[(int) $followup['id']] = $text;
            }
        }
        // Fail closed if confidential plaintext is released without its read audit.
        if ($closure !== null || $notes !== []) {
            $this->audit('case', $caseId, 'outcomes_read', $actor);
        }
        return ['closure_disposition' => $closure, 'completion_notes' => $notes];
    }

    /** Decrypt one nullable outcome payload; partial or malformed fields are a hard error. */
    private function decryptOutcome(array $row, string $prefix): ?string
    {
        $cipher = $row[$prefix . '_cipher'] ?? null;
        $nonce = $row[$prefix . '_nonce'] ?? null;
        $tag = $row[$prefix . '_tag'] ?? null;
        $version = $row[$prefix . '_key_version'] ?? null;
        $values = [$cipher, $nonce, $tag, $version];
        if ($values === [null, null, null, null]) {
            return null;
        }
        if (in_array(null, $values, true) || !is_numeric($version) || (int) $version < 1) {
            throw new RuntimeException('Guidance outcome ciphertext is incomplete.', 503);
        }
        $aad = EncryptionService::contextAad((int) ($row['branch_id'] ?? CurrentBranch::id()), 'counselling_outcomes', $prefix);
        return $this->encryptionService->decryptWithLegacyFallback((string) $cipher, (string) $nonce, (string) $tag, (int) $version, $aad);
    }

    /** Build nullable encrypted outcome columns; null notes leave legacy behavior unchanged. */
    private function outcomePayload(string $prefix, ?string $plaintext): array
    {
        if ($plaintext === null) {
            return [];
        }
        $plaintext = trim($plaintext);
        if ($plaintext === '' || mb_strlen($plaintext) > 2000) {
            throw new InvalidArgumentException('Outcome notes must be between 1 and 2000 characters.', 422);
        }
        $aad = EncryptionService::contextAad(CurrentBranch::id(), 'counselling_outcomes', $prefix);
        $encrypted = $this->encryptionService->encrypt($plaintext, null, $aad);
        return [
            $prefix . '_cipher' => $encrypted['cipher'],
            $prefix . '_nonce' => $encrypted['nonce'],
            $prefix . '_tag' => $encrypted['tag'],
            $prefix . '_key_version' => $encrypted['key_version'],
        ];
    }

    private function authorizedCase(
        int $caseId,
        string $permission,
        bool $lock = false,
        ?array $identity = null,
        bool $write = false,
        ?int $expectedActorId = null
    ): array {
        $case = $this->caseRow($caseId, $lock);
        $this->person((int) $case['person_id']);
        $actor = $write
            ? $this->accessPolicy->writeCase($identity, $case, $permission, $expectedActorId, $lock)
            : $this->accessPolicy->readCase($case, $identity, $permission, $lock);
        return [$case, $actor];
    }

    /**
     * Ownership/tenant check for controller mutation boundaries.
     *
     * Applies the same access rule as a case read without appending the public
     * oversight-read audit event; mutation helpers must never create read events.
     */
    public function assertCaseReadable(int $caseId, ?array $actor = null): void
    {
        $this->assertCaseAccess($caseId, $actor);
    }

    private function assertCaseAccess(int $caseId, ?array $actor = null, bool $lock = false): array
    {
        return $this->authorizedCase($caseId, 'guidance.cases.read', $lock, $actor);
    }

    private function audit(string $entity, int $id, string $action, array $actor): void
    {
        (new \App\Services\Audit\AuditService(null, $this->db))->log(
            'guidance.' . $entity . '.' . $action, match ($entity) {
                            'case' => 'counselling_cases', 'session' => 'patient_charts', 'followup' => 'guidance_followups',
                        },
            (string) $id, $action, [], (int) $actor['id'], $actor['role']
        );
    }

    public function addFollowup(
        int $caseId,
        ?int $sessionId,
        string $dueDate,
        string $actionPlan,
        ?array $actor = null
    ): array {
        return $this->transaction(function () use ($caseId, $sessionId, $dueDate, $actionPlan, $actor): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.write');
            $case = $this->caseRow($caseId, true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.write', null, true);
            if ($sessionId !== null && (int) $this->getSession($sessionId)['case_id'] !== $caseId) {
                throw new InvalidArgumentException('Follow-up session does not belong to this case.', 422);
            }
            $parsed = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $dueDate)
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $dueDate || trim($actionPlan) === '') {
                throw new InvalidArgumentException('Provide a valid due date and action plan.', 422);
            }
            if (! \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'guidance_followups')
                && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'entry_type', 'patient_charts')) {
                $id = $this->sessionModel->insert([
                    'branch_id' => CurrentBranch::id(), 'case_id' => $caseId,
                    'entry_type' => 'followup', 'parent_session_id' => $sessionId,
                    'session_type' => 'follow_up', 'due_date' => $dueDate,
                    'action_plan' => trim($actionPlan), 'status' => 'pending',
                ]);
                $this->must($id !== false);
                $row = $this->sessionModel->scoped()->find($id);
                if (is_array($row)) {
                    $row['session_id'] = $row['parent_session_id'] ?? null;
                }
                return $row;
            }
            $id = $this->followupModel->insert([
                'branch_id' => CurrentBranch::id(), 'case_id' => $caseId, 'session_id' => $sessionId,
                'due_date' => $dueDate, 'action_plan' => trim($actionPlan), 'status' => 'pending',
            ]);
            $this->must($id !== false);
            return $this->followupModel->scoped()->find($id);
        });
    }

    public function completeFollowup(
        int $followupId,
        ?string $completionNotes = null,
        ?array $actor = null
    ): array {
        return $this->transitionFollowup($followupId, 'completed', $completionNotes, $actor);
    }

    public function missFollowup(int $followupId, ?array $actor = null): array
    {
        return $this->transitionFollowup($followupId, 'missed', actor: $actor);
    }

    private function transitionFollowup(
        int $followupId,
        string $status,
        ?string $completionNotes = null,
        ?array $actor = null
    ): array {
        return $this->transaction(function () use ($followupId, $status, $completionNotes, $actor): array {
            $authority = $this->mutationActor($actor, 'guidance.cases.write');
            // Resolve without a lock, then follow the shared case -> session/follow-up order.
            $useUnifiedFollowup = ! \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'guidance_followups')
                && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'entry_type', 'patient_charts');
            $candidate = $useUnifiedFollowup
                ? $this->sessionModel->scoped()->where('entry_type', 'followup')->find($followupId)
                : $this->followupModel->scoped()->find($followupId);
            if ($candidate === null) {
                throw new InvalidArgumentException('Follow-up not found.', 404);
            }
            $case = $this->caseRow((int) $candidate['case_id'], true);
            $this->accessPolicy->writeCase($authority, $case, 'guidance.cases.write', null, true);
            $followup = $useUnifiedFollowup
                ? $this->current('patient_charts', 'id = ? AND entry_type = ?', [$followupId, 'followup'])
                : $this->current('guidance_followups', 'id = ?', [$followupId]);
            if ($followup === null || (int) $followup['case_id'] !== (int) $candidate['case_id']) {
                throw new RuntimeException('Follow-up changed. Reload before trying again.', 409);
            }
            $linkedSessionId = $useUnifiedFollowup ? ($followup['parent_session_id'] ?? null) : ($followup['session_id'] ?? null);
            if ($linkedSessionId !== null && (int) $this->getSession((int) $linkedSessionId)['case_id'] !== (int) $followup['case_id']) {
                throw new RuntimeException('Follow-up session linkage is inconsistent.', 409);
            }
            if ($followup['status'] !== $status) {
                if ($followup['status'] !== 'pending') {
                    throw new RuntimeException('Only pending follow-ups may be resolved.', 409);
                }
                $changes = ['status' => $status, 'completed_at' => $status === 'completed' ? date('Y-m-d H:i:s') : null];
                if ($status === 'completed') {
                    $changes += $this->outcomePayload('completion_notes', $completionNotes);
                    $changes['completed_by'] = (int) $authority['id'];
                }
                $targetModel = $useUnifiedFollowup ? $this->sessionModel : $this->followupModel;
                $this->must($targetModel->scoped()->update($followupId, $changes));
                $this->audit('followup', $followupId, $status, $authority);
            }
            $resolved = ($useUnifiedFollowup ? $this->sessionModel : $this->followupModel)->scoped()->find($followupId);
            return $this->withoutOutcomeColumns($resolved ?? []);
        });
    }

    public function getCaseDetails(int $caseId): array
    {
        [$case, $actor] = $this->authorizedCase($caseId, 'guidance.cases.read');
        $package = $this->caseDetails($case);
        $package['oversight_mode'] = (int) $case['counsellor_user_id'] !== (int) $actor['id'];
        if ($package['oversight_mode']) {
            $this->audit('case', $caseId, 'oversight_read', $actor);
        }
        return $package;
    }

    /** Assemble a package only after read authorization or the originating case write. */
    private function caseDetails(array $case): array
    {
        $caseId = (int) $case['id'];
        $patient = $this->person((int) $case['person_id']);
        return [
            'case' => $this->withoutOutcomeColumns($case), 'patient' => $patient,
            'student' => $patient['kind'] === 'student' ? $this->studentModel->findByPersonId((int) $patient['id']) : null,
            'employee' => $patient['kind'] === 'employee'
                ? (new EmployeeProfileModel($this->db))->scoped()->where('person_id', $patient['id'])->first() : null,
            'sessions' => $this->sessionModel->getForCase($caseId),
            'followups' => array_map([$this, 'withoutOutcomeColumns'], $this->followupModel->getForCase($caseId)),
        ];
    }

    /**
     * Keep encrypted outcome material out of ordinary packages.
     *
     * Only getDecryptedCaseOutcomes() may handle it, after a fresh authorization
     * and its own audit append.
     */
    private function withoutOutcomeColumns(array $row): array
    {
        foreach (array_keys($row) as $key) {
            if (str_starts_with((string) $key, 'completion_notes_') || str_starts_with((string) $key, 'closure_disposition_')) {
                unset($row[$key]);
            }
        }
        return $row;
    }

    private function caseRow(int $id, bool $lock = false): array
    {
        $row = $lock ? $this->current('counselling_cases', 'id = ? AND deleted_at IS NULL', [$id]) : $this->caseModel->scoped()->find($id);
        if ($row === null) {
            throw new InvalidArgumentException('Counseling case not found.', 404);
        }
        return $row;
    }

    private function person(int $id): array
    {
        $person = $this->personModel->scoped()->find($id);
        if ($person === null) {
            throw new InvalidArgumentException('Case patient not found.', 404);
        }
        return $person;
    }

    /** Resolve a mutation actor and prevent caller-supplied actor-ID substitution. */
    private function writeActor(
        ?array $actor,
        ?int $expectedActorId,
        string $permission,
        bool $lock = true
    ): array {
        return $this->accessPolicy->resolve($actor, $permission, $expectedActorId, $lock);
    }

    private function sessionRow(int $id): array
    {
        $session = $this->sessionModel->scoped()->find($id);
        if ($session === null) {
            throw new InvalidArgumentException('Counseling session not found.', 404);
        }

        return $session;
    }

    private function lockedSession(int $id, ?array $candidate = null): array
    {
        $candidate ??= $this->sessionRow($id);
        $session = $this->current('patient_charts', 'id = ? AND deleted_at IS NULL', [$id]);
        if ($session === null || (int) $session['case_id'] !== (int) $candidate['case_id']) {
            throw new RuntimeException('Session changed. Reload before trying again.', 409);
        }
        if ($session['status'] === 'cancelled') {
            throw new RuntimeException('Cancelled sessions cannot be modified.', 409);
        }
        return $session;
    }

    /**
     * Notes may only be written while the session is open.
     *
     * This duplicates what WebAccessFilter already enforces for `guidance/sessions/{id}/notes`, so no
     * client-visible behaviour changes; it exists so the protection survives a route change rather
     * than depending on a path regex. It is deliberately NOT folded into lockedSession(): closeSession()
     * must still reach an already-completed session in order to return idempotently.
     */
    private function assertSessionOpenForNotes(array $session): void
    {
        if ($session['status'] !== 'in_progress') {
            throw new RuntimeException('Counseling session is no longer open.', 409);
        }
    }

    /** The appointment must be locked before its existing ticket, matching QueueService. */
    private function lockTicket(int $id): array
    {
        $candidate = $this->db->table('queue_entries')->where('branch_id', CurrentBranch::id())->where('unit', 'guidance')
            ->where('id', $id)->get()->getRowArray();
        if ($candidate === null) {
            throw new InvalidArgumentException('Guidance queue ticket not found.', 404);
        }
        if (!empty($candidate['appointment_id'])) {
            $table = $this->table('appointments');
            $appointment = $this->db->query("SELECT * FROM {$table} WHERE branch_id = ? AND unit = 'guidance'
                AND id = ? AND deleted_at IS NULL FOR UPDATE", [CurrentBranch::id(), $candidate['appointment_id']])->getRowArray();
            if ($appointment === null || (int) $appointment['person_id'] !== (int) $candidate['person_id']) {
                throw new RuntimeException('Queue appointment linkage is inconsistent.', 409);
            }
        }
        $ticket = $this->current('queue_entries', "id = ? AND unit = 'guidance'", [$id]);
        if ($ticket === null || (int) $ticket['person_id'] !== (int) $candidate['person_id']
            || (int) ($ticket['appointment_id'] ?? 0) !== (int) ($candidate['appointment_id'] ?? 0)) {
            throw new RuntimeException('Queue ticket changed. Reload before trying again.', 409);
        }
        return $ticket;
    }

    private function appointment(int $id, int $personId): array
    {
        $row = $this->db->table('appointments')->where('branch_id', CurrentBranch::id())->where('unit', 'guidance')
            ->where('id', $id)->where('person_id', $personId)->where('deleted_at', null)->get()->getRowArray();
        if ($row === null) {
            throw new InvalidArgumentException('Guidance appointment does not match this patient.', 422);
        }

        return $row;
    }

    private function isCoveringOtherScheduledStaff(array $appointment, array $authority): bool
    {
        $actorUserId = (int) ($authority['id'] ?? 0);
        $actorPersonId = (int) ($authority['person_id'] ?? 0);
        $staffAssignmentId = (int) ($appointment['staff_assignment_id'] ?? 0);

        if ($staffAssignmentId > 0 && SchemaCapabilities::tableExists($this->db, 'unit_staff')) {
            $staff = $this->db->table('unit_staff')
                ->where('branch_id', CurrentBranch::id())
                ->where('id', $staffAssignmentId)
                ->get()
                ->getRowArray();
            if ($staff !== null) {
                $scheduledUserId = (int) ($staff['user_id'] ?? 0);
                if ($scheduledUserId > 0) {
                    return $scheduledUserId !== $actorUserId;
                }
                $scheduledPersonId = (int) ($staff['person_id'] ?? 0);
                if ($scheduledPersonId > 0 && $actorPersonId > 0) {
                    return $scheduledPersonId !== $actorPersonId;
                }
            }
        }

        $providerUserId = (int) ($appointment['provider_user_id'] ?? 0);

        return $providerUserId > 0 && $providerUserId !== $actorUserId;
    }

    private function notePayload(int $sessionId, string $plaintext, int $userId): array
    {
        $plaintext = trim($plaintext);
        if (strlen($plaintext) > 8192) {
            throw new GuidanceNoteTooLongException('Session notes must not exceed 8192 bytes.', 422);
        }
        $aad = EncryptionService::contextAad(CurrentBranch::id(), 'counselling_notes', 'notes', $sessionId);
        $encrypted = $this->encryptionService->encrypt($plaintext, null, $aad);
        return [
            'branch_id' => CurrentBranch::id(), 'session_id' => $sessionId,
            'notes_cipher' => $encrypted['cipher'], 'notes_nonce' => $encrypted['nonce'],
            'notes_tag' => $encrypted['tag'], 'notes_key_version' => $encrypted['key_version'],
            'created_by_user_id' => $userId, 'created_at' => date('Y-m-d H:i:s'),
        ];
    }

    private function table(string $name): string
    {
        return $this->db->protectIdentifiers($this->db->prefixTable($name));
    }

    private function current(string $table, string $where, array $params): ?array
    {
        $table = $this->table($table);
        return $this->db->query("SELECT * FROM {$table} WHERE branch_id = ? AND {$where} FOR UPDATE",
            array_merge([CurrentBranch::id()], $params))->getRowArray();
    }

    private function must(bool $success): void
    {
        if (!$success) {
            throw new RuntimeException('Guidance changes could not be saved.', 503);
        }
    }

    /** Short tenant-first transactions also coordinate case numbering and ticket intake. */
    private function transaction(callable $operation): array
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            throw new RuntimeException('Guidance writes require MySQL/MariaDB transactions.', 503);
        }
        $ownsTransaction = $this->db->transDepth === 0;
        if ($ownsTransaction) {
            $this->db->resetTransStatus();
            if (!$this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') || !$this->db->transBegin()) {
                throw new RuntimeException('Unable to begin guidance transaction.', 503);
            }
        } elseif (!$this->db->transStatus()) {
            throw new RuntimeException('Guidance changes require a healthy caller transaction.', 503);
        }
        $queueHints = [];
        try {
            $table = $this->table('branches');
            if ($this->db->query("SELECT id FROM {$table} WHERE id = ? FOR UPDATE", [CurrentBranch::id()])->getRowArray() === null) {
                throw new RuntimeException('Guidance tenant is unavailable.', 503);
            }
            // Nested intake/session calls contribute to the outer capture, not a new queue.
            $result = $ownsTransaction
                ? $this->queueService->captureInvalidations($operation, $queueHints)
                : $operation();
            if (!$this->db->transStatus() || ($ownsTransaction && !$this->db->transCommit())) {
                throw new RuntimeException('Unable to commit guidance changes.', 503);
            }
        } catch (Throwable $e) {
            $retryable = in_array((int) $e->getCode(), [1205, 1213], true)
                || in_array((int) ($this->db->error()['code'] ?? 0), [1205, 1213], true);
            if ($ownsTransaction) {
                try {
                    $this->db->transRollback();
                } finally {
                    $this->db->resetTransStatus();
                }
            }
            if ($retryable) {
                throw new RuntimeException('Guidance record is busy. Reload and retry the entire operation.', 409, $e);
            }
            throw $e;
        }
        if ($ownsTransaction) {
            $this->queueService->publishCommittedInvalidations($queueHints);
        }
        return $result;
    }
}
