<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Models\PersonModel;
use App\Models\UserModel;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\Database\SchemaCapabilities;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\FreshDatabaseTestCase;

/**
 * Query-budget and fail-closed contract for student identity refresh (`AuthenticatedUser::forIdentity`).
 *
 * Previously, every student auth refresh queried `employee_profiles`, re-queried `user_accounts` and
 * `university_users` inside `StudentInternService::reconcileForUser()`, issued an `UPDATE` on
 * `student_intern_placements` even when the student had zero placements, and probed `tableExists()`
 * without cross-request caching (~12 queries including a write on every HTTP request).
 *
 * With SchemaCapabilities + preloaded actor rows + read-only fast-path:
 * - Warm steady-state `forIdentity()` for an ordinary student executes <= 5 SELECT queries,
 *   zero write queries, and zero metadata/INFORMATION_SCHEMA probes.
 * - A student holding an intern role with no active placement still fails closed back to `student`.
 */
final class StudentAuthQueryBudgetTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        parent::setUp();
        CurrentBranch::set(1);
        SchemaCapabilities::invalidate();
        (new PermissionsAndRolesSeeder(config('Database'), $this->db))->run();
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        SchemaCapabilities::invalidate();
        CurrentBranch::reset();
        parent::tearDown();
    }

    /** @return array{user_id: int, person_id: int} */
    private function createStudent(string $role = 'student'): array
    {
        $unique = uniqid('stu_auth_');
        $personId = (int) (new PersonModel($this->db))->insert([
            'branch_id'  => 1,
            'kind'       => 'student',
            'mis_id'     => $unique,
            'first_name' => 'Budget',
            'last_name'  => 'Student',
        ]);
        self::assertGreaterThan(0, $personId);

        $userId = (int) (new UserModel($this->db))->insert([
            'branch_id' => 1,
            'person_id' => $personId,
            'username'  => $unique,
            'role'      => $role,
            'status'    => 'active',
        ]);
        self::assertGreaterThan(0, $userId);

        return ['user_id' => $userId, 'person_id' => $personId];
    }

    public function testStudentIdentityRefreshStaysWithinFiveReadOnlyQueries(): void
    {
        $student = $this->createStudent('student');
        $auth = new AuthenticatedUser();

        // Warm SchemaCapabilities on the persistent schema once (simulating an already-warm worker/cache).
        self::assertNotNull($auth->forIdentity($student['user_id'], 1));

        // Reset BaseConnection's per-request $dataCache without clearing SchemaCapabilities' shared cache
        // to simulate a brand-new HTTP request hitting warm SchemaCapabilities.
        $this->db->resetDataCache();

        $queries = [];
        $listener = static function ($query) use (&$queries): void {
            $queries[] = $query->getQuery();
        };
        Events::on('DBQuery', $listener);
        try {
            $identity = $auth->forIdentity($student['user_id'], 1);
        } finally {
            Events::removeListener('DBQuery', $listener);
        }

        self::assertNotNull($identity);
        self::assertSame('student', $identity['role']);
        self::assertFalse($identity['is_teaching']);
        self::assertNull($identity['intern_placement']);

        // Exclude the single `migrations` signature check per cold connection if present; verify 0 schema probes and 0 writes.
        $writes = array_values(array_filter($queries, static fn (string $sql): bool => preg_match('/^\s*(?:INSERT|UPDATE|DELETE)\b/i', $sql) === 1));
        self::assertSame([], $writes, 'Ordinary student auth refresh must never issue writes: ' . implode(' | ', $writes));

        $schemaProbes = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => stripos($sql, 'INFORMATION_SCHEMA') !== false || stripos($sql, 'SHOW ') !== false
        ));
        self::assertSame([], $schemaProbes, 'Warm SchemaCapabilities must emit 0 INFORMATION_SCHEMA/SHOW probes: ' . implode(' | ', $schemaProbes));

        $appQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => stripos($sql, 'FROM `migrations`') === false
        ));
        self::assertLessThanOrEqual(
            5,
            count($appQueries),
            'Student auth query budget exceeded (<= 5 expected, got ' . count($appQueries) . '): ' . implode(' | ', $appQueries)
        );
    }

    public function testInternWithoutPlacementStillFailsClosedDespiteFastPath(): void
    {
        $intern = $this->createStudent('clinic_intern');

        $identity = (new AuthenticatedUser())->forIdentity($intern['user_id'], 1);

        self::assertNotNull($identity);
        self::assertSame('student', $identity['role'], 'Intern role without active placement must still revert to student.');
        self::assertNull($identity['intern_placement']);
    }
}
