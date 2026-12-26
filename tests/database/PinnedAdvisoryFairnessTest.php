<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Services\AnnouncementService;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Tests\Support\FreshDatabaseTestCase;

final class PinnedAdvisoryFairnessTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private int $tenant = 1;
    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();
        AuthenticatedUser::clear();
        CurrentBranch::set($this->tenant);
        $this->db = Database::connect();
        $this->suffix = bin2hex(random_bytes(4));
        (new PermissionsAndRolesSeeder(new Database(), $this->db))->run();
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        $_SESSION = [];
        CurrentBranch::reset();
        parent::tearDown();
    }

    public function testPinnedAdvisoriesFairlyReturnsBothDepartmentsWithoutStarvation(): void
    {
        $clinicAdmin = $this->createUser('clinic_adm', 'clinic_admin');
        $guidanceAdmin = $this->createUser('guid_adm', 'guidance_admin');
        $student = $this->createUser('student', 'student');

        $service = new AnnouncementService();

        // Clinic pins 4 advisories — previously this starved Guidance completely under LIMIT 3.
        $this->actAs($clinicAdmin);
        $clinicIds = [];
        for ($i = 1; $i <= 4; $i++) {
            $draft = $service->create('clinic', [
                'title'              => "Clinic Pinned #{$i}",
                'body'               => "Clinic advisory body #{$i}",
                'audience'           => 'all',
                'is_pinned_advisory' => '1',
            ]);
            $service->publish((int) $draft['id'], 'clinic', (int) $draft['version']);
            $clinicIds[] = (int) $draft['id'];
        }

        // Guidance pins 2 advisories.
        $this->actAs($guidanceAdmin);
        $guidanceIds = [];
        for ($i = 1; $i <= 2; $i++) {
            $draft = $service->create('guidance', [
                'title'              => "Guidance Pinned #{$i}",
                'body'               => "Guidance advisory body #{$i}",
                'audience'           => 'all',
                'is_pinned_advisory' => '1',
            ]);
            $service->publish((int) $draft['id'], 'guidance', (int) $draft['version']);
            $guidanceIds[] = (int) $draft['id'];
        }

        // Student fetches pinned advisories with per-unit cap of 3: gets 3 newest Clinic + 2 Guidance.
        $this->actAs($student);
        $pinned = $service->pinnedAdvisories(3);

        $clinicRows = array_values(array_filter($pinned, static fn (array $r): bool => $r['unit'] === 'clinic'));
        $guidanceRows = array_values(array_filter($pinned, static fn (array $r): bool => $r['unit'] === 'guidance'));

        $this->assertCount(3, $clinicRows);
        $this->assertCount(2, $guidanceRows);
        // Clinic rows come first (newest first), followed by Guidance rows (newest first).
        $this->assertSame('clinic', $pinned[0]['unit']);
        $this->assertSame($clinicIds[3], (int) $clinicRows[0]['id']);
        $this->assertSame($guidanceIds[1], (int) $guidanceRows[0]['id']);

        // Marking the newest Clinic advisory read promotes the 4th Clinic advisory while keeping both Guidance advisories.
        $service->read($clinicIds[3]);
        $afterRead = $service->pinnedAdvisories(3);
        $afterClinicIds = array_map(static fn (array $r): int => (int) $r['id'], array_values(array_filter($afterRead, static fn (array $r): bool => $r['unit'] === 'clinic')));
        $afterGuidanceIds = array_map(static fn (array $r): int => (int) $r['id'], array_values(array_filter($afterRead, static fn (array $r): bool => $r['unit'] === 'guidance')));

        $this->assertNotContains($clinicIds[3], $afterClinicIds);
        $this->assertContains($clinicIds[0], $afterClinicIds);
        $this->assertCount(2, $afterGuidanceIds);
    }

    /** @return array<string, mixed> */
    private function createUser(string $tag, string $role): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $isStudent = $role === 'student';
        $personRow = [
            'branch_id'  => $this->tenant,
            'kind'       => $isStudent ? 'student' : 'employee',
            'mis_id'     => strtoupper($tag) . '-' . $this->suffix . '-' . random_int(100, 999),
            'first_name' => ucfirst($tag),
            'last_name'  => 'Fixture',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (!$isStudent) {
            $personRow['department'] = $role === 'clinic_admin' ? 'Health Services' : 'Guidance';
            $personRow['employment_status'] = 'active';
        }
        $this->db->table('university_users')->insert($personRow);
        $personId = (int) $this->db->insertID();

        $this->db->table('user_accounts')->insert([
            'branch_id'     => $this->tenant,
            'person_id'     => $personId,
            'username'      => $tag . '_' . $this->suffix . '_' . random_int(100, 999),
            'role'          => $role,
            'status'        => 'active',
            'password_hash' => password_hash('Secret#1234', PASSWORD_BCRYPT),
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        return [
            'id'        => (int) $this->db->insertID(),
            'branch_id' => $this->tenant,
            'person_id' => $personId,
            'role'      => $role,
        ];
    }

    /** @param array<string, mixed> $user */
    private function actAs(array $user): void
    {
        AuthenticatedUser::clear();
        $now = time();
        session()->set('branch_id', $user['branch_id']);
        session()->set('user', [
            'id'           => $user['id'],
            'branch_id'    => $user['branch_id'],
            'person_id'    => $user['person_id'],
            'role'         => $user['role'],
            'logged_in'    => true,
            'auth_version' => 1,
        ]);
        session()->set('_auth', [
            'started_at'   => $now,
            'last_seen_at' => $now,
            'version'      => 1,
            'session_id'   => session_id(),
        ]);
    }
}
