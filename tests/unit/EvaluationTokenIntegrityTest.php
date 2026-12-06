<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Guidance\GuidanceServiceEvaluationService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use DomainException;
use RuntimeException;

/**
 * Executing coverage for the Phase 0.3 evaluation-token fixes (SEC-04 / PRV-01).
 *
 * Uses the same plain in-memory SQLite harness as GuidanceEvaluationDispatchTest, which runs under
 * phpunit.dist.xml. Note that tests/unit/GuidanceServiceEvaluationTest.php is skipped in that config,
 * so it cannot be relied on to verify these fixes.
 */
final class EvaluationTokenIntegrityTest extends CIUnitTestCase
{
    private BaseConnection $conn;
    /** @var array<string, array{env: mixed, server: mixed, getenv: string|false}> */
    private array $savedEnv = [];

    private const PROVIDER_USER_ID = 6;
    private const STUDENT_PERSON_ID = 101;
    private const OTHER_PERSON_ID = 202;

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

    protected function setUp(): void
    {
        parent::setUp();
        // Synthetic key material for isolated CI environments without a local .env file.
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

        // Present but empty: authorizeActor() queries it when actor.id > 0, and falls through to the
        // actor-supplied permissions branch when no row matches.
        $this->conn->query('CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 1,
            person_id INTEGER NULL,
            role TEXT NULL,
            status TEXT NULL,
            deleted_at TEXT NULL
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

        foreach ([self::STUDENT_PERSON_ID, self::OTHER_PERSON_ID] as $personId) {
            $this->conn->table('people')->insert([
                'id'         => $personId,
                'tenant_id'  => 1,
                'first_name' => 'Student',
                'last_name'  => (string) $personId,
                'email'      => 'student' . $personId . '@example.test',
            ]);
        }
    }

    private function service(): GuidanceServiceEvaluationService
    {
        return new GuidanceServiceEvaluationService(db: $this->conn);
    }

    private function issueToken(int $personId = self::STUDENT_PERSON_ID): string
    {
        $issued = $this->service()->issueEvaluationToken(
            $personId,
            GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            self::PROVIDER_USER_ID,
            ['episode_id' => 7, 'session_id' => 9, 'appointment_id' => 55],
            1
        );

        return (string) $issued['token'];
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'visit_type'               => 'walk_in',
            'rating_clarity'           => 5,
            'rating_helpfulness'       => 5,
            'rating_welcoming'         => 5,
            'rating_empathy'           => 5,
            'rating_environment'       => 5,
            'future_visit_willingness' => true,
            'qualitative_comments'     => 'Supportive session.',
        ];
    }

    /** @return array<string, mixed> */
    private function actor(int $userId, ?int $personId): array
    {
        return [
            'id'          => $userId,
            'tenant_id'   => 1,
            'person_id'   => $personId,
            'role'        => 'student',
            'permissions' => ['guidance.evaluations.submit'],
        ];
    }

    private function tokenRow(string $rawToken): array
    {
        $row = $this->conn->table('guidance_evaluation_tokens')
            ->where('tenant_id', 1)
            ->where('token_hash', hash('sha256', $rawToken))
            ->get()
            ->getRowArray();

        self::assertNotNull($row, 'Token row should exist.');

        return $row;
    }

    public function testProviderCannotSubmitEvaluationForThemselves(): void
    {
        $rawToken = $this->issueToken();

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(403);

        $this->service()->submitEvaluation(
            $rawToken,
            $this->payload(),
            1,
            $this->actor(self::PROVIDER_USER_ID, self::STUDENT_PERSON_ID)
        );
    }

    public function testTokenCannotBeRedeemedByADifferentStudent(): void
    {
        $rawToken = $this->issueToken();

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(403);

        $this->service()->submitEvaluation(
            $rawToken,
            $this->payload(),
            1,
            $this->actor(900, self::OTHER_PERSON_ID)
        );
    }

    public function testTokenCannotBeRedeemedByAnActorWithoutPersonId(): void
    {
        $rawToken = $this->issueToken();

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(403);

        $this->service()->submitEvaluation(
            $rawToken,
            $this->payload(),
            1,
            $this->actor(900, null)
        );
    }

    public function testOwnerCanRedeemAndLinkableColumnsArePurged(): void
    {
        $rawToken = $this->issueToken();

        $before = $this->tokenRow($rawToken);
        self::assertSame(7, (int) $before['episode_id']);
        self::assertSame(9, (int) $before['session_id']);
        self::assertNotNull($before['encrypted_token']);
        self::assertSame('issued', $before['status']);

        $saved = $this->service()->submitEvaluation(
            $rawToken,
            $this->payload(),
            1,
            $this->actor(900, self::STUDENT_PERSON_ID)
        );

        self::assertSame(
            GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            $saved['evaluation_type']
        );

        $after = $this->tokenRow($rawToken);
        self::assertSame('redeemed', $after['status']);
        self::assertNull($after['person_id'], 'person_id must be purged on redemption (PRV-01).');
        self::assertNull($after['episode_id'], 'episode_id must be purged on redemption.');
        self::assertNull($after['session_id'], 'session_id must be purged on redemption.');
        self::assertNull($after['encrypted_token'], 'encrypted_token must be wiped on redemption.');

        // PRV-01: the redemption timestamp must not carry second precision, or it joins this row back to
        // guidance_service_evaluations.created_at.
        self::assertNotNull($after['redeemed_at']);
        self::assertStringEndsWith(
            ' 00:00:00',
            (string) $after['redeemed_at'],
            'redeemed_at must be coarsened to date-only.'
        );
    }

    public function testTokenCannotBeRedeemedTwice(): void
    {
        $rawToken = $this->issueToken();
        $actor = $this->actor(900, self::STUDENT_PERSON_ID);

        $this->service()->submitEvaluation($rawToken, $this->payload(), 1, $actor);

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(409);

        $this->service()->submitEvaluation($rawToken, $this->payload(), 1, $actor);
    }

    public function testOnlyOneEvaluationRowIsWrittenForASingleUseToken(): void
    {
        $rawToken = $this->issueToken();
        $actor = $this->actor(900, self::STUDENT_PERSON_ID);

        $this->service()->submitEvaluation($rawToken, $this->payload(), 1, $actor);

        $count = $this->conn->table('guidance_service_evaluations')
            ->where('tenant_id', 1)
            ->countAllResults();

        self::assertSame(1, $count, 'A single-use token must yield exactly one evaluation row.');
    }

    public function testEligibilityHmacFailsClosedWhenKeyMaterialIsAbsent(): void
    {
        $service = $this->service();
        foreach (['GUIDANCE_EVAL_HMAC_KEY', 'COUNSELLING_KEY', 'encryption.key'] as $var) {
            $this->overrideEnv($var, null);
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(503);

        $service->computeEligibilityHmac(
            1,
            self::STUDENT_PERSON_ID,
            GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            7,
            9
        );
    }

    public function testEligibilityHmacUsesHkdfDomainSeparationAndTransitionVerify(): void
    {
        $service = $this->service();
        $masterFixture = 'fixture-master-secret-for-hkdf-separation-test';
        $this->overrideEnv('GUIDANCE_EVAL_HMAC_KEY', $masterFixture);

        $payload = sprintf(
            'geval_elig:v1:tenant=%d|person=%d|episode=%d|session=%d|type=%s',
            1,
            self::STUDENT_PERSON_ID,
            7,
            9,
            GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL
        );

        $hkdfHmac = $service->computeEligibilityHmac(
            1,
            self::STUDENT_PERSON_ID,
            GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            7,
            9
        );
        $rawMasterHmac = hash_hmac('sha256', $payload, $masterFixture);
        $hardcodedFallbackHmac = hash_hmac('sha256', $payload, 'humus-guidance-eval-hmac-key-v1');

        self::assertNotSame($rawMasterHmac, $hkdfHmac, 'HKDF output must differ from raw-master HMAC.');
        self::assertNotSame($hardcodedFallbackHmac, $hkdfHmac, 'Must never use hardcoded fallback literal.');
        self::assertTrue(
            $service->verifyEligibilityHmac($hkdfHmac, 1, self::STUDENT_PERSON_ID, GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL, 7, 9),
            'HKDF HMAC must verify.'
        );
        self::assertTrue(
            $service->verifyEligibilityHmac($rawMasterHmac, 1, self::STUDENT_PERSON_ID, GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL, 7, 9),
            'Pre-upgrade raw-master HMAC must still verify during 14-day transition window.'
        );
        self::assertFalse(
            $service->verifyEligibilityHmac($hardcodedFallbackHmac, 1, self::STUDENT_PERSON_ID, GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL, 7, 9),
            'Hardcoded fallback HMAC must always be rejected.'
        );
    }
}
