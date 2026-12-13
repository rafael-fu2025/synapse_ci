<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Models\PersonModel;
use App\Models\UserModel;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceServiceEvaluationService;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\FreshDatabaseTestCase;
use Throwable;

/**
 * Guarded MySQLi rollback proof for GuidanceServiceEvaluationService::submitEvaluation().
 *
 * Parallel multi-connection race coverage lives in tests/_support/run-eval-race-test.py +
 * tests/_support/eval-token-race-worker.php.
 */
final class EvaluationAtomicConcurrencyTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private int $studentPersonId;
    private int $studentUserId;
    private int $providerUserId;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('MySQLi', $this->db->DBDriver);
        self::assertSame(
            HUMUS_FRESH_DATABASE_VERIFIED,
            $this->db->query('SELECT DATABASE() AS name')->getRowArray()['name'] ?? null
        );

        (new PermissionsAndRolesSeeder(config('Database'), $this->db))->run();
        CurrentBranch::set(1);

        $tag = bin2hex(random_bytes(5));
        $persons = new PersonModel($this->db);
        $users = new UserModel($this->db);

        $this->studentPersonId = (int) $persons->insert([
            'branch_id'  => 1,
            'kind'       => 'student',
            'mis_id'     => 'eval-race-stu-' . $tag,
            'first_name' => 'Eval',
            'last_name'  => 'Student',
        ]);
        $this->studentUserId = (int) $users->insert([
            'branch_id' => 1,
            'person_id' => $this->studentPersonId,
            'username'  => 'eval-race-stu-' . $tag,
            'role'      => 'student',
            'status'    => 'active',
        ]);

        $providerPersonId = (int) $persons->insert([
            'branch_id'  => 1,
            'kind'       => 'employee',
            'mis_id'     => 'eval-race-pro-' . $tag,
            'first_name' => 'Eval',
            'last_name'  => 'Provider',
        ]);
        $this->providerUserId = (int) $users->insert([
            'branch_id' => 1,
            'person_id' => $providerPersonId,
            'username'  => 'eval-race-pro-' . $tag,
            'role'      => 'counsellor',
            'status'    => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        parent::tearDown();
    }

    public function testFailedEvaluationInsertRollsBackTokenClaim(): void
    {
        $service = new GuidanceServiceEvaluationService(db: $this->db);
        $issued = $service->issueEvaluationToken(
            $this->studentPersonId,
            GuidanceServiceEvaluationService::TYPE_COUNSELING,
            $this->providerUserId,
            [],
            1
        );
        $rawToken = (string) $issued['token'];
        $tokenId = (int) $issued['token_id'];

        $trigger = 'reject_eval_insert_' . bin2hex(random_bytes(4));
        $this->db->query(
            "CREATE TRIGGER {$trigger} BEFORE INSERT ON guidance_service_evaluations FOR EACH ROW "
            . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic evaluation failure'"
        );

        try {
            try {
                $service->submitEvaluation(
                    $rawToken,
                    [
                        'visit_type'                     => 'walk_in',
                        'rating_goal_progress'           => 5,
                        'rating_overall_service'         => 5,
                        'rating_rapport'                 => 5,
                        'rating_understanding'           => 5,
                        'rating_confidentiality_comfort' => 5,
                        'recommend_service'              => true,
                    ],
                    1,
                    ['id' => $this->studentUserId, 'branch_id' => 1]
                );
                self::fail('Trigger should reject evaluation insert.');
            } catch (Throwable) {
                // Expected
            }
        } finally {
            $this->db->query("DROP TRIGGER IF EXISTS {$trigger}");
        }

        $tokenAfterFailure = $this->db->table('guidance_evaluation_tokens')
            ->where('id', $tokenId)
            ->get()
            ->getRowArray();

        self::assertSame(
            'issued',
            $tokenAfterFailure['status'] ?? null,
            'Token must stay issued when the evaluation insert fails and rolls back.'
        );

        $saved = $service->submitEvaluation(
            $rawToken,
            [
                'visit_type'                     => 'walk_in',
                'rating_goal_progress'           => 5,
                'rating_overall_service'         => 5,
                'rating_rapport'                 => 5,
                'rating_understanding'           => 5,
                'rating_confidentiality_comfort' => 5,
                'recommend_service'              => true,
            ],
            1,
            ['id' => $this->studentUserId, 'branch_id' => 1]
        );
        self::assertGreaterThan(0, (int) ($saved['evaluation_id'] ?? 0));
    }
}
