<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Archive\ArchiveAccessPolicy;
use App\Services\Archive\ArchiveService;
use App\Services\Archive\LegalHoldService;
use App\Services\Archive\RetentionPolicyService;
use App\Services\Audit\AuditService;
use App\Models\AuditEventModel;
use App\Services\CurrentBranch;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use RuntimeException;

final class ArchiveServiceGuardTest extends CIUnitTestCase
{
    protected $db = null;

    /** @var array<string, mixed> */
    private array $actor = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = Database::connect([
            'DSN'         => '',
            'hostname'    => '',
            'username'    => '',
            'password'    => '',
            'database'    => ':memory:',
            'DBDriver'    => 'SQLite3',
            'DBPrefix'    => '',
            'pConnect'    => false,
            'DBDebug'     => true,
            'charset'     => 'utf8',
            'DBCollat'    => 'utf8_general_ci',
            'swapPre'     => '',
            'encrypt'     => false,
            'compress'    => false,
            'strictOn'    => false,
            'failover'    => [],
            'port'        => 0,
            'foreignKeys' => true,
            'busyTimeout' => 1000,
            'dateFormat'  => ['date' => 'Y-m-d', 'datetime' => 'Y-m-d H:i:s', 'time' => 'H:i:s'],
        ], false);
        $this->db->initialize();
        CurrentBranch::set(1);

        $this->actor = [
            'id'          => 2,
            'branch_id'   => 1,
            'role'        => 'guidance_supervisor',
            'status'      => 'active',
            'permissions' => ['archive.read', 'archive.manage', 'archive.legal_hold.manage'],
        ];

        $this->installSchema();
    }

    protected function tearDown(): void
    {
        try {
            $this->db?->close();
            $this->db = null;
            CurrentBranch::reset();
        } finally {
            parent::tearDown();
        }
    }

    public function testArchiveUnheldRecordSucceedsAndWritesLedgerAndAudit(): void
    {
        $archive = $this->makeArchiveService();
        $result = $archive->archive('counselling_case', 10, 'Completed routine retention archive');

        $this->assertSame('counselling_case', $result['entity_type']);
        $this->assertSame(10, (int) $result['entity_id']);
        $this->assertSame('guidance', $result['module']);

        $row = $this->db->table('counselling_cases')->where('id', 10)->get()->getRowArray();
        $this->assertNotNull($row['deleted_at']);

        $ledger = $this->db->table('archive_records')
            ->where('record_kind', 'archive')
            ->where('entity_type', 'counselling_case')
            ->where('entity_id', 10)
            ->countAllResults();
        $this->assertSame(1, $ledger);

        $audit = $this->db->table('audit_logs')
            ->where('entity_type', 'counselling_case')
            ->where('entity_id', '10')
            ->where('action', 'archived')
            ->countAllResults();
        $this->assertSame(1, $audit);
    }

    public function testArchiveHeldRecordThrows409AndPreservesRow(): void
    {
        $archive = $this->makeArchiveService();
        $this->db->table('archive_records')->insert([
            'branch_id'         => 1,
            'record_kind'       => 'legal_hold',
            'module'            => 'guidance',
            'unit'              => 'guidance',
            'entity_type'       => 'counselling_case',
            'entity_id'         => 11,
            'record_ref'        => 'GC-2026-011',
            'state'             => 'active',
            'reason'            => 'Pending investigation',
            'reference_code'    => 'HOLD-011',
            'is_active'         => 1,
            'placed_by_user_id' => 2,
            'placed_at'         => '2026-12-01 00:00:00',
            'created_at'        => '2026-12-01 00:00:00',
            'updated_at'        => '2026-12-01 00:00:00',
        ]);

        try {
            $archive->archive('counselling_case', 11, 'Attempt to archive held case');
            $this->fail('Expected RuntimeException with code 409 for active legal hold.');
        } catch (RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
            $this->assertStringContainsString('legal hold', strtolower($e->getMessage()));
        }

        $row = $this->db->table('counselling_cases')->where('id', 11)->get()->getRowArray();
        $this->assertNull($row['deleted_at']);
    }

    public function testArchiveCrossDepartmentThrows403AndPreservesRow(): void
    {
        $this->actor['role'] = 'clinic_admin';
        $archive = $this->makeArchiveService();

        try {
            $archive->archive('counselling_case', 10, 'Cross department archive attempt');
            $this->fail('Expected RuntimeException with code 403 for cross-department archive.');
        } catch (RuntimeException $e) {
            $this->assertSame(403, $e->getCode());
        }

        $row = $this->db->table('counselling_cases')->where('id', 10)->get()->getRowArray();
        $this->assertNull($row['deleted_at']);
    }

    private function makeArchiveService(): ArchiveService
    {
        $policy = new ArchiveAccessPolicy(fn (): array => $this->actor);
        $audit = new AuditService(new AuditEventModel($this->db), db: $this->db);
        $retention = new RetentionPolicyService($this->db, $audit, $policy);
        $holds = new LegalHoldService($this->db, $audit, $policy);

        return new ArchiveService($this->db, $audit, $policy, $retention, $holds);
    }

    private function installSchema(): void
    {
        $now = '2026-12-01 00:00:00';
        foreach ([
            'CREATE TABLE branches (id INTEGER PRIMARY KEY, is_active INTEGER DEFAULT 1, deleted_at TEXT NULL)',
            'CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER NOT NULL, event_type TEXT NOT NULL, entity_type TEXT NOT NULL, entity_id TEXT NOT NULL, actor_user_id INTEGER NULL, actor_role TEXT NULL, actor_ip TEXT NULL, action TEXT NOT NULL, payload_json TEXT NULL, prev_hash TEXT NOT NULL, curr_hash TEXT NOT NULL, hash_version INTEGER NOT NULL DEFAULT 2, occurred_at TEXT NOT NULL)',
            'CREATE TABLE archive_retention_policies (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER NOT NULL, module TEXT NOT NULL, entity_type TEXT NOT NULL, retention_years INTEGER NULL, disposition_action TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NULL, updated_at TEXT NULL)',
            'CREATE TABLE archive_records (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER NOT NULL, record_kind TEXT NOT NULL DEFAULT \'archive\', module TEXT NOT NULL, entity_type TEXT NOT NULL, entity_id INTEGER NOT NULL, record_ref TEXT NOT NULL, unit TEXT NULL, state TEXT NOT NULL, reason TEXT NOT NULL, reference_code TEXT NULL, placed_by_user_id INTEGER NULL, placed_at TEXT NULL, lifted_by_user_id INTEGER NULL, lifted_at TEXT NULL, lift_reason TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1, archived_by_user_id INTEGER NULL, archived_at TEXT NULL, restored_by_user_id INTEGER NULL, restored_at TEXT NULL, restore_reason TEXT NULL, retention_policy_id INTEGER NULL, retention_due_at TEXT NULL, metadata_json TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)',
            'CREATE TABLE counselling_cases (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER NOT NULL, person_id INTEGER NOT NULL, counsellor_user_id INTEGER NOT NULL, case_number TEXT NOT NULL, category TEXT NULL, status TEXT NOT NULL, title TEXT NULL, deleted_at TEXT NULL, opened_at TEXT NULL, closed_at TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)',
        ] as $sql) {
            $this->db->query($sql);
        }

        $this->db->table('branches')->insert(['id' => 1, 'is_active' => 1]);
        $this->db->table('counselling_cases')->insertBatch([
            ['id' => 10, 'branch_id' => 1, 'person_id' => 17, 'counsellor_user_id' => 9, 'case_number' => 'GC-2026-010', 'status' => 'closed', 'opened_at' => $now, 'closed_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 11, 'branch_id' => 1, 'person_id' => 18, 'counsellor_user_id' => 9, 'case_number' => 'GC-2026-011', 'status' => 'closed', 'opened_at' => $now, 'closed_at' => $now, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }
}
