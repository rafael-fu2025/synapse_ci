<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\GuidanceMultipleIntelligenceController;
use App\Models\GuidanceMultipleIntelligenceAssignmentModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use DomainException;
use ReflectionMethod;
use RuntimeException;

/**
 * Executing coverage for the Phase 0.5 / Phase 0.3 fixes that are not reachable through a lightweight
 * HTTP harness.
 *
 * IMPORTANT — read the assertion types honestly:
 *  - The MI ownership guard is exercised BEHAVIOURALLY (reflection into the private guard, real DB rows).
 *  - The MI wiring, the SurveyController logging change, and the counselling_sessions table fix are
 *    covered by STATIC SOURCE ASSERTIONS. These execute and fail without the fix, but they prove the
 *    code shape, not end-to-end behaviour. End-to-end coverage for those paths needs the portal and
 *    issuance harnesses that are skipped under phpunit.dist.xml.
 */
final class GuidanceRegressionGuardTest extends CIUnitTestCase
{
    private BaseConnection $conn;
    /** @var array<string, array{env: mixed, server: mixed, getenv: string|false}> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->overrideEnv('COUNSELLING_KEY_VERSION', '1');
        $this->overrideEnv('COUNSELLING_KEY', str_repeat('ab', 32));
        $this->conn = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBDebug'  => true,
        ], false);

        $this->conn->query('CREATE TABLE guidance_mi_assignments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 1,
            person_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT "assigned",
            deleted_at TEXT NULL
        )');
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $orig) {
            if ($orig['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $orig['env'];
            }
            if ($orig['server'] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $orig['server'];
            }
            if ($orig['getenv'] === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $orig['getenv']);
            }
        }
        $this->savedEnv = [];

        parent::tearDown();
    }

    private function overrideEnv(string $key, ?string $value): void
    {
        if (!array_key_exists($key, $this->savedEnv)) {
            $this->savedEnv[$key] = [
                'env'    => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
        }
        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        } else {
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    private function guard(): ReflectionMethod
    {
        $method = new ReflectionMethod(GuidanceMultipleIntelligenceController::class, 'assertOwnMiAssignment');
        $method->setAccessible(true);

        return $method;
    }

    private function invokeGuard(int $assignmentId, array $actor, int $tenantId = 1): void
    {
        $controller = new GuidanceMultipleIntelligenceController(
            assignmentModel: new GuidanceMultipleIntelligenceAssignmentModel($this->conn)
        );

        $this->guard()->invoke($controller, $assignmentId, $actor, $tenantId);
    }

    public function testMiGuardAllowsTheAssignmentOwner(): void
    {
        $this->conn->table('guidance_mi_assignments')->insert([
            'id' => 10, 'tenant_id' => 1, 'person_id' => 101, 'status' => 'assigned',
        ]);

        $this->invokeGuard(10, ['id' => 5, 'person_id' => 101]);

        $this->addToAssertionCount(1);
    }

    public function testMiGuardRejectsAnActorWithoutPersonId(): void
    {
        $this->conn->table('guidance_mi_assignments')->insert([
            'id' => 11, 'tenant_id' => 1, 'person_id' => 101, 'status' => 'assigned',
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(403);

        $this->invokeGuard(11, ['id' => 5, 'person_id' => null]);
    }

    public function testMiGuardRejectsADifferentStudent(): void
    {
        $this->conn->table('guidance_mi_assignments')->insert([
            'id' => 12, 'tenant_id' => 1, 'person_id' => 101, 'status' => 'assigned',
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(403);

        $this->invokeGuard(12, ['id' => 5, 'person_id' => 202]);
    }

    public function testMiGuardRejectsAnUnknownAssignment(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(404);

        $this->invokeGuard(999, ['id' => 5, 'person_id' => 101]);
    }

    /** STATIC: proves both write paths actually call the guard. */
    public function testBothMiWritePathsCallTheOwnershipGuard(): void
    {
        $source = file_get_contents(APPPATH . 'Controllers/GuidanceMultipleIntelligenceController.php');
        self::assertIsString($source);

        $calls = substr_count($source, '$this->assertOwnMiAssignment(');
        self::assertGreaterThanOrEqual(
            2,
            $calls,
            'portalSaveDraft() and portalFinalize() must both enforce assignment ownership.'
        );
    }

    /** STATIC: the decrypted-response failure path must not log a stack trace. */
    public function testSurveyControllerDoesNotLogStackTraces(): void
    {
        $source = file_get_contents(APPPATH . 'Controllers/SurveyController.php');
        self::assertIsString($source);

        self::assertStringNotContainsString(
            'getTraceAsString',
            $source,
            'SurveyController must not log stack traces after decrypting survey responses.'
        );
    }

    /** STATIC: the issuance path must query the real counselling_sessions table. */
    public function testEvaluationIssuanceQueriesTheRealSessionsTable(): void
    {
        $source = file_get_contents(APPPATH . 'Controllers/GuidanceEvaluationController.php');
        self::assertIsString($source);

        self::assertStringNotContainsString(
            'guidance_sessions',
            $source,
            'guidance_sessions does not exist; the query must use counselling_sessions.'
        );
        self::assertStringContainsString(
            'counselling_sessions',
            $source,
            'The session ownership check must query counselling_sessions.'
        );
    }
}
