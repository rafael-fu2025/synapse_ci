<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceFormContextPolicy;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use DomainException;

final class GuidanceFormContextEpisodeOwnerTest extends CIUnitTestCase
{
    protected $db = null;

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

        $this->installConsolidatedSchema();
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

    public function testEpisodeOwnerWithConsolidatedCounsellorUserIdIsAllowedAndOthersDenied(): void
    {
        $policy = new GuidanceFormContextPolicy($this->db);

        $instance = [
            'id'                  => 50,
            'branch_id'           => 1,
            'form_definition_id'  => 1,
            'definition_revision_id' => 1,
            'person_id'           => 17,
            'case_id'             => null,
            'session_id'          => null,
            'episode_id'          => 10,
            'appointment_id'      => null,
            'referral_id'         => null,
            'intake_id'           => null,
            'created_by_user_id'  => 9,
        ];

        $ownerCtx = $policy->assertInstanceAccess($instance, ['id' => 9, 'branch_id' => 1], false);
        $this->assertSame(10, (int) $ownerCtx['episode_id']);

        try {
            $policy->assertInstanceAccess($instance, ['id' => 10, 'branch_id' => 1], false);
            $this->fail('Expected 403 for unassigned counsellor.');
        } catch (DomainException $e) {
            $this->assertSame(403, $e->getCode());
        }
    }

    private function installConsolidatedSchema(): void
    {
        foreach ([
            'CREATE TABLE branches (id INTEGER PRIMARY KEY, is_active INTEGER DEFAULT 1, deleted_at TEXT NULL)',
            'CREATE TABLE roles (id INTEGER PRIMARY KEY, role_name TEXT NOT NULL)',
            'CREATE TABLE permissions (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL)',
            'CREATE TABLE role_permissions (role TEXT NOT NULL, permission_id INTEGER NOT NULL)',
            'CREATE TABLE university_users (id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, kind TEXT NOT NULL, deleted_at TEXT NULL)',
            'CREATE TABLE user_accounts (id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, person_id INTEGER NULL, username TEXT NOT NULL, role TEXT NOT NULL, status TEXT NOT NULL, auth_version INTEGER NOT NULL DEFAULT 1, deleted_at TEXT NULL)',
            'CREATE TABLE unit_staff (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER NOT NULL, staff_kind TEXT NOT NULL, user_id INTEGER NULL, person_id INTEGER NULL, unit TEXT NOT NULL, status TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1, credential_tier TEXT NULL, license_number TEXT NULL, credential_expiry TEXT NULL, professional_standing TEXT NULL, service_scope_json TEXT NULL, deleted_at TEXT NULL)',
            'CREATE TABLE guidance_form_definitions (id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, internal_key TEXT NOT NULL, form_code TEXT NOT NULL, canonical_title TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1, deleted_at TEXT NULL)',
            'CREATE TABLE counselling_cases (id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, person_id INTEGER NOT NULL, counsellor_user_id INTEGER NOT NULL, status TEXT NOT NULL, deleted_at TEXT NULL)',
            'CREATE TABLE guidance_call_slips (id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, person_id INTEGER NOT NULL, episode_id INTEGER NULL, form_instance_id INTEGER NULL, deleted_at TEXT NULL)',
            'CREATE TABLE appointments (id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL, person_id INTEGER NOT NULL, episode_id INTEGER NULL, form_instance_id INTEGER NULL, unit TEXT NOT NULL, deleted_at TEXT NULL)',
        ] as $sql) {
            $this->db->query($sql);
        }

        $this->db->table('branches')->insert(['id' => 1, 'is_active' => 1]);
        $this->db->table('permissions')->insertBatch([
            ['id' => 1, 'code' => 'guidance.cases.read'],
            ['id' => 2, 'code' => 'guidance.call_slips.issue'],
        ]);
        $this->db->table('role_permissions')->insertBatch([
            ['role' => 'counsellor', 'permission_id' => 1],
            ['role' => 'counsellor', 'permission_id' => 2],
        ]);
        $this->db->table('university_users')->insertBatch([
            ['id' => 9, 'branch_id' => 1, 'kind' => 'employee'],
            ['id' => 10, 'branch_id' => 1, 'kind' => 'employee'],
            ['id' => 17, 'branch_id' => 1, 'kind' => 'student'],
        ]);
        $this->db->table('user_accounts')->insertBatch([
            ['id' => 9, 'branch_id' => 1, 'person_id' => 9, 'username' => 'c1', 'role' => 'counsellor', 'status' => 'active'],
            ['id' => 10, 'branch_id' => 1, 'person_id' => 10, 'username' => 'c2', 'role' => 'counsellor', 'status' => 'active'],
        ]);
        $this->db->table('unit_staff')->insertBatch([
            ['branch_id' => 1, 'staff_kind' => 'practitioner', 'user_id' => 9, 'person_id' => 9, 'unit' => 'guidance', 'status' => 'active', 'is_active' => 1, 'credential_tier' => 'licensed_counselor', 'professional_standing' => 'active'],
            ['branch_id' => 1, 'staff_kind' => 'practitioner', 'user_id' => 10, 'person_id' => 10, 'unit' => 'guidance', 'status' => 'active', 'is_active' => 1, 'credential_tier' => 'licensed_counselor', 'professional_standing' => 'active'],
        ]);
        $this->db->table('guidance_form_definitions')->insert([
            'id' => 1, 'branch_id' => 1, 'internal_key' => 'guidance_call_slip', 'form_code' => 'F-OGC-GSP-CSP-007-00', 'canonical_title' => 'Guidance Call Slip', 'is_active' => 1,
        ]);
        $this->db->table('counselling_cases')->insert([
            'id' => 10, 'branch_id' => 1, 'person_id' => 17, 'counsellor_user_id' => 9, 'status' => 'open',
        ]);
    }
}
