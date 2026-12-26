<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\PatientLookupController;
use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\PortalContext;
use App\Services\Referrals\ReferralService;
use App\Services\Reporting\ExportAccess;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Services;
use ReflectionProperty;
use RuntimeException;

/**
 * P1-1 regression test: IT superadmin must not hold clinical, counseling, or referral
 * access grants or bypasses (RA 10173, RA 9258, CHED CMO 9 s. 2013).
 */
final class SuperadminClinicalLockoutTest extends CIUnitTestCase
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
        AuthenticatedUser::clear();
        CurrentBranch::set(1);

        foreach ([
            'branches' => 'id INTEGER PRIMARY KEY, is_active INTEGER, deleted_at TEXT',
            'university_users' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, kind TEXT, mis_id TEXT, first_name TEXT, middle_name TEXT, last_name TEXT, email TEXT, deleted_at TEXT, program TEXT, year_level INTEGER, section TEXT, department TEXT, enrollment_type TEXT, is_graduating INTEGER, position TEXT, employment_status TEXT, is_teaching INTEGER',
            'user_accounts' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER, username TEXT, email TEXT, role TEXT, status TEXT, auth_version INTEGER DEFAULT 1, deleted_at TEXT',
            'permissions' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, name TEXT, module TEXT',
            'role_permissions' => 'role TEXT, permission_id INTEGER',
        ] as $table => $cols) {
            $this->fixture->query("CREATE TABLE {$table} ({$cols})");
        }
        $this->fixture->table('branches')->insert(['id' => 1, 'is_active' => 1]);
        $this->fixture->table('user_accounts')->insert([
            'id' => 1, 'branch_id' => 1, 'person_id' => null,
            'username' => 'test.superadmin', 'email' => 'sa@synapse.invalid',
            'role' => 'superadmin', 'status' => 'active', 'auth_version' => 1,
        ]);
        (new PermissionsAndRolesSeeder(config('Database'), $this->fixture))->run();
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        CurrentBranch::reset();
        $this->fixture?->close();
        (new ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances'))
            ->setValue(null, $this->savedConnections);
        Services::reset();
        parent::tearDown();
    }

    public function testSuperadminHasZeroClinicalCounselingOrReferralPermissions(): void
    {
        $codes = array_column(
            $this->fixture->table('role_permissions rp')
                ->select('p.code')
                ->join('permissions p', 'p.id = rp.permission_id')
                ->where('rp.role', 'superadmin')
                ->get()->getResultArray(),
            'code'
        );

        foreach ($codes as $code) {
            self::assertFalse(str_starts_with($code, 'clinic.'), "superadmin must not hold {$code}");
            self::assertFalse(str_starts_with($code, 'guidance.'), "superadmin must not hold {$code}");
            self::assertFalse(str_starts_with($code, 'referrals.'), "superadmin must not hold {$code}");
        }

        self::assertContains('rbac.manage', $codes);
        self::assertContains('audit.read', $codes);
        self::assertContains('archive.read', $codes);
        self::assertContains('reports.read', $codes);
        self::assertContains('reports.export', $codes);
    }

    public function testPortalContextExcludesSuperadminFromClinicalPortals(): void
    {
        self::assertNotContains('superadmin', PortalContext::allowedRoles(PortalContext::PORTAL_CLINIC));
        self::assertNotContains('superadmin', PortalContext::allowedRoles(PortalContext::PORTAL_GUIDANCE));
        self::assertContains('superadmin', PortalContext::allowedRoles(PortalContext::PORTAL_MAIN));
        self::assertContains('superadmin', PortalContext::allowedRoles(PortalContext::PORTAL_BMG));
    }

    public function testExportAccessDeniesIdentifiedSurveyExportsToSuperadmin(): void
    {
        $actor = (new AuthenticatedUser())->forIdentity(1, 1);
        self::assertNotNull($actor);

        // Aggregate operational export remains allowed via explicit grants.
        ExportAccess::assertAllowed($actor, false);
        self::assertSame(['clinic', 'guidance', 'bmg'], ExportAccess::allowedUnits($actor));

        // Identified survey exports must be denied even if caller spoofs permissions.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(403);
        ExportAccess::assertAllowed($actor + ['permissions' => ['guidance.responses.read', 'reports.export']], true);
    }

    public function testReferralServiceAndPatientLookupDenySuperadmin(): void
    {
        $actor = (new AuthenticatedUser())->forIdentity(1, 1);
        self::assertNotNull($actor);

        $service = new ReferralService(db: $this->fixture);
        try {
            $service->authorize($actor, 'referrals.read');
            self::fail('Expected ReferralService::authorize() to reject superadmin.');
        } catch (RuntimeException $e) {
            self::assertSame(403, $e->getCode());
        }

        session()->set([
            'branch_id' => 1,
            'user' => ['id' => 1, 'branch_id' => 1, 'role' => 'superadmin', 'logged_in' => true],
            '_auth' => ['started_at' => time(), 'last_seen_at' => time(), 'version' => 1, 'session_id' => session_id()],
        ]);
        $uri = new SiteURI(config('App'), 'api/patients/search');
        $uri->setQuery('q=Student');
        $request = new IncomingRequest(config('App'), $uri, null, new UserAgent());
        $controller = new PatientLookupController();
        $controller->initController($request, service('response'), new \Psr\Log\NullLogger());
        self::assertSame(403, $controller->search()->getStatusCode());
    }
}
