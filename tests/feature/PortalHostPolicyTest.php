<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Filters\PortalHostFilter;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\PortalContext;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\Services;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PortalHostPolicyTest extends CIUnitTestCase
{
    use FeatureTestTrait { setupRequest as private setupBaseRequest; }
    private string $httpHost = 'clinic.localhost';

    protected function setupRequest(string $method, ?string $path = null): IncomingRequest
    {
        $request = $this->setupBaseRequest($method, $path);
        $request->setGlobal('server', ['HTTP_HOST' => $this->httpHost . ':8080']);
        $request->getUri()->setHost($this->httpHost);
        $request->getUri()->setPort(8080);
        return $request;
    }
    protected function setUp(): void
    {
        parent::setUp();
        config('Database')->defaultGroup = 'tests';
        config('Database')->tests = ['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => 'host_', 'DBDebug' => true];
        $this->db = Database::connect();
        foreach ([
            'branches' => 'id INTEGER PRIMARY KEY, is_active INTEGER, deleted_at TEXT',
            'university_users' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, first_name TEXT, last_name TEXT, mis_id TEXT, email TEXT, deleted_at TEXT, program TEXT, year_level INTEGER, section TEXT, department TEXT, enrollment_type TEXT, is_graduating INTEGER, position TEXT, employment_status TEXT, is_teaching INTEGER, blood_type TEXT, allergies TEXT, chronic_conditions TEXT, medical_history_notes TEXT, surgical_history TEXT, immunization_notes TEXT, family_history TEXT, emergency_contact_name TEXT, emergency_contact_phone TEXT, emergency_contact_relationship TEXT',
            'employee_profiles' => 'person_id INTEGER, branch_id INTEGER, is_teaching INTEGER',
            'user_accounts' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER, username TEXT, email TEXT, role TEXT, status TEXT, auth_version INTEGER DEFAULT 1, password_hash TEXT, last_login_at TEXT, updated_at TEXT, deleted_at TEXT',
            'permissions' => 'id INTEGER PRIMARY KEY, code TEXT, name TEXT, module TEXT',
            'role_permissions' => 'role TEXT, permission_id INTEGER',
        ] as $table => $columns) $this->db->query('CREATE TABLE host_' . $table . ' (' . $columns . ')');
        $this->db->table('branches')->insert(['id' => 1, 'is_active' => 1]);
        $hash = password_hash('fixture-password', PASSWORD_DEFAULT);
        foreach (PortalContext::allowedRoles('main') as $i => $role) {
            $id = $i + 1;
            $this->db->table('university_users')->insert(['id' => $id, 'branch_id' => 1, 'first_name' => 'Test', 'last_name' => $role, 'mis_id' => 'FIXTURE-' . $id]);
            $this->db->table('user_accounts')->insert(['id' => $id, 'branch_id' => 1, 'person_id' => $id, 'username' => $role, 'role' => $role, 'status' => 'active', 'password_hash' => $hash]);
        }
        (new PermissionsAndRolesSeeder(config('Database')))->run();
        config('App')->baseURL = 'http://localhost:8080/base/';
        config('App')->indexPage = 'index.php';
        helper(['url', 'form']);
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        foreach (['request', 'uri', 'response', 'redirectresponse', 'renderer'] as $name) Services::resetSingle($name);
        unset($_SERVER['HTTP_HOST']);
        $this->db->close();
        parent::tearDown();
    }

    private function request(string $host, string $path, string $method = 'GET', bool $json = false): IncomingRequest
    {
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        Services::resetSingle('renderer');
        $uri = new SiteURI(config('App'), $path);
        $uri->setHost($host);
        $uri->setPort(8080);
        $request = new IncomingRequest(config('App'), $uri, null, new UserAgent());
        $request->setMethod($method);
        $_SERVER['HTTP_HOST'] = $host . ':8080';
        $request->setGlobal('server', ['HTTP_HOST' => $host . ':8080']);
        if ($json) $request->setHeader('Accept', 'application/json');
        $request->setGlobal('get', []);
        Services::injectMock('request', $request);
        Services::injectMock('uri', $uri);
        return $request;
    }

    private function signIn(string $role): void
    {
        $user = $this->db->table('user_accounts')->where('username', $role)->get()->getRowArray();
        session()->set(['branch_id' => 1, 'user' => ['id' => (int) $user['id'], 'branch_id' => 1, 'role' => 'superadmin', 'permissions' => ['*'], 'logged_in' => true],
            '_auth' => ['started_at' => time(), 'last_seen_at' => time(), 'version' => 1, 'session_id' => session_id()]]);
    }

    public static function roleHosts(): iterable
    {
        foreach (['superadmin', 'clinic_admin', 'clinic_staff', 'guidance_admin', 'guidance_supervisor', 'counsellor', 'bmg_admin', 'facilities_op', 'audit_reader', 'report_viewer', 'student', 'employee'] as $role) {
            foreach (['synapse.localhost' => ['main', 'portal'], 'clinic.localhost' => ['clinic', 'clinic/teams'], 'guidance.localhost' => ['guidance', 'guidance/teams'], 'bmg.localhost' => ['bmg', 'facilities/teams']] as $host => [$portal, $path]) {
                yield $role . '@' . $host => [$role, $host, $portal, $path];
            }
        }
    }

    #[DataProvider('roleHosts')]
    public function testRoleAndHostMatrix(string $role, string $host, string $portal, string $path): void
    {
        $this->signIn($role);
        $request = $this->request($host, $path, 'GET', true);
        $this->assertSame($portal, PortalContext::hostPortal());
        $result = (new PortalHostFilter())->before($request);
        if (PortalContext::isRolePermitted($role, $portal)) $this->assertNull($result);
        else {
            $this->assertSame(403, $result->getStatusCode());
            $this->assertSame('This account cannot use this workstation.', json_decode($result->getBody(), true)['message']);
        }
        $this->assertSame($role, session('user')['role'], 'Cached superadmin role must be replaced');
        $html = view('partials/sidebar');
        foreach (['clinic' => 'Clinic Workstation', 'guidance' => 'Guidance Workstation', 'bmg' => 'Facilities (BMG)'] as $workspace => $heading) {
            if ($workspace === $portal && PortalContext::isRolePermitted($role, $workspace)) $this->assertStringContainsString($heading, $html);
            else $this->assertStringNotContainsString($heading, $html);
        }
    }

    public function testCrossHostGetRedirectsOnlyToConfiguredDestinationAndPreservesPath(): void
    {
        $this->signIn('superadmin');
        $request = $this->request('clinic.localhost', 'guidance/teams');
        $request->setGlobal('get', ['mine' => '1', 'q' => '//evil.invalid']);
        $result = (new PortalHostFilter())->before($request);
        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame('http://guidance.localhost:8080/base/index.php/guidance/teams?mine=1&q=%2F%2Fevil.invalid', $result->getHeaderLine('Location'));
        $this->assertStringContainsString('no-store', $result->getHeaderLine('Cache-Control'));
    }

    public function testCrossHostMutationsAndAjaxAreDeniedWithoutRedirect(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'GET'] as $method) {
            $this->signIn('superadmin');
            $request = $this->request('clinic.localhost', 'guidance/teams/store', $method, true);
            $result = (new PortalHostFilter())->before($request);
            $this->assertSame(403, $result->getStatusCode());
            $this->assertSame('', $result->getHeaderLine('Location'));
            $this->assertSame('http://guidance.localhost:8080/base/index.php/guidance/teams/store', json_decode($result->getBody(), true)['portal_url']);
        }
    }

    public function testOwnRoleCannotRedirectIntoUnauthorizedOtherDepartment(): void
    {
        $this->signIn('clinic_staff');
        $request = $this->request('clinic.localhost', 'guidance/teams');
        $result = (new PortalHostFilter())->before($request);
        $this->assertSame(403, $result->getStatusCode());
        $this->assertSame('', $result->getHeaderLine('Location'));
    }

    public function testMainHostDepartmentGetUsesCanonicalHostButPlainLocalhostKeepsPathMode(): void
    {
        $this->signIn('clinic_staff');
        $request = $this->request('synapse.localhost', 'clinic/teams');
        $result = (new PortalHostFilter())->before($request);
        $this->assertSame('http://clinic.localhost:8080/base/index.php/clinic/teams', $result->getHeaderLine('Location'));
        $request = $this->request('localhost', 'clinic/teams', 'POST', true);
        $this->assertNull((new PortalHostFilter())->before($request));
        $this->assertNull(PortalContext::hostPortal());
        $this->assertSame('clinic', PortalContext::current());
        $this->assertSame('http://localhost:8080/base/index.php/clinic', PortalContext::landing('clinic_staff'));
    }

    public function testStudentRootAndLoginOnClinicHostShowNoticeNotRedirectBounce(): void
    {
        $this->signIn('student');
        $request = $this->request('clinic.localhost', '');
        $result = (new PortalHostFilter())->before($request);
        $this->assertSame(403, $result->getStatusCode());
        $this->assertStringContainsString('http://synapse.localhost:8080/base/index.php/portal', $result->getBody());
        $this->assertSame('', $result->getHeaderLine('Location'));
        $this->request('clinic.localhost', 'auth/login');
        $controller = new AuthController();
        $controller->initController(service('request'), service('response'), service('logger'));
        $this->assertSame(403, $controller->login()->getStatusCode());
        $controller = new DashboardController();
        $controller->initController(service('request'), service('response'), service('logger'));
        $this->assertSame(403, $controller->index()->getStatusCode());
    }

    public static function loginDestinations(): iterable
    {
        yield 'clinic employee on main' => ['synapse.localhost', 'clinic_staff', 'portal'];
        yield 'guidance employee on main' => ['synapse.localhost', 'counsellor', 'portal'];
        yield 'facilities employee on main' => ['synapse.localhost', 'facilities_op', 'portal'];
        yield 'clinic workstation' => ['clinic.localhost', 'clinic_admin', 'clinic'];
        yield 'facilities alias' => ['facilities.localhost', 'bmg_admin', 'facilities/dashboard'];
        yield 'path fallback' => ['localhost', 'clinic_staff', 'clinic'];
        yield 'main administrator' => ['synapse.localhost', 'superadmin', 'dashboard'];
        yield 'main employee' => ['synapse.localhost', 'employee', 'portal'];
        yield 'main student' => ['synapse.localhost', 'student', 'portal'];
    }

    #[DataProvider('loginDestinations')]
    public function testSuccessfulLoginFinishesOnItsOwnOrigin(string $host, string $role, string $path): void
    {
        CurrentBranch::set(1);
        session()->set('branch_id', 1);
        $request = $this->request($host, 'auth/login', 'POST');
        $request->setGlobal('post', ['identifier' => $role, 'password' => 'fixture-password', 'privacy_accepted' => '1']);
        $controller = new AuthController();
        $controller->initController($request, service('response'), service('logger'));
        $result = $controller->attemptLogin();
        $this->assertSame('http://' . $host . ':8080/base/index.php/' . $path, $result->getHeaderLine('Location'));
        $this->assertSame($role, session('user')['role']);
        $this->assertStringContainsString('no-store', $result->getHeaderLine('Cache-Control'));
        $this->assertSame('', config('Cookie')->domain);
    }

    public function testWrongHostSuccessfulPasswordDoesNotLeaveAuthenticatedSession(): void
    {
        CurrentBranch::set(1);
        session()->set('branch_id', 1);
        $request = $this->request('clinic.localhost', 'auth/login', 'POST');
        $request->setGlobal('post', ['identifier' => 'student', 'password' => 'fixture-password', 'privacy_accepted' => '1']);
        $controller = new AuthController();
        $controller->initController($request, service('response'), service('logger'));
        $result = $controller->attemptLogin();
        $this->assertSame(403, $result->getStatusCode());
        $this->assertNull(session('user'));
        $this->assertNull(session('_auth'));
        $this->assertStringNotContainsString('fixture-password', $result->getBody());
    }

    public function testActualRoutesRunHostFilterBeforeCrossWorkspaceController(): void
    {
        config('App')->baseURL = 'http://localhost:8080/';
        foreach ([['clinic.localhost', 'guidance/teams/store'], ['synapse.localhost', 'clinic/teams/store']] as [$host, $path]) {
            $this->httpHost = $host;
            $this->signIn('superadmin');
            $identity = ['branch_id' => session('branch_id'), 'user' => session('user'), '_auth' => session('_auth')];
            $hash = service('security')->generateHash();
            service('superglobals')->setCookie(config('Cookie')->prefix . config('Security')->cookieName, $hash);
            Services::resetSingle('security');
            $result = $this->withSession($identity)->withHeaders(['Accept' => 'application/json'])
                ->post($path, [config('Security')->tokenName => $hash, 'title' => 'Must not be stored']);
            $result->assertStatus(403);
            $this->assertStringContainsString('Requests are not forwarded between hosts.', $result->getBody());
            $this->assertStringContainsString('portal_url', $result->getBody());
        }
        $this->httpHost = 'clinic.localhost';
        $this->signIn('superadmin');
        $result = $this->withSession(['branch_id' => session('branch_id'), 'user' => session('user'), '_auth' => session('_auth')])
            ->withHeaders(['Accept' => 'text/html'])->get('guidance/teams');
        $result->assertStatus(302);
        $this->assertSame('http://guidance.localhost:8080/index.php/guidance/teams', $result->response()->getHeaderLine('Location'));
    }

    public function testUnsafeDestinationStringsAreRejected(): void
    {
        $this->request('clinic.localhost', 'clinic/teams');
        foreach (['//attacker.invalid', 'https://attacker.invalid', "portal\r\nInjected: value", '\\attacker'] as $path) {
            try {
                PortalContext::urlFor('main', $path);
                $this->fail('Unsafe destination was accepted');
            } catch (\InvalidArgumentException) { $this->addToAssertionCount(1); }
        }
    }

    public function testAliasesExplicitHostsAndNoParentDomainCookie(): void
    {
        $this->request('facilities.localhost', 'facilities/teams');
        $this->assertSame('bmg', PortalContext::hostPortal());
        $this->assertSame('http://bmg.localhost:8080/base/index.php/facilities/dashboard', PortalContext::landing('facilities_op'));
        $this->request('clinic.foundationu.com', 'clinic/teams');
        $this->assertSame('http://guidance.foundationu.com:8080/base/index.php/guidance', PortalContext::urlFor('guidance', 'guidance'));
        $this->request('clinic.attacker.invalid', 'portal');
        $this->assertNull(PortalContext::hostPortal());
        $this->assertSame('main', PortalContext::current());
        $this->assertSame('', config('Cookie')->domain, 'This feature must not widen session cookie scope');
        $this->assertSame('main', PortalContext::routePortal('portal/appointments/clinic/create'));
        $this->assertNull(PortalContext::routePortal('clinicish'));
    }

    public function testStaffHostAllowsStudentLoginMatrixAndSkipsStudentMisEndpoint(): void
    {
        $this->request('synapse.localhost', 'auth/login');
        $this->assertTrue(PortalContext::allowsStudentLogin());
        $this->request('localhost', 'auth/login');
        $this->assertTrue(PortalContext::allowsStudentLogin());
        foreach (['clinic.localhost', 'guidance.localhost', 'bmg.localhost', 'facilities.localhost'] as $staffHost) {
            $this->request($staffHost, 'auth/login');
            $this->assertFalse(PortalContext::allowsStudentLogin(), $staffHost . ' must not allow student login');
        }

        // Verify AuthController skips studentLogin() completely on clinic.localhost.
        CurrentBranch::set(1);
        session()->set('branch_id', 1);
        $this->db->query('ALTER TABLE host_university_users ADD COLUMN kind TEXT');
        $this->db->query('ALTER TABLE host_university_users ADD COLUMN middle_name TEXT');
        $this->db->query('ALTER TABLE host_university_users ADD COLUMN mis_synced_at TEXT');
        $this->db->query('ALTER TABLE host_university_users ADD COLUMN mis_payload_hash TEXT');
        $this->db->query('ALTER TABLE host_university_users ADD COLUMN created_at TEXT');
        $this->db->query('ALTER TABLE host_university_users ADD COLUMN updated_at TEXT');
        $this->db->query('DROP TABLE host_employee_profiles');
        $this->db->query('CREATE TABLE host_employee_profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER, branch_id INTEGER, department TEXT, position TEXT, employment_status TEXT, is_teaching INTEGER, created_at TEXT, updated_at TEXT)');
        $this->db->query('ALTER TABLE host_user_accounts ADD COLUMN created_at TEXT');

        $staffUser = $this->db->table('user_accounts')->where('role', 'clinic_staff')->get()->getRowArray();
        $this->db->table('university_users')->where('id', $staffUser['person_id'])->update(['kind' => 'employee', 'mis_id' => 'MIS-CLINIC-03']);
        $this->db->table('user_accounts')->where('id', $staffUser['id'])->update(['password_hash' => null, 'username' => 'MIS-CLINIC-03']);

        $client = $this->createMock(\App\Integrations\Mis\MisClientInterface::class);
        $client->expects($this->never())->method('studentLogin');
        $client->expects($this->once())->method('employeeLogin')
            ->with('MIS-CLINIC-03', 'mis-secret')
            ->willReturn([
                'data' => [
                    'employee_id' => 'MIS-CLINIC-03',
                    'first_name'  => 'Test',
                    'last_name'   => 'Clinician',
                ],
            ]);
        Services::injectMock('misClient', $client);

        try {
            $request = $this->request('clinic.localhost', 'auth/login', 'POST');
            $request->setGlobal('post', ['identifier' => 'MIS-CLINIC-03', 'password' => 'mis-secret', 'privacy_accepted' => '1']);
            $controller = new AuthController();
            $controller->initController($request, service('response'), service('logger'));
            $result = $controller->attemptLogin();
            $this->assertSame('http://clinic.localhost:8080/base/index.php/clinic', $result->getHeaderLine('Location'));
            $this->assertSame('clinic_staff', session('user')['role']);
        } finally {
            Services::resetSingle('misClient');
        }
    }

    public function testEmptySubmissionFlashesPortalAwareFieldErrors(): void
    {
        foreach ([
            ['synapse.localhost', 'Please enter your student or employee ID number and password.', 'Enter your student or employee ID number.'],
            ['clinic.localhost', 'Please enter your employee ID number and password.', 'Enter your employee ID number.'],
        ] as [$host, $expectedError, $expectedField]) {
            session()->remove(['error', 'auth_field_errors']);
            $request = $this->request($host, 'auth/login', 'POST');
            $request->setGlobal('post', ['identifier' => '', 'password' => '']);
            $controller = new AuthController();
            $controller->initController($request, service('response'), service('logger'));
            $controller->attemptLogin();
            $this->assertSame($expectedError, session()->getFlashdata('error'));
            $this->assertSame([
                'identifier'       => $expectedField,
                'password'         => 'Enter your password.',
                'privacy_accepted' => 'Please read and agree to the Data Privacy Policy before signing in.',
            ], session()->getFlashdata('auth_field_errors'));
        }
    }
}
