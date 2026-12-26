<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AuthenticatedUser;
use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceCaseService;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;
use Tests\Support\FreshDatabaseTestCase;

final class GuidanceNoteImmutabilityTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = true;
    protected $refresh   = false;
    protected $namespace = 'App';

    public function testFinalizedNotesAreAppendOnlyAndCannotBeDeleted(): void
    {
        AuthenticatedUser::clear();
        CurrentBranch::set(1);

        $this->seed(\App\Database\Seeds\PermissionsAndRolesSeeder::class);
        $now = gmdate('Y-m-d H:i:s');
        $unique = uniqid('p08_', true);

        $studentId = $this->createPerson('student', 'STU-' . $unique, 'Test', 'Student');
        $cPersonId = $this->createPerson('employee', 'COU-' . $unique, 'Test', 'Counsellor');
        $counsellorUserId = $this->createUser($cPersonId, 'counsellor_' . $unique, 'counsellor');

        $this->db->table('unit_staff')->insert([
            'branch_id'             => 1,
            'staff_kind'            => 'practitioner',
            'person_id'             => $cPersonId,
            'user_id'               => $counsellorUserId,
            'unit'                  => 'guidance',
            'status'                => 'active',
            'is_active'             => 1,
            'credential_tier'       => 'licensed_counselor',
            'professional_standing' => 'active',
            'created_at'            => $now,
            'updated_at'            => $now,
            'version'               => 1,
        ]);

        $service = new GuidanceCaseService(
            encryptionService: new EncryptionService(str_repeat('ab', 32), 1),
            db: $this->db
        );
        $authority = new AuthenticatedUser();
        $identity = $authority->forIdentity($counsellorUserId, 1);
        $this->assertNotNull($identity);
        $nowTs = time();
        session()->set([
            'user'      => $identity,
            'branch_id' => $identity['branch_id'],
            '_auth'     => [
                'started_at'   => $nowTs,
                'last_seen_at' => $nowTs,
                'version'      => $identity['auth_version'],
                'session_id'   => session_id(),
            ],
        ]);
        $actor = $identity;

        $created = $service->createCase($studentId, $counsellorUserId, 'P0-8 Case', 'personal', actor: $actor);
        $caseId = (int) $created['case']['id'];
        $session = $service->openSession($caseId, $counsellorUserId, 'regular', actor: $actor);
        $sessionId = (int) $session['id'];

        $v1 = $service->finalizeSessionNotes($sessionId, 'Original finalized note v1', $counsellorUserId, $actor);
        $v1Id = (int) $v1['id'];
        $this->assertSame(1, (int) $v1['version']);
        $this->assertSame(0, (int) $v1['is_draft']);

        // Update latest finalized note must INSERT v2 superseding v1, leaving v1 untouched.
        $v2 = $service->updateSessionNote($sessionId, $v1Id, 'Amended finalized note v2', $counsellorUserId, $actor);
        $v2Id = (int) $v2['id'];
        $this->assertNotSame($v1Id, $v2Id);
        $this->assertSame(2, (int) $v2['version']);
        $this->assertSame(0, (int) $v2['is_draft']);
        $this->assertSame($v1Id, (int) $v2['supersedes_note_id']);

        $v1After = $this->db->table('counselling_notes')->where('id', $v1Id)->get()->getRowArray();
        $this->assertNotNull($v1After);
        $this->assertSame($v1['notes_cipher'], $v1After['notes_cipher']);
        $this->assertSame(1, (int) $v1After['version']);

        // Updating an older superseded note must throw 409.
        try {
            $service->updateSessionNote($sessionId, $v1Id, 'Illegal rewrite of v1', $counsellorUserId, $actor);
            $this->fail('Expected 409 when updating a superseded note.');
        } catch (RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
        }

        // Deleting finalized notes must throw 409 and preserve both rows.
        foreach ([$v1Id, $v2Id] as $finalId) {
            try {
                $service->deleteSessionNote($sessionId, $finalId, $counsellorUserId, $actor);
                $this->fail("Expected 409 when deleting finalized note {$finalId}.");
            } catch (RuntimeException $e) {
                $this->assertSame(409, $e->getCode());
            }
        }
        $this->assertSame(2, $this->db->table('counselling_notes')->where('session_id', $sessionId)->where('is_draft', 0)->countAllResults());

        // Deleting an unfinalized draft note must still succeed.
        $draft = $service->saveDraftNotes($sessionId, 'Disposable draft', $counsellorUserId, $actor);
        $service->deleteSessionNote($sessionId, (int) $draft['id'], $counsellorUserId, $actor);
        $this->assertSame(0, $this->db->table('counselling_notes')->where('id', (int) $draft['id'])->countAllResults());
    }

    private function createPerson(string $kind, string $misId, string $first, string $last): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('university_users')->insert([
            'branch_id'  => 1,
            'kind'       => $kind,
            'mis_id'     => $misId,
            'first_name' => $first,
            'last_name'  => $last,
            'email'      => strtolower($misId) . '@synapse.invalid',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function createUser(int $personId, string $username, string $role): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $roleRow = $this->db->table('roles')->where('role_name', $role)->get()->getRowArray();
        $this->db->table('user_accounts')->insert([
            'branch_id'     => 1,
            'person_id'     => $personId,
            'username'      => $username,
            'email'         => $username . '@synapse.invalid',
            'password_hash' => password_hash('password123', PASSWORD_DEFAULT),
            'role'          => $role,
            'role_id'       => (int) $roleRow['id'],
            'status'        => 'active',
            'auth_version'  => 1,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        return (int) $this->db->insertID();
    }
}
