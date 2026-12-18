<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\CounsellingCaseModel;
use App\Models\CounsellingNoteModel;
use App\Models\CounsellingSessionModel;
use App\Models\GuidanceFollowupModel;
use App\Models\PersonModel;
use App\Models\UserModel;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceCaseService;
use Tests\Support\FreshDatabaseTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class GuidanceCaseServiceTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = true;
    protected $refresh   = false;
    protected $namespace = 'App';

    private GuidanceCaseService $caseService;
    private CounsellingCaseModel $caseModel;
    private CounsellingSessionModel $sessionModel;
    private CounsellingNoteModel $noteModel;
    private GuidanceFollowupModel $followupModel;
    private PersonModel $personModel;
    private int $studentPersonId;
    private int $counsellorUserId;

    protected function setUp(): void
    {
        parent::setUp();
        AuthenticatedUser::clear();
        CurrentBranch::set(1);

        $this->caseModel = new CounsellingCaseModel();
        $this->sessionModel = new CounsellingSessionModel();
        $this->noteModel = new CounsellingNoteModel();
        $this->followupModel = new GuidanceFollowupModel();
        $this->personModel = new PersonModel();

        $this->caseService = new GuidanceCaseService(
            $this->caseModel,
            $this->sessionModel,
            $this->noteModel,
            $this->followupModel,
            $this->personModel,
            encryptionService: new \App\Services\Crypto\EncryptionService(str_repeat('ab', 32))
        );

        $unique = uniqid();
        $counsellorPersonId = (int) $this->personModel->insert([
            'branch_id'  => 1,
            'kind'       => 'employee',
            'mis_id'     => 'GC_EMP_' . $unique,
            'first_name' => 'Synthetic',
            'last_name'  => 'Counsellor',
        ]);
        $userModel = new UserModel();
        $this->counsellorUserId = (int) $userModel->insert([
            'branch_id' => 1,
            'person_id' => $counsellorPersonId,
            'username'  => 'counsellor_' . $unique,
            'role'      => 'counsellor',
            'status'    => 'active',
        ]);

        $this->studentPersonId = (int) $this->personModel->insert([
            'branch_id'  => 1,
            'kind'       => 'student',
            'mis_id'     => 'GC_STU_' . $unique,
            'first_name' => 'Carla',
            'last_name'  => 'Mendoza',
        ]);

        $this->signInCounsellor();
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        parent::tearDown();
    }

    private function signInCounsellor(): void
    {
        // Fresh migrations do not seed counsellor grants; install only these contracts' grants.
        $permissions = [
            'guidance.cases.create' => 'Create counseling cases',
            'guidance.cases.read' => 'View assigned counseling cases',
            'guidance.cases.write' => 'Write encrypted session notes and plans',
        ];
        foreach ($permissions as $code => $name) {
            $permission = $this->db->table('permissions')->where('code', $code)->get()->getRowArray();
            if ($permission === null) {
                $this->assertTrue($this->db->table('permissions')->insert([
                    'code' => $code, 'name' => $name, 'module' => 'guidance',
                ]));
                $permission = ['id' => $this->db->insertID()];
            }
            $grant = ['role' => 'counsellor', 'permission_id' => $permission['id']];
            if ($this->db->table('role_permissions')->where($grant)->countAllResults() === 0) {
                $this->assertTrue($this->db->table('role_permissions')->insert($grant));
            }
        }

        $authority = new AuthenticatedUser();
        $identity = $authority->forIdentity($this->counsellorUserId, 1);
        $this->assertNotNull($identity);
        $this->assertSame('counsellor', $identity['role']);
        $this->assertNotNull($identity['person_id']);
        $this->assertContains('guidance.cases.create', $identity['permissions']);
        $this->assertContains('guidance.cases.read', $identity['permissions']);
        $this->assertContains('guidance.cases.write', $identity['permissions']);
        $now = time();
        session()->set(['user' => $identity, 'branch_id' => $identity['branch_id'], '_auth' => [
            'started_at' => $now, 'last_seen_at' => $now,
            'version' => $identity['auth_version'], 'session_id' => session_id(),
        ]]);
        $this->assertSame($identity, $authority->current());
        $this->assertSame($identity, session()->get('user'));
    }

    public function testCreateCaseGeneratesSequentialNumber(): void
    {
        $pkg1 = $this->caseService->createCase($this->studentPersonId, $this->counsellorUserId, 'Test Case 1', 'academic');
        $this->assertNotNull($pkg1['case']);
        $this->assertStringStartsWith('GC-' . \App\Services\Scheduling\SchedulingClock::now()->format('Y') . '-', $pkg1['case']['case_number']);
        $this->assertSame('open', $pkg1['case']['status']);

        $pkg2 = $this->caseService->createCase($this->studentPersonId, $this->counsellorUserId, 'Test Case 2', 'personal');
        $this->assertNotNull($pkg2['case']);
        $this->assertNotSame($pkg1['case']['case_number'], $pkg2['case']['case_number']);
    }

    public function testOpenSessionAdvancesCaseStatus(): void
    {
        $pkg = $this->caseService->createCase($this->studentPersonId, $this->counsellorUserId, 'Academic Stress', 'academic');
        $caseId = (int) $pkg['case']['id'];

        $session = $this->caseService->openSession($caseId, $this->counsellorUserId, 'intake');
        $this->assertSame(1, (int) $session['session_number']);
        $this->assertSame('intake', $session['session_type']);
        $this->assertSame('in_progress', $session['status']);

        $updatedCase = $this->caseModel->find($caseId);
        $this->assertSame('active', $updatedCase['status']);
    }

    public function testEncryptedNotesDraftAndFinalizeLifecycle(): void
    {
        $this->signInCounsellor();
        $pkg = $this->caseService->createCase($this->studentPersonId, $this->counsellorUserId, 'Test Notes Case', 'personal');
        $caseId = (int) $pkg['case']['id'];
        $session = $this->caseService->openSession($caseId, $this->counsellorUserId, 'regular');
        $sessionId = (int) $session['id'];

        // 1. Save Draft
        $draftPlaintext = 'Working draft: Student talked about sleeplessness.';
        $this->caseService->saveDraftNotes($sessionId, $draftPlaintext, $this->counsellorUserId);

        $readDraft = $this->caseService->getDecryptedSessionNote($sessionId);
        $this->assertNotNull($readDraft);
        $this->assertSame($draftPlaintext, $readDraft['text']);
        $this->assertTrue($readDraft['is_draft']);

        // Verify that raw DB stored encrypted bytes, not plaintext!
        $rawDraft = $this->noteModel->getDraftNote($sessionId);
        $this->assertNotSame($draftPlaintext, $rawDraft['notes_cipher']);

        // 2. Finalize Note (Creates version 1)
        $finalPlaintext = 'Final note: Assessment completed. Student agreed on study schedule.';
        $this->caseService->finalizeSessionNotes($sessionId, $finalPlaintext, $this->counsellorUserId);

        $readFinal = $this->caseService->getDecryptedSessionNote($sessionId);
        $this->assertNotNull($readFinal);
        $this->assertSame($finalPlaintext, $readFinal['text']);
        $this->assertSame(1, $readFinal['version']);
        $this->assertFalse($readFinal['is_draft']);

        // Draft must be cleaned up
        $this->assertNull($this->noteModel->getDraftNote($sessionId));
    }

    public function testFollowupActionItems(): void
    {
        $pkg = $this->caseService->createCase($this->studentPersonId, $this->counsellorUserId, 'Follow-up Test', 'academic');
        $caseId = (int) $pkg['case']['id'];

        $followup = $this->caseService->addFollowup($caseId, null, date('Y-m-d', strtotime('+7 days')), 'Review midterm syllabus');
        $this->assertSame('pending', $followup['status']);

        $this->signInCounsellor();
        $completed = $this->caseService->completeFollowup((int) $followup['id']);
        $this->assertSame('completed', $completed['status']);
        $this->assertNotNull($completed['completed_at']);
    }

    public function testFollowupCompletionWithoutActorIsDeniedWithoutChangingState(): void
    {
        $pkg = $this->caseService->createCase($this->studentPersonId, $this->counsellorUserId, 'Unauthenticated Follow-up', 'academic');
        $followup = $this->caseService->addFollowup((int) $pkg['case']['id'], null,
            date('Y-m-d', strtotime('+7 days')), 'Must remain pending');
        AuthenticatedUser::clear();

        try {
            $this->caseService->completeFollowup((int) $followup['id']);
            $this->fail('Follow-up completion must require an authenticated actor.');
        } catch (\RuntimeException $error) {
            $this->assertSame(401, $error->getCode());
            $this->assertSame('Please sign in to continue.', $error->getMessage());
        }
        CurrentBranch::set(1);
        $unchanged = $this->followupModel->scoped()->find((int) $followup['id']);
        $this->assertSame('pending', $unchanged['status']);
        $this->assertNull($unchanged['completed_at']);
    }

    /**
     * Session notes may only be written while the session is open.
     *
     * WebAccessFilter already enforces this for `guidance/sessions/{id}/notes`, but that is a path
     * regex: rename the route and the protection disappears. These assertions pin the same rule in the
     * domain layer, so they fail if the service guard is reverted.
     */
    public function testDraftNotesCannotBeSavedToACompletedSession(): void
    {
        $this->signInCounsellor();
        $pkg = $this->caseService->createCase($this->studentPersonId, $this->counsellorUserId, 'Closed Session Draft', 'personal');
        $session = $this->caseService->openSession((int) $pkg['case']['id'], $this->counsellorUserId, 'regular');
        $sessionId = (int) $session['id'];
        $this->caseService->closeSession($sessionId);
        $this->assertSame('completed', $this->sessionModel->scoped()->find($sessionId)['status']);

        try {
            $this->caseService->saveDraftNotes($sessionId, 'Late draft.', $this->counsellorUserId);
            $this->fail('Notes must not be writable after the session is closed.');
        } catch (\RuntimeException $error) {
            $this->assertSame(409, $error->getCode(), 'Unexpected rejection: ' . $error::class . ': ' . $error->getMessage());
            $this->assertSame('Counseling session is no longer open.', $error->getMessage());
        }

        $this->assertNull($this->noteModel->getDraftNote($sessionId), 'A rejected write must leave no draft note.');
    }

    public function testNotesCannotBeFinalizedOnACompletedSession(): void
    {
        $this->signInCounsellor();
        $pkg = $this->caseService->createCase($this->studentPersonId, $this->counsellorUserId, 'Closed Session Finalize', 'personal');
        $session = $this->caseService->openSession((int) $pkg['case']['id'], $this->counsellorUserId, 'regular');
        $sessionId = (int) $session['id'];
        $this->caseService->closeSession($sessionId);

        try {
            $this->caseService->finalizeSessionNotes($sessionId, 'Late final note.', $this->counsellorUserId);
            $this->fail('Notes must not be finalizable after the session is closed.');
        } catch (\RuntimeException $error) {
            $this->assertSame(409, $error->getCode());
            $this->assertSame('Counseling session is no longer open.', $error->getMessage());
        }
    }

    private function guidanceTicket(string $queueDate, string $status): int
    {
        // uniq_unit_day_ticket is unique on (branch_id, unit, queue_date, ticket_no) and rows persist
        // across tests in this class, so the number must be derived from the table, not a per-instance
        // counter.
        $max = $this->db->table('queue_entries')
            ->selectMax('ticket_no', 'max_no')
            ->where('branch_id', 1)
            ->where('unit', 'guidance')
            ->where('queue_date', $queueDate)
            ->get()
            ->getRowArray();
        $nextNo = (int) ($max['max_no'] ?? 0) + 1;

        $id = (new \App\Models\QueueEntryModel())->insert([
            'branch_id'   => 1,
            'unit'        => 'guidance',
            'queue_date'  => $queueDate,
            'ticket_no'   => $nextNo,
            'ticket_code' => 'G-' . uniqid(),
            'person_id'   => $this->studentPersonId,
            'status'      => $status,
            'priority'    => 'routine',
        ]);
        $this->assertIsInt($id, 'Fixture ticket must insert.');

        return $id;
    }

    /**
     * A queue ticket from a previous day must not open a session.
     *
     * WebAccessFilter already rejects this for `guidance/cases/start-for-ticket/{id}`, but that is a
     * path regex. These assertions pin the same rule in the domain layer, so they fail if the service
     * guard is reverted.
     */
    public function testOpenSessionForTicketRejectsAStaleTicket(): void
    {
        $this->signInCounsellor();
        $stale = $this->guidanceTicket(date('Y-m-d', strtotime('-30 days')), 'called');

        try {
            $this->caseService->openSessionForTicket($stale, $this->counsellorUserId);
            $this->fail('A ticket from a previous day must not open a session.');
        } catch (\RuntimeException $error) {
            $this->assertSame(409, $error->getCode(), 'Unexpected rejection: ' . $error::class . ': ' . $error->getMessage());
            $this->assertSame('The queue ticket is not active today.', $error->getMessage());
        }
    }

    /** The guard must not over-restrict: a called ticket for today still opens a session. */
    public function testOpenSessionForTicketAcceptsTodaysCalledTicket(): void
    {
        $this->signInCounsellor();
        $today = $this->guidanceTicket(\App\Services\Scheduling\SchedulingClock::today(), 'called');

        $session = $this->caseService->openSessionForTicket($today, $this->counsellorUserId);

        $this->assertSame('in_progress', $session['status']);
        $this->assertSame($today, (int) $session['queue_entry_id']);
    }

    /**
     * A covering counselor may take a fresh queue ticket (even if the student already has an
     * open case assigned to another counselor) without gaining access to the other counselor's
     * private case. The session opens under the covering counselor's own isolated case and
     * records the covering counselor as attending staff.
     */
    public function testTicketSelectionAndIntakeAllowCoveringCounselorWhenAnotherCounselorOwnsOpenCase(): void
    {
        $this->signInCounsellor();

        $otherPersonId = (int) $this->personModel->insert([
            'branch_id'  => 1,
            'kind'       => 'employee',
            'mis_id'     => 'GC_OTHER_' . uniqid(),
            'first_name' => 'Other',
            'last_name'  => 'Counsellor',
        ]);
        $otherUserId = (int) (new UserModel())->insert([
            'branch_id' => 1,
            'person_id' => $otherPersonId,
            'username'  => 'other_counsellor_' . uniqid(),
            'role'      => 'counsellor',
            'status'    => 'active',
        ]);
        self::assertGreaterThan(0, $otherUserId, 'Fixture counsellor must insert.');

        $otherCaseId = (int) $this->caseModel->insert([
            'branch_id'          => 1,
            'person_id'          => $this->studentPersonId,
            'counsellor_user_id' => $otherUserId,
            'case_number'        => 'GC-OTHER-' . uniqid(),
            'title'              => 'Owned by another counsellor',
            'category'           => 'personal',
            'status'             => 'open',
            'opened_at'          => date('Y-m-d H:i:s'),
        ]);
        self::assertGreaterThan(0, $otherCaseId, 'Fixture case must insert.');

        $ticketId = $this->guidanceTicket(\App\Services\Scheduling\SchedulingClock::today(), 'in_consultation');

        // Picker succeeds for a fresh ticket without exposing the other counselor's case.
        $ticket = $this->caseService->getTicketForSessionSelection($ticketId);
        self::assertSame($ticketId, (int) $ticket['id']);

        // Covering counselor opens the session under their own case and is recorded as attending.
        $session = $this->caseService->openSessionForTicket($ticketId, $this->counsellorUserId, 'intake');
        self::assertSame($this->counsellorUserId, (int) $session['counsellor_user_id']);
        self::assertSame($ticketId, (int) $session['queue_entry_id']);
        self::assertNotSame($otherCaseId, (int) $session['case_id']);

        $coveringCase = $this->caseModel->scoped()->find((int) $session['case_id']);
        self::assertNotNull($coveringCase);
        self::assertSame($this->counsellorUserId, (int) $coveringCase['counsellor_user_id']);

        // Confidentiality boundary (GD-012) remains intact for the other counselor's case.
        try {
            $this->caseService->getCaseDetails($otherCaseId);
            $this->fail('Covering a fresh ticket must never grant access to another counsellor\'s case.');
        } catch (\DomainException $error) {
            self::assertSame(403, $error->getCode());
        }
    }

    /**
     * Once a ticket already has a started session owned by another counselor, another counselor
     * must not inspect or resume that ticket's active session.
     */
    public function testTicketSelectionAndIntakeDenyResumingTicketOwnedByAnotherCounsellor(): void
    {
        $this->signInCounsellor();

        $otherPersonId = (int) $this->personModel->insert([
            'branch_id'  => 1,
            'kind'       => 'employee',
            'mis_id'     => 'GC_OTHER_' . uniqid(),
            'first_name' => 'Other',
            'last_name'  => 'Counsellor',
        ]);
        $otherUserId = (int) (new UserModel())->insert([
            'branch_id' => 1,
            'person_id' => $otherPersonId,
            'username'  => 'other_counsellor_' . uniqid(),
            'role'      => 'counsellor',
            'status'    => 'active',
        ]);
        self::assertGreaterThan(0, $otherUserId, 'Fixture counsellor must insert.');

        $caseId = (int) $this->caseModel->insert([
            'branch_id'          => 1,
            'person_id'          => $this->studentPersonId,
            'counsellor_user_id' => $otherUserId,
            'case_number'        => 'GC-OTHER-' . uniqid(),
            'title'              => 'Owned by another counsellor',
            'category'           => 'personal',
            'status'             => 'active',
            'opened_at'          => date('Y-m-d H:i:s'),
        ]);
        self::assertGreaterThan(0, $caseId, 'Fixture case must insert.');

        $ticketId = $this->guidanceTicket(\App\Services\Scheduling\SchedulingClock::today(), 'in_consultation');
        $sessionId = (int) $this->sessionModel->insert([
            'branch_id'          => 1,
            'case_id'            => $caseId,
            'person_id'          => $this->studentPersonId,
            'queue_entry_id'     => $ticketId,
            'session_number'     => 1,
            'session_type'       => 'intake',
            'counsellor_user_id' => $otherUserId,
            'status'             => 'in_progress',
            'started_at'         => date('Y-m-d H:i:s'),
        ]);
        self::assertGreaterThan(0, $sessionId, 'Fixture session must insert.');

        try {
            $this->caseService->getTicketForSessionSelection($ticketId);
            $this->fail('A counsellor must not inspect a ticket whose active session belongs to another counsellor.');
        } catch (\DomainException $error) {
            self::assertSame(403, $error->getCode(), 'Unexpected rejection: ' . $error::class . ': ' . $error->getMessage());
        }

        try {
            $this->caseService->openSessionForTicket($ticketId, $this->counsellorUserId, 'intake');
            $this->fail('A counsellor must not hijack an already-started ticket session owned by another counsellor.');
        } catch (\DomainException $error) {
            self::assertSame(403, $error->getCode(), 'Unexpected rejection: ' . $error::class . ': ' . $error->getMessage());
        }
    }

    /** The guard must not over-restrict: the owning counsellor still receives the ticket. */
    public function testTicketSelectionAllowsTheOwningCounsellor(): void
    {
        $this->signInCounsellor();
        $pkg = $this->caseService->createCase($this->studentPersonId, $this->counsellorUserId, 'Own Case Picker', 'personal');
        self::assertSame($this->counsellorUserId, (int) $pkg['case']['counsellor_user_id']);

        $ticketId = $this->guidanceTicket(\App\Services\Scheduling\SchedulingClock::today(), 'called');

        $ticket = $this->caseService->getTicketForSessionSelection($ticketId);
        self::assertSame($ticketId, (int) $ticket['id']);
    }
}
