<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Guidance\GuidanceEvaluationDispatchService;
use App\Services\Guidance\GuidanceServiceEvaluationService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

final class GuidanceEvaluationDispatchTest extends CIUnitTestCase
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

        $this->conn->query('CREATE TABLE people (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 1,
            first_name TEXT NOT NULL,
            last_name TEXT NOT NULL,
            email TEXT NULL
        )');

        $this->conn->query('CREATE TABLE guidance_evaluation_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 1,
            episode_id INTEGER NULL,
            session_id INTEGER NULL,
            appointment_id INTEGER NULL,
            person_id INTEGER NULL,
            evaluation_type TEXT NOT NULL,
            provider_user_id INTEGER NOT NULL,
            eligibility_hmac TEXT NOT NULL,
            token_hash TEXT NOT NULL,
            encrypted_token TEXT NULL,
            status TEXT NOT NULL DEFAULT "issued",
            issued_at TEXT NOT NULL,
            email_sent_at TEXT NULL,
            redeemed_at TEXT NULL,
            expires_at TEXT NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL
        )');

        $this->conn->query('CREATE TABLE guidance_service_evaluations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 1,
            evaluation_type TEXT NOT NULL,
            form_code TEXT NOT NULL,
            provider_user_id INTEGER NOT NULL,
            academic_term TEXT NULL,
            academic_year TEXT NULL,
            visit_type TEXT NOT NULL,
            ratings_json TEXT NOT NULL,
            boolean_response INTEGER NOT NULL,
            comments_cipher TEXT NULL,
            comment_moderation_status TEXT NOT NULL DEFAULT "pending_review",
            moderated_by_user_id INTEGER NULL,
            moderated_at TEXT NULL,
            submitted_date TEXT NOT NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL
        )');

        $this->conn->table('people')->insert([
            'id'         => 101,
            'tenant_id'  => 1,
            'first_name' => 'Maria',
            'last_name'  => 'Santos',
            'email'      => 'maria.santos@foundationu.com',
        ]);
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

    public function testDispatchIssuesOneClickLinkSendsEmailAndWipesCipherOnRedemption(): void
    {
        $sentEmails = [];
        $evalService = new GuidanceServiceEvaluationService(db: $this->conn);
        $dispatch = new GuidanceEvaluationDispatchService(
            db: $this->conn,
            evaluationService: $evalService,
            mailer: static function (array $payload) use (&$sentEmails): bool {
                $sentEmails[] = $payload;
                return true;
            }
        );

        // 1. Dispatch upon Guidance appointment completion
        $result = $dispatch->dispatchForCompletedService(
            personId: 101,
            providerUserId: 7,
            evaluationType: GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            context: ['appointment_id' => 55],
            tenantId: 1
        );

        $this->assertTrue($result['issued']);
        $this->assertTrue($result['email_sent']);
        $this->assertSame('maria.santos@foundationu.com', $result['recipient']);
        $this->assertCount(1, $sentEmails);
        // CWE-598 / PRV-01: raw token must travel in the URL fragment (#token=...), never the HTTP GET path or query.
        $this->assertStringContainsString('/portal/evaluations/redeem#token=', $sentEmails[0]['url']);
        $this->assertStringNotContainsString('?token=', $sentEmails[0]['url']);
        $this->assertSame('/index.php/portal/evaluations/redeem', (string) parse_url($sentEmails[0]['url'], PHP_URL_PATH));
        $this->assertStringContainsString('Psychosocial Support Evaluation Form', $sentEmails[0]['html']);

        // 2. Duplicate dispatch for the same completed appointment is idempotent
        $dup = $dispatch->dispatchForCompletedService(
            personId: 101,
            providerUserId: 7,
            evaluationType: GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            context: ['appointment_id' => 55],
            tenantId: 1
        );
        $this->assertFalse($dup['issued']);
        $this->assertTrue($dup['duplicate']);
        $this->assertCount(1, $sentEmails);

        // 3. Student portal lookup exposes direct 1-click button mapped to appointment_id 55
        $summary = $dispatch->portalSummaryForPerson(101, 1);
        $this->assertCount(1, $summary['pending']);
        $this->assertArrayHasKey(55, $summary['by_appointment']);
        $this->assertSame($sentEmails[0]['url'], $summary['by_appointment'][55]['redeem_url']);
        $this->assertEmpty($summary['evaluated_appointments']);

        // Extract raw token from the URL fragment (#token=...) and submit the evaluation
        $fragment = (string) parse_url($summary['by_appointment'][55]['redeem_url'], PHP_URL_FRAGMENT);
        parse_str($fragment, $fragParams);
        $rawToken = trim((string) ($fragParams['token'] ?? ''));
        $this->assertNotEmpty($rawToken);
        $saved = $evalService->submitEvaluation($rawToken, [
            'visit_type'              => 'walk_in',
            'rating_clarity'          => 5,
            'rating_helpfulness'      => 5,
            'rating_welcoming'        => 5,
            'rating_empathy'          => 5,
            'rating_environment'      => 5,
            'future_visit_willingness' => true,
            'qualitative_comments'    => 'Very supportive session.',
        ], 1);

        $this->assertSame(GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL, $saved['evaluation_type']);
        $this->assertArrayNotHasKey('person_id', $saved);

        // 4. Token row is redeemed, person_id + encrypted_token are wiped to NULL; appointment marked evaluated
        $tokenRow = $this->conn->table('guidance_evaluation_tokens')->where('tenant_id', 1)->where('id', $result['token_id'])->get()->getRowArray();
        $this->assertSame('redeemed', $tokenRow['status']);
        $this->assertNull($tokenRow['person_id']);
        $this->assertNull($tokenRow['encrypted_token']);

        $afterSummary = $dispatch->portalSummaryForPerson(101, 1);
        $this->assertEmpty($afterSummary['pending']);
        $this->assertArrayHasKey(55, $afterSummary['evaluated_appointments']);
    }

    public function testRepeatWalkInQueueTicketsIssueSeparateEvaluationTokens(): void
    {
        $sentEmails = [];
        $evalService = new GuidanceServiceEvaluationService(db: $this->conn);
        $dispatch = new GuidanceEvaluationDispatchService(
            db: $this->conn,
            evaluationService: $evalService,
            mailer: static function (array $payload) use (&$sentEmails): bool {
                $sentEmails[] = $payload;
                return true;
            }
        );

        $first = $dispatch->onGuidanceTicketCompleted([
            'id'             => 201,
            'tenant_id'      => 1,
            'unit'           => 'guidance',
            'person_id'      => 101,
            'appointment_id' => null,
        ], 7);
        $this->assertNotNull($first);
        $this->assertTrue($first['issued']);

        // Re-running for the same walk-in ticket remains idempotent
        $dup = $dispatch->onGuidanceTicketCompleted([
            'id'             => 201,
            'tenant_id'      => 1,
            'unit'           => 'guidance',
            'person_id'      => 101,
            'appointment_id' => null,
        ], 7);
        $this->assertNotNull($dup);
        $this->assertFalse($dup['issued']);
        $this->assertTrue($dup['duplicate']);

        // A later walk-in visit for the same student gets a fresh evaluation invite
        $second = $dispatch->onGuidanceTicketCompleted([
            'id'             => 202,
            'tenant_id'      => 1,
            'unit'           => 'guidance',
            'person_id'      => 101,
            'appointment_id' => null,
        ], 7);
        $this->assertNotNull($second);
        $this->assertTrue($second['issued']);
        $this->assertNotSame($first['token_id'], $second['token_id']);
        $this->assertCount(2, $sentEmails);

        $summary = $dispatch->portalSummaryForPerson(101, 1);
        $this->assertCount(2, $summary['pending']);
    }

    public function testTicketLinkedToCounselingSessionSkipsPsychosocialDispatch(): void
    {
        $this->conn->query('CREATE TABLE counselling_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 1,
            queue_entry_id INTEGER NULL,
            deleted_at TEXT NULL
        )');
        $this->conn->table('counselling_sessions')->insert([
            'id'             => 401,
            'tenant_id'      => 1,
            'queue_entry_id' => 301,
            'deleted_at'     => null,
        ]);

        $sentEmails = [];
        $evalService = new GuidanceServiceEvaluationService(db: $this->conn);
        $dispatch = new GuidanceEvaluationDispatchService(
            db: $this->conn,
            evaluationService: $evalService,
            mailer: static function (array $payload) use (&$sentEmails): bool {
                $sentEmails[] = $payload;
                return true;
            }
        );

        $ticketResult = $dispatch->onGuidanceTicketCompleted([
            'id'             => 301,
            'tenant_id'      => 1,
            'unit'           => 'guidance',
            'person_id'      => 101,
            'appointment_id' => 88,
        ], 7);
        $this->assertNull($ticketResult);
        $this->assertCount(0, $sentEmails);

        // Session closure dispatches the counseling evaluation (including fallback to actorUserId)
        $sessionResult = $dispatch->onGuidanceSessionCompleted(
            ['id' => 401, 'tenant_id' => 1, 'appointment_id' => 88, 'counsellor_user_id' => null],
            ['person_id' => 101, 'tenant_id' => 1],
            7
        );
        $this->assertNotNull($sessionResult);
        $this->assertTrue($sessionResult['issued']);
        $this->assertCount(1, $sentEmails);
        $this->assertStringContainsString('Counseling Evaluation Form', $sentEmails[0]['html']);
    }
}
