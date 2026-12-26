<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Integrations\Mis\MisClientInterface;
use App\Services\AuthService;
use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use ReflectionProperty;

/**
 * P1-7 regression test: unambiguous active-branch users must authenticate with their own
 * branch_id, while ambiguous multi-branch usernames and inactive branches fail closed.
 */
final class MultiBranchLoginIsolationTest extends CIUnitTestCase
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
            'branches' => 'id INTEGER PRIMARY KEY, slug TEXT, name TEXT, is_active INTEGER, deleted_at TEXT',
            'university_users' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, kind TEXT, mis_id TEXT, first_name TEXT, middle_name TEXT, last_name TEXT, email TEXT, deleted_at TEXT, program TEXT, year_level INTEGER, section TEXT, department TEXT, enrollment_type TEXT, is_graduating INTEGER, position TEXT, employment_status TEXT, is_teaching INTEGER',
            'user_accounts' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER, username TEXT, email TEXT, password_hash TEXT, role TEXT, status TEXT, auth_version INTEGER DEFAULT 1, deleted_at TEXT',
            'permissions' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, name TEXT, module TEXT',
            'role_permissions' => 'role TEXT, permission_id INTEGER',
        ] as $table => $cols) {
            $this->fixture->query("CREATE TABLE {$table} ({$cols})");
        }
        $hash = password_hash('password123', PASSWORD_DEFAULT);
        $this->fixture->table('branches')->insertBatch([
            ['id' => 1, 'slug' => 'fu_main', 'name' => 'Main', 'is_active' => 1, 'deleted_at' => null],
            ['id' => 2, 'slug' => 'fu_audit_t2', 'name' => 'Branch 2', 'is_active' => 1, 'deleted_at' => null],
            ['id' => 3, 'slug' => 'fu_off', 'name' => 'Inactive', 'is_active' => 0, 'deleted_at' => null],
        ]);
        $this->fixture->table('university_users')->insertBatch([
            ['id' => 20, 'branch_id' => 2, 'kind' => 'student', 'mis_id' => 'T2-S1', 'first_name' => 'T2', 'last_name' => 'Student'],
            ['id' => 30, 'branch_id' => 3, 'kind' => 'student', 'mis_id' => 'OFF-S1', 'first_name' => 'Off', 'last_name' => 'Student'],
            ['id' => 41, 'branch_id' => 1, 'kind' => 'student', 'mis_id' => 'DUP-1', 'first_name' => 'Dup', 'last_name' => 'One'],
            ['id' => 42, 'branch_id' => 2, 'kind' => 'student', 'mis_id' => 'DUP-2', 'first_name' => 'Dup', 'last_name' => 'Two'],
        ]);
        $this->fixture->table('user_accounts')->insertBatch([
            ['id' => 20, 'branch_id' => 2, 'person_id' => 20, 'username' => 'test.t2.student', 'email' => 't2@synapse.invalid', 'password_hash' => $hash, 'role' => 'student', 'status' => 'active', 'auth_version' => 1],
            ['id' => 30, 'branch_id' => 3, 'person_id' => 30, 'username' => 'test.off.student', 'email' => 'off@synapse.invalid', 'password_hash' => $hash, 'role' => 'student', 'status' => 'active', 'auth_version' => 1],
            ['id' => 41, 'branch_id' => 1, 'person_id' => 41, 'username' => 'dup.user', 'email' => 'dup@synapse.invalid', 'password_hash' => $hash, 'role' => 'student', 'status' => 'active', 'auth_version' => 1],
            ['id' => 42, 'branch_id' => 2, 'person_id' => 42, 'username' => 'dup.user', 'email' => 'dup@synapse.invalid', 'password_hash' => $hash, 'role' => 'student', 'status' => 'active', 'auth_version' => 1],
        ]);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        $this->fixture?->close();
        (new ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances'))
            ->setValue(null, $this->savedConnections);
        parent::tearDown();
    }

    private function authService(): AuthService
    {
        $mis = $this->createMock(MisClientInterface::class);
        $mis->method('studentLogin')->willReturn(null);
        $mis->method('employeeLogin')->willReturn(null);
        return new AuthService($mis);
    }

    public function testUnambiguousBranch2UserAuthenticatesAndInactiveBranchFailsClosed(): void
    {
        $svc = $this->authService();
        $identity = $svc->authenticate('test.t2.student', 'password123');
        self::assertNotNull($identity, 'Unambiguous active Branch-2 user should authenticate.');
        self::assertSame(2, (int) $identity['branch_id']);
        self::assertSame('test.t2.student', $identity['username']);

        // Inactive branch must fail closed.
        self::assertNull($svc->authenticate('test.off.student', 'password123'));
    }

    public function testAmbiguousCrossBranchEmailOrUsernameFailsClosedUnlessBranchMatches(): void
    {
        $svc = $this->authService();
        // Present in default Branch 1 — resolves strictly to Branch 1, never leaks Branch 2.
        $id1 = $svc->authenticate('dup.user', 'password123');
        self::assertNotNull($id1);
        self::assertSame(1, (int) $id1['branch_id']);

        // Explicit branch slug fu_audit_t2 selects Branch 2 unambiguously.
        $id2 = $svc->authenticate('dup.user', 'password123', true, 'fu_audit_t2');
        self::assertNotNull($id2);
        self::assertSame(2, (int) $id2['branch_id']);
    }
}
