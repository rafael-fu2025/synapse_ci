<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\AdminProfileCardLogoController;
use App\Controllers\Api\V1\BrandingApiController;
use App\Controllers\Api\V1\MeController;
use App\Services\Api\ApiContext;
use App\Services\AuthenticatedUser;
use App\Services\Branding\ProfileCardLogoService;
use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\ProfileCardLogo as ProfileCardLogoConfig;
use Config\Services;
use ReflectionProperty;

final class ProfileCardLogoHttpTest extends CIUnitTestCase
{
    private BaseConnection $sqlite;
    private array $savedConnections = [];
    private string $tempDir;
    private string $savedStoreRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/synapse-card-http-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);

        $config = config(ProfileCardLogoConfig::class);
        $this->savedStoreRoot = $config->storeRoot;
        $config->storeRoot = $this->tempDir . '/store';

        $this->sqlite = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);

        $instances = new ReflectionProperty(Database::class, 'instances');
        $this->savedConnections = $instances->getValue();
        $instances->setValue(null, ['tests' => $this->sqlite, 'default' => $this->sqlite]);

        $this->sqlite->query('CREATE TABLE branches (
            id INTEGER PRIMARY KEY, slug TEXT NOT NULL, name TEXT NOT NULL,
            is_active INTEGER NOT NULL, deleted_at TEXT NULL
        )');
        $this->sqlite->query('CREATE TABLE university_users (
            id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, kind TEXT NOT NULL,
            mis_id TEXT NULL, first_name TEXT NOT NULL, last_name TEXT NOT NULL,
            email TEXT NULL, deleted_at TEXT NULL
        )');
        $this->sqlite->query('CREATE TABLE employee_profiles (
            id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, person_id INTEGER NOT NULL,
            is_teaching INTEGER NOT NULL DEFAULT 0
        )');
        $this->sqlite->query('CREATE TABLE user_accounts (
            id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, person_id INTEGER NULL,
            username TEXT NOT NULL, email TEXT NULL, role TEXT NOT NULL,
            status TEXT NOT NULL, auth_version INTEGER NOT NULL DEFAULT 1, deleted_at TEXT NULL
        )');
        $this->sqlite->query('CREATE TABLE permissions (
            id INTEGER PRIMARY KEY, code TEXT NOT NULL
        )');
        $this->sqlite->query('CREATE TABLE role_permissions (
            role TEXT NOT NULL, permission_id INTEGER NOT NULL
        )');
        $this->sqlite->query('CREATE TABLE portal_card_branding (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL UNIQUE,
            asset_file TEXT NULL,
            mime_type TEXT NULL,
            width INTEGER NULL,
            height INTEGER NULL,
            content_hash TEXT NULL,
            school_year_label TEXT NULL,
            updated_by_user_id INTEGER NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');

        $this->sqlite->table('branches')->insert([
            'id' => 1, 'slug' => 'fu_main', 'name' => 'Foundation University', 'is_active' => 1, 'deleted_at' => null,
        ]);
        $this->sqlite->table('university_users')->insertBatch([
            ['id' => 20, 'branch_id' => 1, 'kind' => 'employee', 'mis_id' => 'EMP-1', 'first_name' => 'Clinic', 'last_name' => 'Admin', 'email' => 'clinic@foundationu.com', 'deleted_at' => null],
            ['id' => 21, 'branch_id' => 1, 'kind' => 'student', 'mis_id' => 'STU-1', 'first_name' => 'Juan', 'last_name' => 'Cruz', 'email' => 'juan@foundationu.com', 'deleted_at' => null],
        ]);
        $this->sqlite->table('user_accounts')->insertBatch([
            ['id' => 10, 'branch_id' => 1, 'person_id' => null, 'username' => 'superadmin', 'email' => 'sa@foundationu.com', 'role' => 'superadmin', 'status' => 'active', 'auth_version' => 1, 'deleted_at' => null],
            ['id' => 11, 'branch_id' => 1, 'person_id' => 20, 'username' => 'clinic_admin', 'email' => 'clinic@foundationu.com', 'role' => 'clinic_admin', 'status' => 'active', 'auth_version' => 1, 'deleted_at' => null],
            ['id' => 12, 'branch_id' => 1, 'person_id' => 21, 'username' => 'student_user', 'email' => 'juan@foundationu.com', 'role' => 'student', 'status' => 'active', 'auth_version' => 1, 'deleted_at' => null],
        ]);
        $this->sqlite->table('permissions')->insertBatch([
            ['id' => 1, 'code' => 'rbac.manage'],
            ['id' => 2, 'code' => 'portal.records.read'],
        ]);
        $this->sqlite->table('role_permissions')->insertBatch([
            ['role' => 'superadmin', 'permission_id' => 1],
            ['role' => 'clinic_admin', 'permission_id' => 1],
            ['role' => 'student', 'permission_id' => 2],
        ]);

        CurrentBranch::set(1);
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        ApiContext::clear();
        CurrentBranch::reset();

        $config = config(ProfileCardLogoConfig::class);
        $config->storeRoot = $this->savedStoreRoot;

        (new ReflectionProperty(Database::class, 'instances'))->setValue(null, $this->savedConnections);
        $this->sqlite->close();

        if (is_dir($this->tempDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    private function setSessionUser(int $userId): void
    {
        $now = time();
        session()->set([
            'branch_id' => 1,
            'user' => [
                'id'        => $userId,
                'branch_id' => 1,
                'logged_in' => true,
            ],
            '_auth' => [
                'started_at'   => $now - 10,
                'last_seen_at' => $now - 5,
                'version'      => 1,
                'session_id'   => session_id(),
            ],
        ]);
    }

    private function initController(object $controller, string $path, string $method = 'GET'): void
    {
        $app = config(App::class);
        $request = new IncomingRequest($app, new SiteURI($app, $path), null, new UserAgent());
        $request->setMethod($method);
        $response = new Response($app);
        $controller->initController($request, $response, Services::logger());
    }

    public function testBrandingRoutesAreRegistered(): void
    {
        $routes = Services::routes();
        $routes->loadRoutes();

        $getRoutes = $routes->getRoutes('GET');
        $postRoutes = $routes->getRoutes('POST');

        $this->assertArrayHasKey('admin/branding/profile-card', $getRoutes);
        $this->assertArrayHasKey('admin/branding/profile-card/upload', $postRoutes);
        $this->assertArrayHasKey('admin/branding/profile-card/reset', $postRoutes);
        $this->assertArrayHasKey('portal/profile-card-logo', $getRoutes);
        $this->assertArrayHasKey('api/v1/branding/profile-card-logo', $getRoutes);
        $this->assertArrayHasKey('api/v1/branding/profile-card-logo/meta', $getRoutes);
        $this->assertContains('api_auth', $routes->getFiltersForRoute('api/v1/branding/profile-card-logo', 'GET'));
        $this->assertContains('api_auth', $routes->getFiltersForRoute('api/v1/branding/profile-card-logo/meta', 'GET'));
    }

    public function testWebManagementPageRequiresSuperadmin(): void
    {
        // Clinic admin (even with rbac.manage) is denied.
        $this->setSessionUser(11);
        $controller = new AdminProfileCardLogoController();
        $this->initController($controller, 'admin/branding/profile-card');
        $denied = $controller->index();
        $this->assertSame(302, $denied->getStatusCode());

        // Superadmin is allowed.
        $this->setSessionUser(10);
        $controller2 = new AdminProfileCardLogoController();
        $this->initController($controller2, 'admin/branding/profile-card');
        $allowed = $controller2->index();
        $this->assertIsString($allowed);
        $this->assertStringContainsString('Yearly Student &amp; Employee Profile Card Logo', $allowed);
        $this->assertStringContainsString('portal-profile-card', $allowed);
    }

    public function testWebAndMobileApiServeDefaultAndCustomLogosAndExposeBrandingInMe(): void
    {
        // 1. Default via mobile API (/me + /branding/profile-card-logo/meta + bytes)
        $studentIdentity = [
            'id'              => 12,
            'person_id'       => 21,
            'branch_id'       => 1,
            'username'        => 'student_user',
            'email'           => 'juan@foundationu.com',
            'name'            => 'Juan Cruz',
            'avatar_initials' => 'JC',
            'identifier'      => 'STU-1',
            'role'            => 'student',
            'is_teaching'     => false,
            'permissions'     => ['portal.records.read'],
        ];
        ApiContext::set($studentIdentity, hash('sha256', 'fixture-bearer-token'));

        $meController = new MeController();
        $this->initController($meController, 'api/v1/me');
        $meResp = $meController->show();
        $this->assertSame(200, $meResp->getStatusCode());
        $meJson = json_decode((string) $meResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($meJson['branding']['profile_card_logo']['is_default']);
        $this->assertSame('api/v1/branding/profile-card-logo', $meJson['branding']['profile_card_logo']['url']);

        $apiController = new BrandingApiController();
        $this->initController($apiController, 'api/v1/branding/profile-card-logo/meta');
        $metaResp = $apiController->profileCardLogoMeta();
        $this->assertSame(200, $metaResp->getStatusCode());
        $metaJson = json_decode((string) $metaResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($metaJson['data']['is_default']);

        $apiController2 = new BrandingApiController();
        $this->initController($apiController2, 'api/v1/branding/profile-card-logo');
        $bytesResp = $apiController2->profileCardLogo();
        $this->assertSame(200, $bytesResp->getStatusCode());
        $this->assertSame('image/svg+xml', $bytesResp->getHeaderLine('Content-Type'));
        $this->assertSame('nosniff', $bytesResp->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', $bytesResp->getHeaderLine('Content-Security-Policy'));
        $this->assertStringContainsString('<svg', (string) $bytesResp->getBody());

        // 2. Superadmin uploads a custom SVG logo
        $svgPath = $this->tempDir . '/levin8.svg';
        file_put_contents($svgPath, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 200"><rect width="320" height="200" fill="white"/></svg>');
        $upload = $this->createMock(UploadedFile::class);
        $upload->method('isValid')->willReturn(true);
        $upload->method('hasMoved')->willReturn(false);
        $upload->method('getTempName')->willReturn($svgPath);
        $upload->method('getClientName')->willReturn('levin8.svg');

        $service = new ProfileCardLogoService($this->sqlite);
        $uploaded = $service->upload($upload, 'AY 2026-2027 · Levin 8', ['id' => 10, 'branch_id' => 1, 'role' => 'superadmin']);
        $this->assertFalse($uploaded['is_default']);

        // 3. Mobile API reflects the new custom logo metadata and sanitized bytes
        $apiController3 = new BrandingApiController();
        $this->initController($apiController3, 'api/v1/branding/profile-card-logo/meta');
        $customMeta = json_decode((string) $apiController3->profileCardLogoMeta()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($customMeta['data']['is_default']);
        $this->assertSame(320, $customMeta['data']['width']);
        $this->assertSame(200, $customMeta['data']['height']);
        $this->assertSame('AY 2026-2027 · Levin 8', $customMeta['data']['school_year_label']);

        $meController2 = new MeController();
        $this->initController($meController2, 'api/v1/me');
        $meJson2 = json_decode((string) $meController2->show()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($meJson2['branding']['profile_card_logo']['is_default']);
        $this->assertSame('AY 2026-2027 · Levin 8', $meJson2['branding']['profile_card_logo']['school_year_label']);

        // 4. Web portal endpoint serves the custom logo for signed-in student
        $this->setSessionUser(12);
        $webController = new AdminProfileCardLogoController();
        $this->initController($webController, 'portal/profile-card-logo');
        $webResp = $webController->show();
        $this->assertSame(200, $webResp->getStatusCode());
        $this->assertSame('image/svg+xml', $webResp->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('viewBox="0 0 320 200"', (string) $webResp->getBody());
    }
}
