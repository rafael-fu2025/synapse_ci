<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Services\CurrentBranch;
use App\Services\Referrals\ReferralService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use ReflectionProperty;

/**
 * P1-6 regression test:
 * - Unassigned counsellors cannot read other/triage guidance referrals.
 * - Guidance roles do not hold clinic.patients.read.
 * - clinic_staff does not hold clinic.encounters.seal / addendum / clinic.reports.export
 *   while clinic_physician retains all three.
 */
final class GuidanceReferralScopingAndRbacSplitTest extends CIUnitTestCase
{
    private ?BaseConnection $fixture = null;
    private array $savedConnections = [];

    protected function setUp(): void
    {
        parent::setUp();
        $instances = new ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances');
        $this->savedConnections = $instances->getValue();
        $this->fixture = Database::connect([
            'DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '',
            'DBDebug' => true, 'foreignKeys' => true, 'busyTimeout' => 1000,
        ], false);
        $instances->setValue(null, ['tests' => $this->fixture, 'default' => $this->fixture]);
        CurrentBranch::set(1);

        foreach ([
            'branches' => 'id INTEGER PRIMARY KEY, is_active INTEGER, deleted_at TEXT',
            'university_users' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, kind TEXT, mis_id TEXT, first_name TEXT, middle_name TEXT, last_name TEXT, email TEXT, deleted_at TEXT',
            'user_accounts' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER, username TEXT, email TEXT, role TEXT, status TEXT, auth_version INTEGER DEFAULT 1, deleted_at TEXT',
            'permissions' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, name TEXT, module TEXT',
            'role_permissions' => 'role TEXT, permission_id INTEGER',
            'counselling_cases' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER, counsellor_user_id INTEGER, status TEXT, deleted_at TEXT',
            'patient_charts' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER, chart_type TEXT, deleted_at TEXT',
            'referrals' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, referral_scope TEXT, referral_code TEXT, patient_person_id INTEGER, source_module TEXT, target_module TEXT, issuer_user_id INTEGER, assigned_user_id INTEGER, source_encounter_id INTEGER, target_encounter_id INTEGER, target_case_id INTEGER, priority TEXT, reason_code TEXT, reason_description TEXT, status TEXT, created_at TEXT, updated_at TEXT',
        ] as $table => $cols) {
            $this->fixture->query("CREATE TABLE {$table} ({$cols})");
        }
        $this->fixture->table('branches')->insert(['id' => 1, 'is_active' => 1]);
        $this->fixture->table('university_users')->insertBatch([
            ['id' => 17, 'branch_id' => 1, 'kind' => 'student', 'mis_id' => 'S17', 'first_name' => 'Ana', 'last_name' => 'Reyes'],
            ['id' => 4, 'branch_id' => 1, 'kind' => 'employee', 'mis_id' => 'E4', 'first_name' => 'Clinic', 'last_name' => 'Staff'],
            ['id' => 8, 'branch_id' => 1, 'kind' => 'employee', 'mis_id' => 'E8', 'first_name' => 'Sup', 'last_name' => 'Guidance'],
            ['id' => 9, 'branch_id' => 1, 'kind' => 'employee', 'mis_id' => 'E9', 'first_name' => 'C1', 'last_name' => 'One'],
            ['id' => 10, 'branch_id' => 1, 'kind' => 'employee', 'mis_id' => 'E10', 'first_name' => 'C2', 'last_name' => 'Two'],
        ]);
        $this->fixture->table('user_accounts')->insertBatch([
            ['id' => 4, 'branch_id' => 1, 'person_id' => 4, 'username' => 'nurse', 'role' => 'clinic_staff', 'status' => 'active'],
            ['id' => 8, 'branch_id' => 1, 'person_id' => 8, 'username' => 'sup', 'role' => 'guidance_supervisor', 'status' => 'active'],
            ['id' => 9, 'branch_id' => 1, 'person_id' => 9, 'username' => 'c1', 'role' => 'counsellor', 'status' => 'active'],
            ['id' => 10, 'branch_id' => 1, 'person_id' => 10, 'username' => 'c2', 'role' => 'counsellor', 'status' => 'active'],
        ]);
        $this->fixture->table('referrals')->insert([
            'id' => 1, 'branch_id' => 1, 'referral_scope' => 'cross_unit', 'referral_code' => 'REF-TEST-1',
            'patient_person_id' => 17, 'source_module' => 'clinic', 'target_module' => 'guidance',
            'issuer_user_id' => 4, 'assigned_user_id' => 9, 'priority' => 'routine',
            'reason_code' => 'academic_distress', 'reason_description' => 'SECRET-CLINIC-SENTINEL',
            'status' => 'submitted', 'created_at' => '2026-12-26 00:00:00', 'updated_at' => '2026-12-26 00:00:00',
        ]);
        (new PermissionsAndRolesSeeder(config('Database'), $this->fixture))->run();
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        $this->fixture?->close();
        (new ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances'))
            ->setValue(null, $this->savedConnections);
        parent::tearDown();
    }

    private function permsFor(string $role): array
    {
        return array_column(
            $this->fixture->table('role_permissions rp')
                ->select('p.code')
                ->join('permissions p', 'p.id = rp.permission_id')
                ->where('rp.role', $role)
                ->get()->getResultArray(),
            'code'
        );
    }

    public function testGuidanceRolesLackClinicPatientsReadAndClinicStaffIsSplitFromPhysician(): void
    {
        foreach (['guidance_admin', 'guidance_supervisor', 'counsellor', 'guidance_intern'] as $role) {
            self::assertNotContains('clinic.patients.read', $this->permsFor($role), "{$role} must not hold clinic.patients.read");
        }
        $staff = $this->permsFor('clinic_staff');
        $physician = $this->permsFor('clinic_physician');
        foreach (['clinic.encounters.seal', 'clinic.encounters.addendum', 'clinic.reports.export'] as $perm) {
            self::assertNotContains($perm, $staff, "clinic_staff must not hold {$perm}");
            self::assertContains($perm, $physician, "clinic_physician must hold {$perm}");
        }
    }

    public function testUnassignedCounsellorCannotSeeOtherOrTriageGuidanceReferrals(): void
    {
        $svc = new ReferralService(db: $this->fixture);
        $c2 = ['id' => 10, 'branch_id' => 1, 'role' => 'counsellor'];
        $c1 = ['id' => 9, 'branch_id' => 1, 'role' => 'counsellor'];
        $sup = ['id' => 8, 'branch_id' => 1, 'role' => 'guidance_supervisor'];

        self::assertCount(0, $svc->listing('guidance', 'incoming', [], $c2)['referrals']);
        self::assertCount(1, $svc->listing('guidance', 'incoming', [], $c1)['referrals']);
        self::assertCount(1, $svc->listing('guidance', 'incoming', [], $sup)['referrals']);
    }
}
