<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AuthenticatedUser;
use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceCaseService;
use CodeIgniter\Test\CIUnitTestCase;

/** Synthetic fixtures on the owned disposable MariaDB only. Never DatabaseTestTrait. */
final class GuidanceOutcomesTest extends CIUnitTestCase
{
    use \CodeIgniter\Test\FeatureTestTrait;

    private GuidanceCaseService $service;
    private const TABLES = ['guidance_followups', 'patient_charts', 'counselling_cases',
        'student_profiles', 'employee_profiles', 'role_permissions', 'permissions', 'users', 'people', 'branches', 'audit_logs'];

    protected function setUp(): void
    {
        parent::setUp();
        if (!getenv('QUEUE_ISOLATED_SCHEMA') || !in_array(realpath(__DIR__ . '/../_support/queue-isolated-bootstrap.php'), array_map('realpath', get_included_files()), true)) {
            throw new \RuntimeException('Disposable guarded bootstrap required.');
        }
        $this->db = \Config\Database::connect();
        self::assertSame(getenv('QUEUE_ISOLATED_SCHEMA'), $this->db->query('SELECT DATABASE() AS name')->getRowArray()['name']);
        AuthenticatedUser::clear();
        $definitions = [
            'branches' => 'id INT PRIMARY KEY, is_active INT, deleted_at DATETIME NULL',
            'people' => 'id BIGINT PRIMARY KEY, branch_id INT, kind VARCHAR(30), first_name VARCHAR(50), last_name VARCHAR(50), mis_id VARCHAR(50), deleted_at DATETIME NULL',
            'users' => 'id BIGINT PRIMARY KEY, branch_id INT, person_id BIGINT, username VARCHAR(50), role VARCHAR(50), status VARCHAR(20), auth_version INT DEFAULT 1, deleted_at DATETIME NULL',
            'permissions' => 'id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(100), name VARCHAR(200), module VARCHAR(30)',
            'role_permissions' => 'role VARCHAR(50), permission_id INT',
            'student_profiles' => 'id BIGINT PRIMARY KEY, branch_id INT, person_id BIGINT',
            'employee_profiles' => 'id BIGINT PRIMARY KEY, branch_id INT, person_id BIGINT, is_teaching INT',
            'counselling_cases' => 'id BIGINT PRIMARY KEY, branch_id INT, person_id BIGINT, counsellor_user_id BIGINT, case_number VARCHAR(32), title VARCHAR(100), category VARCHAR(30), status VARCHAR(20), opened_at DATETIME, closed_at DATETIME NULL, summary_notes TEXT, created_at DATETIME, updated_at DATETIME, deleted_at DATETIME NULL',
            'patient_charts' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, unit_id INTEGER, chart_type TEXT DEFAULT "clinic_encounter", entry_type TEXT DEFAULT "encounter", person_id INTEGER, case_id INTEGER, appointment_id INTEGER, queue_entry_id INTEGER, attending_user_id INTEGER, encoded_by_user_id INTEGER, counsellor_user_id INTEGER, session_number INTEGER, session_type TEXT DEFAULT "regular", status TEXT, chief_complaint TEXT, complaint_category TEXT, complaint_qualifier TEXT, assessment_notes TEXT, disposition TEXT, disposition_notes TEXT, follow_up_date TEXT, started_at TEXT, visited_at TEXT, ended_at TEXT, completed_at TEXT, due_date TEXT, action_plan TEXT, completed_by INTEGER, parent_session_id INTEGER, completion_notes_cipher BLOB, completion_notes_nonce BLOB, completion_notes_tag BLOB, completion_notes_key_version INTEGER, bp_systolic INTEGER, bp_diastolic INTEGER, pulse_bpm INTEGER, temp_c REAL, spo2_pct INTEGER, weight_kg REAL, height_cm REAL, bmi REAL, vitals_recorded_by_user_id INTEGER, vitals_recorded_at TEXT, diagnosis TEXT, treatment_plan TEXT, services_rendered TEXT, addenda_json TEXT, review_requested_at TEXT, review_requested_by_user_id INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT',
            'guidance_followups' => 'id BIGINT AUTO_INCREMENT PRIMARY KEY, branch_id INT, case_id BIGINT, session_id BIGINT NULL, status VARCHAR(20), action_plan TEXT, due_date DATE, completed_at DATETIME NULL, created_at DATETIME, updated_at DATETIME',
            'audit_logs' => 'id BIGINT AUTO_INCREMENT PRIMARY KEY, branch_id INT, event_type VARCHAR(100), entity_type VARCHAR(100), entity_id VARCHAR(100), actor_user_id BIGINT, actor_role VARCHAR(50), actor_ip VARCHAR(100), action VARCHAR(100), payload_json TEXT NULL, prev_hash VARCHAR(64), curr_hash VARCHAR(64), hash_version INT, occurred_at DATETIME',
        ];
        foreach ($definitions as $table => $columns) $this->db->query('CREATE TABLE ' . $table . ' (' . $columns . ') ENGINE=InnoDB');
        // Explicit outcome schema allows behavioral RED tests before the additive migration exists.
        foreach (['counselling_cases' => ['closure_disposition', 'closed_by'], 'guidance_followups' => ['completion_notes', 'completed_by']] as $table => [$prefix, $actor]) {
            $this->db->query("ALTER TABLE {$table} ADD {$actor} BIGINT UNSIGNED NULL, ADD {$prefix}_cipher VARBINARY(8000) NULL, ADD {$prefix}_nonce BINARY(12) NULL, ADD {$prefix}_tag BINARY(16) NULL, ADD {$prefix}_key_version INT UNSIGNED NULL");
        }
        (new \App\Database\Seeds\PermissionsAndRolesSeeder(config('Database'), $this->db))->run();
        foreach ([1, 2] as $tenant) $this->db->table('branches')->insert(['id' => $tenant, 'is_active' => 1]);
        foreach ([[1, 1], [2, 1], [3, 2]] as [$id, $tenant]) {
            $this->db->table('university_users')->insert(['id' => $id, 'branch_id' => $tenant, 'kind' => 'student', 'first_name' => 'Synthetic', 'last_name' => 'Person', 'mis_id' => 'OUTCOME-' . $id]);
            $this->db->table('user_accounts')->insert(['id' => $id, 'branch_id' => $tenant, 'person_id' => $id, 'username' => 'synthetic-' . $id, 'role' => 'counsellor', 'status' => 'active']);
            $this->db->table('counselling_cases')->insert(['id' => $id, 'branch_id' => $tenant, 'person_id' => $id, 'counsellor_user_id' => $id, 'case_number' => 'SYNTHETIC-' . $id, 'title' => 'Synthetic', 'category' => 'personal', 'status' => 'open', 'opened_at' => '2026-01-01', 'summary_notes' => 'Original intake']);
            $this->db->table('guidance_followups')->insert(['id' => $id, 'branch_id' => $tenant, 'case_id' => $id, 'status' => 'pending', 'action_plan' => 'Synthetic plan', 'due_date' => '2026-01-01']);
        }
        putenv('COUNSELLING_KEY_VERSION=1');
        $_ENV['COUNSELLING_KEY_VERSION'] = $_SERVER['COUNSELLING_KEY_VERSION'] = '1';
        putenv('COUNSELLING_KEY=' . str_repeat('ab', 32));
        $_ENV['COUNSELLING_KEY'] = $_SERVER['COUNSELLING_KEY'] = str_repeat('ab', 32);
        $this->service = new GuidanceCaseService(encryptionService: new EncryptionService(str_repeat('ab', 32)), db: $this->db);
        $this->signIn();
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            while ($this->db->transDepth > 0) $this->db->transRollback();
            $this->db->resetTransStatus();
            foreach (self::TABLES as $table) $this->db->query('DROP TABLE IF EXISTS ' . $table);
        }
        AuthenticatedUser::clear();
        CurrentBranch::reset();
        parent::tearDown();
    }

    private function signIn(): void
    {
        session()->set(['branch_id' => 1, 'user' => ['id' => 1, 'branch_id' => 1, 'logged_in' => true], '_auth' => ['started_at' => time(), 'last_seen_at' => time(), 'version' => 1, 'session_id' => session_id()]]);
        CurrentBranch::set(1);
    }

    private function row(string $table): array { return $this->db->table($table)->where('id', 1)->get()->getRowArray(); }

    public function testEncryptedOutcomesRoundTripAndFreezeReplayWithoutOverwritingIntake(): void
    {
        $text = 'Synthetic <script>outcome</script> ' . str_repeat('😀', 1950);
        $this->service->completeFollowup(1, '  ' . $text . '  ');
        $followup = $this->row('guidance_followups');
        self::assertSame($text, (new EncryptionService(str_repeat('ab', 32)))->decrypt($followup['completion_notes_cipher'], $followup['completion_notes_nonce'], $followup['completion_notes_tag'], (int) $followup['completion_notes_key_version']));
        self::assertSame(1, (int) $followup['completed_by']);
        self::assertSame(12, strlen($followup['completion_notes_nonce']));
        self::assertSame(16, strlen($followup['completion_notes_tag']));
        $this->service->closeCase(1, 'Legacy summary must not overwrite intake', true, $text);
        $case = $this->row('counselling_cases');
        self::assertSame('Original intake', $case['summary_notes']);
        self::assertSame(1, (int) $case['closed_by']);
        self::assertSame($text, (new EncryptionService(str_repeat('ab', 32)))->decrypt($case['closure_disposition_cipher'], $case['closure_disposition_nonce'], $case['closure_disposition_tag'], (int) $case['closure_disposition_key_version']));
        $this->service->completeFollowup(1, 'Replacement');
        $this->service->closeCase(1, null, true, 'Replacement');
        self::assertSame($followup, $this->row('guidance_followups'));
        self::assertSame($case, $this->row('counselling_cases'));
        $outcomes = $this->service->getDecryptedCaseOutcomes(1);
        self::assertSame($text, $outcomes['closure_disposition']);
        self::assertSame($text, $outcomes['completion_notes'][1]);
        foreach ($this->db->table('audit_logs')->get()->getResultArray() as $event) self::assertNull($event['payload_json']);
        $result = $this->withSession(session()->get())->get('guidance/cases/1');
        $result->assertStatus(200);
        $result->assertSee('&lt;script&gt;outcome&lt;/script&gt;');
        $result->assertDontSee('<script>outcome</script>');
        self::assertStringContainsString('no-store', $result->response()->getHeaderLine('Cache-Control'));
    }

    public function testLegacyOmittedArgumentsRemainNullable(): void
    {
        $this->service->completeFollowup(1);
        $this->service->closeCase(1, confirmed: true);
        self::assertNull($this->row('guidance_followups')['completion_notes_cipher']);
        self::assertNull($this->row('counselling_cases')['closure_disposition_cipher']);
        self::assertSame(1, (int) $this->row('guidance_followups')['completed_by']);
        self::assertSame(1, (int) $this->row('counselling_cases')['closed_by']);
    }

    public static function invalidPosts(): iterable
    {
        foreach (['completion_notes' => 'guidance/followups/1/complete', 'closure_disposition' => 'guidance/cases/1/close'] as $field => $route) {
            foreach ([null, [], ['nested'], (object) ['bad' => 'value'], '   ', str_repeat('😀', 2001)] as $index => $value) yield $field . $index => [$route, $field, $value];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPosts')]
    public function testWebRejectsNonStringBlankAndOversizeWithoutMutation(string $route, string $field, mixed $value): void
    {
        $result = $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])->post($route, [$field => $value, 'confirmed' => '1', csrf_token() => csrf_hash()]);
        $result->assertStatus(422);
        self::assertSame('pending', $this->row('guidance_followups')['status']);
        self::assertSame('open', $this->row('counselling_cases')['status']);
        self::assertSame(0, $this->db->table('audit_logs')->countAllResults());
    }

    public function testWebPersistsTrimmedUnicodeOutcomes(): void
    {
        foreach (['guidance/followups/1/complete' => ['completion_notes' => '  Synthetic completion 😀  '], 'guidance/cases/1/close' => ['closure_disposition' => '  Synthetic closure 😀  ', 'confirmed' => '1']] as $route => $post) {
            $result = $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])->post($route, $post + [csrf_token() => csrf_hash()]);
            $result->assertStatus(200);
        }
        self::assertSame(['closure_disposition' => 'Synthetic closure 😀', 'completion_notes' => [1 => 'Synthetic completion 😀']], $this->service->getDecryptedCaseOutcomes(1));
    }

    public static function failures(): iterable
    {
        foreach (['audit', 'encryption'] as $failure) foreach (['followup', 'case'] as $entity) yield $failure . $entity => [$failure, $entity];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testFailuresRollBackOutcomeActorTimeStatusAndAudit(string $failure, string $entity): void
    {
        $beforeCase = $this->row('counselling_cases'); $beforeFollowup = $this->row('guidance_followups');
        if ($failure === 'audit') $this->db->query("CREATE TRIGGER outcome_fail_audit BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rejection'");
        else { $crypto = new EncryptionService(str_repeat('ab', 32)); (new \ReflectionProperty(EncryptionService::class, 'defaultVersion'))->setValue($crypto, 999999); $this->service = new GuidanceCaseService(encryptionService: $crypto, db: $this->db); }
        try {
            $entity === 'case' ? $this->service->closeCase(1, null, true, 'Synthetic secret') : $this->service->completeFollowup(1, 'Synthetic secret');
            self::fail('Failure must propagate');
        } catch (\Exception $error) { self::assertStringNotContainsString('Synthetic secret', $error->getMessage()); }
        self::assertSame($beforeCase, $this->row('counselling_cases'));
        self::assertSame($beforeFollowup, $this->row('guidance_followups'));
        self::assertSame(0, $this->db->table('audit_logs')->countAllResults());
    }

    public function testUnauthorizedOwnerTenantAndRevokedReadsReleaseNoPlaintext(): void
    {
        $this->service->completeFollowup(1, 'Synthetic private outcome');
        $this->service->closeCase(1, null, true, 'Synthetic private closure');
        foreach ([2, 3] as $id) {
            try { $this->service->getDecryptedCaseOutcomes($id); self::fail('Unrelated case allowed'); }
            catch (\DomainException | \InvalidArgumentException $error) { self::assertContains($error->getCode(), [403, 404]); }
        }
        $permission = $this->db->table('permissions')->where('code', 'guidance.cases.read')->get()->getRowArray();
        $this->db->table('role_permissions')->where('role', 'counsellor')->where('permission_id', $permission['id'])->delete();
        try { $this->service->getDecryptedCaseOutcomes(1); self::fail('Revoked read allowed'); }
        catch (\DomainException | \RuntimeException $error) { self::assertSame(403, $error->getCode()); }
    }

    public function testCasePackagesNeverCarryOutcomePlaintext(): void
    {
        $this->service->completeFollowup(1, 'Synthetic package note');
        $this->service->closeCase(1, null, true, 'Synthetic package closure');

        // Ordinary case reads and mutation returns must not expose outcome text:
        // decryption is confined to the separate, freshly audited read method.
        $packages = [$this->service->getCaseDetails(1), $this->service->completeFollowup(1)];
        $forbidden = ['completion_notes', 'closure_disposition', 'completion_notes_cipher', 'closure_disposition_cipher',
            'completion_notes_nonce', 'completion_notes_tag', 'closure_disposition_nonce', 'closure_disposition_tag'];
        foreach ($packages as $package) {
            // Ordinary reads and mutation returns must not expose outcome text or cipher material.
            self::assertArrayNotHasKey('completion_notes', $package);
            self::assertArrayNotHasKey('closure_disposition', $package);
            $rows = isset($package['case']) ? [$package['case']] : [$package];
            foreach (array_merge($rows, $package['sessions'] ?? [], $package['followups'] ?? []) as $row) {
                foreach ($forbidden as $key) {
                    self::assertArrayNotHasKey($key, $row);
                }
            }
        }
        $outcomes = $this->service->getDecryptedCaseOutcomes(1);
        self::assertSame('Synthetic package closure', $outcomes['closure_disposition']);
    }

    public function testControllerFollowupCreationStillRequiresCaseAccess(): void
    {
        // Override the route without the web_access filter. Verified against the
        // framework: the override keeps filters [], so a 403 here can only come
        // from the controller's own case-access guard, not the HTTP filter.
        $this->withRoutes([['post', 'guidance/cases/(:num)/followups', 'GuidanceController::addFollowup/$1']]);
        session()->set(['branch_id' => 1, 'user' => ['id' => 2, 'branch_id' => 1, 'logged_in' => true],
            '_auth' => ['started_at' => time(), 'last_seen_at' => time(), 'version' => 1, 'session_id' => session_id()]]);
        $result = $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])
            ->post('guidance/cases/1/followups', [
                'due_date' => '2026-02-01', 'action_plan' => 'Unauthorized synthetic plan', csrf_token() => csrf_hash(),
            ]);
        $result->assertStatus(403);
        self::assertSame(0, $this->db->table('guidance_followups')->where('case_id', 1)->where('action_plan', 'Unauthorized synthetic plan')->countAllResults());

        // The owning counsellor succeeds, proving the guard is authorization and not a broken route.
        $this->signIn();
        $allowed = $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])
            ->post('guidance/cases/1/followups', [
                'due_date' => '2026-02-01', 'action_plan' => 'Authorized synthetic plan', csrf_token() => csrf_hash(),
            ]);
        $allowed->assertStatus(200);
        self::assertSame(1, $this->db->table('guidance_followups')->where('action_plan', 'Authorized synthetic plan')->countAllResults());
    }

    public function testOutcomeReadAuditFailureAndTamperingFailClosed(): void
    {
        $this->service->completeFollowup(1, 'Synthetic private outcome');
        $this->db->query("CREATE TRIGGER outcome_fail_audit BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rejection'");
        $result = $this->withSession(session()->get())->get('guidance/cases/1');
        $result->assertStatus(500); $result->assertDontSee('Synthetic private outcome');
        $this->db->query('DROP TRIGGER outcome_fail_audit');
        $this->db->query("UPDATE guidance_followups SET completion_notes_tag = UNHEX(REPEAT('00', 16)) WHERE id=1");
        $result = $this->withSession(session()->get())->get('guidance/cases/1');
        $result->assertStatus(500); $result->assertDontSee('Synthetic private outcome');
    }

    public function testAdditiveMigrationUpDownAndBinaryDefinitions(): void
    {
        $file = __DIR__ . '/../../app/Database/Migrations/2026-11-01-000001_AddGuidanceOutcomes.php';
        self::assertFileExists($file);
        require_once $file;
        $migration = new \App\Database\Migrations\AddGuidanceOutcomes(\Config\Database::forge($this->db));
        $migration->down();
        self::assertFalse($this->db->fieldExists('completion_notes_cipher', 'guidance_followups'));
        self::assertFalse($this->db->fieldExists('closed_by', 'counselling_cases'));
        self::assertSame('Original intake', $this->row('counselling_cases')['summary_notes']);
        $migration->up();
        foreach (['guidance_followups' => 'completion_notes', 'counselling_cases' => 'closure_disposition'] as $table => $prefix) {
            $columns = $this->db->query('SHOW COLUMNS FROM ' . $table)->getResultArray();
            $types = array_column($columns, 'Type', 'Field');
            self::assertSame('varbinary(8000)', $types[$prefix . '_cipher']);
            self::assertSame('binary(12)', $types[$prefix . '_nonce']);
            self::assertSame('binary(16)', $types[$prefix . '_tag']);
            self::assertNull($this->row($table)[$prefix . '_cipher']);
        }
    }

    public function testInterruptedMigrationResumesOnlyOnMatchingColumns(): void
    {
        $file = __DIR__ . '/../../app/Database/Migrations/2026-11-01-000001_AddGuidanceOutcomes.php';
        require_once $file;
        $migration = new \App\Database\Migrations\AddGuidanceOutcomes(\Config\Database::forge($this->db));
        // Simulate MySQL's implicit DDL commit: the first table was altered, the
        // second was not, and the runner therefore recorded no migration.
        $migration->down();
        $this->db->query('ALTER TABLE guidance_followups ADD completed_by BIGINT UNSIGNED NULL DEFAULT NULL,'
            . ' ADD completion_notes_cipher VARBINARY(8000) NULL DEFAULT NULL,'
            . ' ADD completion_notes_nonce BINARY(12) NULL DEFAULT NULL,'
            . ' ADD completion_notes_tag BINARY(16) NULL DEFAULT NULL,'
            . ' ADD completion_notes_key_version INT UNSIGNED NULL DEFAULT NULL');
        $migration->up();
        foreach (['guidance_followups', 'counselling_cases'] as $table) {
            $columns = array_column($this->db->query('SHOW COLUMNS FROM ' . $table)->getResultArray(), 'Field');
            self::assertContains($table === 'guidance_followups' ? 'completion_notes_cipher' : 'closure_disposition_cipher', $columns);
        }

        // A real definition collision must still refuse instead of repairing silently.
        $this->db->query('ALTER TABLE counselling_cases MODIFY closure_disposition_nonce BINARY(8) NULL DEFAULT NULL');
        try {
            $migration->up();
            self::fail('Mismatched existing column must refuse.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Incompatible existing guidance outcome column', $error->getMessage());
        }
    }

    public function testRollbackRefusesToDropActorProvenanceWithoutCiphertext(): void
    {
        $file = __DIR__ . '/../../app/Database/Migrations/2026-11-01-000001_AddGuidanceOutcomes.php';
        require_once $file;
        // Legacy path: actor is stamped while outcome text is omitted.
        $this->service->completeFollowup(1);
        self::assertNull($this->row('guidance_followups')['completion_notes_cipher']);
        $migration = new \App\Database\Migrations\AddGuidanceOutcomes(\Config\Database::forge($this->db));
        try {
            $migration->down();
            self::fail('Rollback must not destroy actor provenance.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Refusing to drop stored guidance outcome text or actor provenance', $error->getMessage());
        }
        $columns = array_column($this->db->query('SHOW COLUMNS FROM guidance_followups')->getResultArray(), 'Field');
        self::assertContains('completed_by', $columns);
    }

    public function testRollbackRefusesToDropStoredOutcomeText(): void
    {
        $file = __DIR__ . '/../../app/Database/Migrations/2026-11-01-000001_AddGuidanceOutcomes.php';
        require_once $file;
        $this->service->completeFollowup(1, 'Synthetic protected outcome');
        $migration = new \App\Database\Migrations\AddGuidanceOutcomes(\Config\Database::forge($this->db));
        try {
            $migration->down();
            self::fail('Rollback must not destroy stored outcome text.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Refusing to drop stored guidance outcome', $error->getMessage());
        }
        // Preflight must leave BOTH tables intact; MySQL cannot roll back ALTER TABLE.
        foreach (['guidance_followups' => 'completion_notes_cipher', 'counselling_cases' => 'closure_disposition_cipher'] as $table => $column) {
            $columns = array_column($this->db->query('SHOW COLUMNS FROM ' . $table)->getResultArray(), 'Field');
            self::assertContains($column, $columns);
        }
        self::assertSame('Synthetic protected outcome', $this->service->getDecryptedCaseOutcomes(1)['completion_notes'][1]);
    }
}
