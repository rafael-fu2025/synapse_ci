<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\BranchModel;
use App\Models\UserModel;
use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * Executing proof of fail-closed automatic tenant scoping on BranchModel (Phase 1.3).
 */
final class TenantModelAutoScopeTest extends CIUnitTestCase
{
    private BaseConnection $sqlite;
    private BranchModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sqlite = Database::connect([
            'DBDriver'    => 'SQLite3',
            'database'    => ':memory:',
            'DBPrefix'    => '',
            'DBDebug'     => true,
            'foreignKeys' => true,
        ], false);

        $this->sqlite->query(
            'CREATE TABLE tenant_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id INTEGER NOT NULL,
                label TEXT NOT NULL,
                deleted_at TEXT NULL
            )'
        );
        $this->sqlite->query(
            'CREATE TABLE user_accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id INTEGER NOT NULL,
                person_id INTEGER NULL,
                username TEXT NOT NULL,
                email TEXT NULL,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL,
                status TEXT NOT NULL,
                auth_version INTEGER NOT NULL DEFAULT 1,
                last_login_at TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )'
        );

        $this->model = new class ($this->sqlite) extends BranchModel {
            protected $table = 'tenant_items';
            protected $primaryKey = 'id';
            protected $useAutoIncrement = true;
            protected $returnType = 'array';
            protected $useSoftDeletes = true;
            protected $allowedFields = ['branch_id', 'label'];
            protected $useTimestamps = false;
            protected $deletedField = 'deleted_at';
        };

        CurrentBranch::set(1);
        $this->sqlite->table('tenant_items')->insertBatch([
            ['id' => 10, 'branch_id' => 1, 'label' => 'Tenant 1 Alpha'],
            ['id' => 20, 'branch_id' => 2, 'label' => 'Tenant 2 Secret'],
        ]);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        parent::tearDown();
    }

    public function testUnscopedReadsNeverLeakCrossTenantRows(): void
    {
        CurrentBranch::set(1);

        self::assertNotNull($this->model->find(10));
        self::assertNull($this->model->find(20), 'find() without scoped() must fail closed for another tenant.');

        $all = $this->model->findAll();
        self::assertCount(1, $all);
        self::assertSame(10, (int) $all[0]['id']);

        $first = $this->model->where('id', 20)->first();
        self::assertNull($first, 'first() without scoped() must not return another tenant row.');
    }

    public function testUnscopedUpdateAndDeleteCannotMutateAnotherTenantRow(): void
    {
        CurrentBranch::set(1);

        $this->model->update(20, ['label' => 'TAMPERED']);
        $raw = $this->sqlite->table('tenant_items')->where('id', 20)->get()->getRowArray();
        self::assertSame('Tenant 2 Secret', $raw['label'], 'update() without scoped() must not overwrite another tenant row.');

        $this->model->delete(20);
        $rawAfterDelete = $this->sqlite->table('tenant_items')->where('id', 20)->get()->getRowArray();
        self::assertNull($rawAfterDelete['deleted_at'], 'delete() without scoped() must not soft-delete another tenant row.');
    }

    public function testWithoutTenantScopeAppliesToOneQueryOnlyAndExplicitScopedOverridesActiveTenant(): void
    {
        CurrentBranch::set(1);

        $cross = $this->model->withoutBranchScope()->find(20);
        self::assertNotNull($cross);
        self::assertSame('Tenant 2 Secret', $cross['label']);

        // Next call must be automatically scoped again (opt-out is strictly single-use).
        self::assertNull($this->model->find(20));

        // Explicit scoped(2) must work without colliding with active tenant 1.
        $explicit = $this->model->scoped(2)->find(20);
        self::assertNotNull($explicit);
        self::assertSame('Tenant 2 Secret', $explicit['label']);
    }

    public function testUserModelUpdateEnforcesTenantScopeAndIncrementsAuthVersion(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->sqlite->table('user_accounts')->insertBatch([
            [
                'id'            => 1,
                'branch_id'     => 1,
                'username'      => 't1_user',
                'password_hash' => 'old_hash_1',
                'role'          => 'student',
                'status'        => 'active',
                'auth_version'  => 1,
                'created_at'    => $now,
                'updated_at'    => $now,
            ],
            [
                'id'            => 2,
                'branch_id'     => 2,
                'username'      => 't2_user',
                'password_hash' => 'old_hash_2',
                'role'          => 'student',
                'status'        => 'active',
                'auth_version'  => 1,
                'created_at'    => $now,
                'updated_at'    => $now,
            ],
        ]);

        CurrentBranch::set(1);
        $userModel = new UserModel($this->sqlite);

        // Attempt cross-tenant password update on tenant 2 user -> must NOT modify tenant 2 row.
        $userModel->update(2, ['password_hash' => 'hijacked']);
        $t2 = $this->sqlite->table('user_accounts')->where('id', 2)->get()->getRowArray();
        self::assertSame('old_hash_2', $t2['password_hash']);
        self::assertSame(1, (int) $t2['auth_version']);

        // Same-tenant password update -> updates password AND increments auth_version.
        $userModel->update(1, ['password_hash' => 'new_hash_1']);
        $t1 = $this->sqlite->table('user_accounts')->where('id', 1)->get()->getRowArray();
        self::assertSame('new_hash_1', $t1['password_hash']);
        self::assertSame(2, (int) $t1['auth_version']);
    }
}
