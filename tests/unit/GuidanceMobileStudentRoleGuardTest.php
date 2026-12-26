<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Api\V1\GuidanceMobileController;
use App\Services\Api\ApiContext;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Services;
use ReflectionProperty;

/**
 * P1-4 regression test: mobile guidance self-service endpoints must reject
 * non-student roles (employee, clinic_staff, counsellor) with 403.
 */
final class GuidanceMobileStudentRoleGuardTest extends CIUnitTestCase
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

        $this->fixture->query('CREATE TABLE university_users (id INTEGER PRIMARY KEY, branch_id INTEGER, kind TEXT, deleted_at TEXT)');
        $this->fixture->table('university_users')->insertBatch([
            ['id' => 17, 'branch_id' => 1, 'kind' => 'student', 'deleted_at' => null],
            ['id' => 19, 'branch_id' => 1, 'kind' => 'employee', 'deleted_at' => null],
            ['id' => 4, 'branch_id' => 1, 'kind' => 'employee', 'deleted_at' => null],
            ['id' => 9, 'branch_id' => 1, 'kind' => 'employee', 'deleted_at' => null],
        ]);
    }

    protected function tearDown(): void
    {
        ApiContext::clear();
        $this->fixture?->close();
        (new ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances'))
            ->setValue(null, $this->savedConnections);
        Services::reset();
        parent::tearDown();
    }

    public function testNonStudentsAreDeniedWith403OnMobileGuidanceEndpoints(): void
    {
        $cases = [
            ['id' => 19, 'person_id' => 19, 'branch_id' => 1, 'role' => 'employee'],
            ['id' => 4, 'person_id' => 4, 'branch_id' => 1, 'role' => 'clinic_staff'],
            ['id' => 9, 'person_id' => 9, 'branch_id' => 1, 'role' => 'counsellor'],
            ['id' => 17, 'person_id' => 19, 'branch_id' => 1, 'role' => 'student'], // mismatched kind
        ];

        foreach ($cases as $identity) {
            ApiContext::set($identity + ['auth_version' => 1, 'permissions' => []], 'synthetic-token-hash');
            $uri = new SiteURI(config('App'), 'api/v1/guidance/dashboard');
            $request = new IncomingRequest(config('App'), $uri, null, new UserAgent());
            $controller = new GuidanceMobileController();
            $controller->initController($request, service('response'), new \Psr\Log\NullLogger());

            $res = $controller->dashboard();
            self::assertSame(403, $res->getStatusCode(), "Expected 403 for role={$identity['role']} person_id={$identity['person_id']}");
        }
    }
}
