<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Services\AuthenticatedUser;
use App\Services\CurrentTenant;
use App\Services\Guidance\GuidanceEvaluationDispatchService;
use App\Services\Guidance\GuidanceServiceEvaluationService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\Email as EmailConfig;
use Config\Services;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Executing HTTP-layer security coverage for Phase 0.3 evaluation-token fixes:
 *  - issueToken() never exposes raw_token or redeem_url to staff/providers
 *  - GET /portal/evaluations/redeem/<token> route is removed
 *  - GET /portal/evaluations/redeem?token=... ignores query-string tokens
 *  - POST /portal/evaluations/open enforces provider/subject binding BEFORE checking token status
 *  - Portal views dispatch open actions via POST /portal/evaluations/open with token_id (no token hrefs)
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EvaluationControllerSecurityTest extends CIUnitTestCase
{
    use FeatureTestTrait {
        setupRequest as private setupBaseRequest;
    }

    private string $httpHost = 'localhost';
    /** @var array<string, array{env: mixed, server: mixed, getenv: string|false}> */
    private array $savedEnv = [];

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
        $this->overrideEnv('COUNSELLING_KEY_VERSION', '1');
        $this->overrideEnv('COUNSELLING_KEY', str_repeat('ab', 32));
        config('Database')->defaultGroup = 'tests';
        config('Database')->tests = [
            'DBDriver'    => 'SQLite3',
            'database'    => ':memory:',
            'DBPrefix'    => 'ecs_',
            'DBDebug'     => true,
            'foreignKeys' => true,
            'busyTimeout' => 1000,
        ];
        $this->db = Database::connect();
        $this->assertSame(':memory:', $this->db->database);

        foreach ([
            'tenants' => 'id INTEGER PRIMARY KEY, is_active INTEGER, deleted_at TEXT',
            'people' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, kind TEXT, first_name TEXT, middle_name TEXT, last_name TEXT, mis_id TEXT, email TEXT, mis_synced_at TEXT, mis_payload_hash TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT',
            'employee_profiles' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER, tenant_id INTEGER, department TEXT, position TEXT, employment_status TEXT, is_teaching INTEGER, created_at TEXT, updated_at TEXT',
            'student_profiles' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER, tenant_id INTEGER, program TEXT, year_level TEXT, section TEXT, department TEXT, enrollment_type TEXT, is_graduating INTEGER, created_at TEXT, updated_at TEXT',
            'users' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, person_id INTEGER, username TEXT, email TEXT, role TEXT, status TEXT, auth_version INTEGER DEFAULT 1, password_hash TEXT, last_login_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT',
            'permissions' => 'id INTEGER PRIMARY KEY, code TEXT, name TEXT, module TEXT',
            'role_permissions' => 'role TEXT, permission_id INTEGER',
            'student_intern_placements' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, user_id INTEGER, person_id INTEGER, unit TEXT, intern_role TEXT, supervisor_user_id INTEGER, status TEXT, starts_at TEXT, ends_at TEXT, academic_term TEXT, assignment_reason TEXT, activated_at TEXT, ended_at TEXT, revoked_by_user_id INTEGER, revoke_reason TEXT, created_by_user_id INTEGER, updated_by_user_id INTEGER, version INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT',
            'guidance_evaluation_tokens' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL DEFAULT 1, episode_id INTEGER NULL, session_id INTEGER NULL, appointment_id INTEGER NULL, person_id INTEGER NULL, evaluation_type TEXT NOT NULL, provider_user_id INTEGER NOT NULL, eligibility_hmac TEXT NOT NULL, token_hash TEXT NOT NULL, encrypted_token TEXT NULL, status TEXT NOT NULL DEFAULT "issued", issued_at TEXT NOT NULL, email_sent_at TEXT NULL, redeemed_at TEXT NULL, expires_at TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL',
            'guidance_service_evaluations' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL DEFAULT 1, evaluation_type TEXT NOT NULL, form_code TEXT NOT NULL, provider_user_id INTEGER NOT NULL, academic_term TEXT NULL, academic_year TEXT NULL, visit_type TEXT NOT NULL, ratings_json TEXT NOT NULL, boolean_response INTEGER NOT NULL, comments_cipher TEXT NULL, comment_moderation_status TEXT NOT NULL DEFAULT "pending_review", moderated_by_user_id INTEGER NULL, moderated_at TEXT NULL, submitted_date TEXT NOT NULL, created_at TEXT NULL, updated_at TEXT NULL',
        ] as $table => $cols) {
            $this->db->query('CREATE TABLE ecs_' . $table . ' (' . $cols . ')');
        }

        $this->db->table('tenants')->insert(['id' => 1, 'is_active' => 1]);
        $this->db->table('people')->insertBatch([
            ['id' => 1, 'tenant_id' => 1, 'kind' => 'employee', 'first_name' => 'Carl', 'last_name' => 'Counselor', 'mis_id' => 'EMP-1', 'email' => 'carl@example.test'],
            ['id' => 2, 'tenant_id' => 1, 'kind' => 'student', 'first_name' => 'Alice', 'last_name' => 'Owner', 'mis_id' => '2026-001', 'email' => 'alice@example.test'],
            ['id' => 3, 'tenant_id' => 1, 'kind' => 'student', 'first_name' => 'Bob', 'last_name' => 'Other', 'mis_id' => '2026-002', 'email' => 'bob@example.test'],
        ]);
        $this->db->table('users')->insertBatch([
            ['id' => 10, 'tenant_id' => 1, 'person_id' => 1, 'username' => 'counselor.carl', 'email' => 'carl@example.test', 'role' => 'counsellor', 'status' => 'active', 'auth_version' => 1],
            ['id' => 20, 'tenant_id' => 1, 'person_id' => 2, 'username' => 'student.alice', 'email' => 'alice@example.test', 'role' => 'student', 'status' => 'active', 'auth_version' => 1],
            ['id' => 30, 'tenant_id' => 1, 'person_id' => 3, 'username' => 'student.bob', 'email' => 'bob@example.test', 'role' => 'student', 'status' => 'active', 'auth_version' => 1],
        ]);

        (new PermissionsAndRolesSeeder(config('Database')))->run();
        config('App')->baseURL = 'http://localhost:8080/';
        config(EmailConfig::class)->SMTPUser = '';
        config(EmailConfig::class)->SMTPPass = '';
        CurrentTenant::set(1);
        helper(['form', 'url']);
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

        CurrentTenant::reset();
        AuthenticatedUser::clear();
        foreach (['request', 'uri', 'response', 'redirectresponse', 'renderer'] as $name) {
            Services::resetSingle($name);
        }
        unset($_SERVER['HTTP_HOST']);
        $this->db->close();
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

    private function identity(int $userId): array
    {
        $row = $this->db->table('users')->where('id', $userId)->get()->getRowArray();
        return [
            'tenant_id' => 1,
            'user' => [
                'id'          => $userId,
                'tenant_id'   => 1,
                'logged_in'   => true,
                'role'        => $row['role'],
                'permissions' => [],
            ],
            '_auth' => [
                'started_at'   => time(),
                'last_seen_at' => time(),
                'version'      => (int) $row['auth_version'],
                'session_id'   => session_id(),
            ],
        ];
    }

    private function requestAs(int $userId, string $method, string $path, array $post = [], bool $json = true)
    {
        Services::resetSingle('renderer');
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        if ($method === 'POST') {
            $hash = service('security')->generateHash();
            service('superglobals')->setCookie(config('Cookie')->prefix . config('Security')->cookieName, $hash);
            Services::resetSingle('security');
            $post[config('Security')->tokenName] = $hash;
        }
        $headers = $json ? ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'] : [];
        return $this->withSession($this->identity($userId))
            ->withHeaders($headers)
            ->call($method, $path, $post);
    }

    public function testIssueTokenNeverDisclosesRawTokenOrRedeemUrlToProvider(): void
    {
        $res = $this->requestAs(10, 'POST', 'guidance/evaluations/issue', [
            'person_id'       => 2,
            'evaluation_type' => GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
        ], true);

        $res->assertStatus(201);
        $json = json_decode((string) $res->getJSON(), true);

        self::assertTrue((bool) ($json['success'] ?? false));
        self::assertArrayNotHasKey('raw_token', $json, 'Counselor/staff issue endpoint must never return raw_token.');
        self::assertArrayNotHasKey('redeem_url', $json, 'Counselor/staff issue endpoint must never return redeem_url.');
        self::assertTrue((bool) ($json['portal_dispatched'] ?? false));
        self::assertGreaterThan(0, (int) ($json['token_id'] ?? 0));
    }

    public function testGetRedeemRejectsSegmentRouteAndIgnoresQueryToken(): void
    {
        $issued = (new GuidanceServiceEvaluationService(db: $this->db))->issueEvaluationToken(
            2,
            GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            10,
            [],
            1
        );
        $rawToken = (string) $issued['token'];

        // 1. Old segment path route /portal/evaluations/redeem/<token> must not be routed.
        $segmentBlocked = false;
        try {
            $res = $this->requestAs(20, 'GET', 'portal/evaluations/redeem/' . rawurlencode($rawToken), [], false);
            $segmentBlocked = $res->response()->getStatusCode() === 404;
        } catch (PageNotFoundException) {
            $segmentBlocked = true;
        }
        self::assertTrue($segmentBlocked, 'GET /portal/evaluations/redeem/<token> must not be routed.');

        // 2. Query-string ?token=<token> must be ignored (no form opened, no token echoed).
        $qsRes = $this->requestAs(20, 'GET', 'portal/evaluations/redeem?token=' . rawurlencode($rawToken), [], false);
        $qsRes->assertStatus(200);
        $qsRes->assertDontSee('Submit Pseudonymous Evaluation');
        $qsRes->assertDontSee($rawToken);

        $badCode = 'probe-token-value-1234';
        $qsBad = $this->requestAs(20, 'GET', 'portal/evaluations/redeem?token=' . rawurlencode($badCode), [], false);
        $qsBad->assertStatus(200);
        $qsBad->assertDontSee('Evaluation Token Not Recognized');
        $qsBad->assertDontSee($badCode);
    }

    public function testPostOpenEnforcesProviderAndSubjectBindingAndWorksForOwner(): void
    {
        $issued = (new GuidanceServiceEvaluationService(db: $this->db))->issueEvaluationToken(
            2,
            GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            10,
            [],
            1
        );
        $tokenId = (int) $issued['token_id'];
        $rawToken = (string) $issued['token'];

        // Provider cannot open or probe status of the student's token (403)
        $this->requestAs(10, 'POST', 'portal/evaluations/open', ['token_id' => $tokenId], true)->assertStatus(403);
        $this->requestAs(10, 'POST', 'portal/evaluations/open', ['raw_token' => $rawToken], true)->assertStatus(403);

        // Another student cannot open or probe status of Alice's token (403)
        $this->requestAs(30, 'POST', 'portal/evaluations/open', ['token_id' => $tokenId], true)->assertStatus(403);
        $this->requestAs(30, 'POST', 'portal/evaluations/open', ['raw_token' => $rawToken], true)->assertStatus(403);

        // Owner student CAN open via POST token_id or #token= URL without raw token in any URL
        $ownerOpen = $this->requestAs(20, 'POST', 'portal/evaluations/open', ['token_id' => $tokenId], false);
        $ownerOpen->assertStatus(200);
        $ownerOpen->assertSee('Submit Pseudonymous Evaluation');

        $summary = (new GuidanceEvaluationDispatchService(db: $this->db))->portalSummaryForPerson(2, 1);
        $fragUrl = (string) ($summary['pending'][0]['redeem_url'] ?? '');
        self::assertStringContainsString('/portal/evaluations/redeem#token=', $fragUrl);

        $ownerOpenByFragUrl = $this->requestAs(20, 'POST', 'portal/evaluations/open', ['raw_token' => $fragUrl], false);
        $ownerOpenByFragUrl->assertStatus(200);
        $ownerOpenByFragUrl->assertSee('Submit Pseudonymous Evaluation');
    }
}
