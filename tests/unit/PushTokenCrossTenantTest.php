<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Push\PushTokenService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use RuntimeException;

/**
 * Executing coverage for the SEC-06 cross-tenant push-token guards.
 *
 * Before the fix, `register()` looked the token up globally (the table has a UNIQUE key on `token`),
 * then reassigned the row's tenant_id/user_id to whoever presented it — so a caller in tenant B could
 * take over a device token belonging to tenant A. The LAN retirement query was likewise unscoped, so a
 * client-supplied installation_id could revoke another tenant's activations.
 */
final class PushTokenCrossTenantTest extends CIUnitTestCase
{
    private BaseConnection $conn;

    private const TOKEN = 'device-token-abcdefghijklmnopqrstuvwxyz-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->conn = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBDebug'  => true,
        ], false);

        $this->conn->query('CREATE TABLE push_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            token TEXT NOT NULL,
            platform TEXT NOT NULL,
            device_label TEXT NULL,
            created_ip TEXT NULL,
            last_used_at TEXT NULL,
            revoked_at TEXT NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL,
            installation_id TEXT NULL,
            api_family_id TEXT NULL,
            team_workspace_capable INTEGER NULL,
            audience TEXT NULL,
            registration_id TEXT NULL,
            scope_version INTEGER NULL,
            deployment_id TEXT NULL,
            active_lan_installation_id TEXT NULL
        )');
    }

    private function service(): PushTokenService
    {
        return new PushTokenService(db: $this->conn);
    }

    public function testTenantACanRegisterItsOwnToken(): void
    {
        $result = $this->service()->register(
            ['tenant_id' => 1, 'id' => 5],
            self::TOKEN,
            'android',
            'Pixel',
            '127.0.0.1'
        );

        self::assertTrue($result['registered']);

        $row = $this->conn->table('push_tokens')->where('token', self::TOKEN)->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame(1, (int) $row['tenant_id']);
        self::assertSame(5, (int) $row['user_id']);
    }

    public function testTenantBCannotTakeOverATenantAToken(): void
    {
        $this->service()->register(
            ['tenant_id' => 1, 'id' => 5],
            self::TOKEN,
            'android',
            'Pixel',
            '127.0.0.1'
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(409);

        $this->service()->register(
            ['tenant_id' => 2, 'id' => 9],
            self::TOKEN,
            'android',
            'Attacker',
            '10.0.0.9'
        );
    }

    public function testTenantATokenIsNotReassignedAfterTheRejectedAttempt(): void
    {
        $this->service()->register(
            ['tenant_id' => 1, 'id' => 5],
            self::TOKEN,
            'android',
            'Pixel',
            '127.0.0.1'
        );

        try {
            $this->service()->register(
                ['tenant_id' => 2, 'id' => 9],
                self::TOKEN,
                'android',
                'Attacker',
                '10.0.0.9'
            );
            self::fail('Cross-tenant takeover must be rejected.');
        } catch (RuntimeException $e) {
            self::assertSame(409, $e->getCode());
        }

        $row = $this->conn->table('push_tokens')->where('token', self::TOKEN)->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame(1, (int) $row['tenant_id'], 'Ownership must remain with tenant A.');
        self::assertSame(5, (int) $row['user_id'], 'Ownership must remain with user 5.');
    }

    public function testSameTenantCanRefreshItsOwnToken(): void
    {
        $this->service()->register(
            ['tenant_id' => 1, 'id' => 5],
            self::TOKEN,
            'android',
            'Pixel',
            '127.0.0.1'
        );

        $result = $this->service()->register(
            ['tenant_id' => 1, 'id' => 5],
            self::TOKEN,
            'ios',
            'Pixel renamed',
            '127.0.0.2'
        );

        self::assertTrue($result['registered'], 'Same-tenant refresh must still be allowed.');

        $rows = $this->conn->table('push_tokens')->where('token', self::TOKEN)->get()->getResultArray();
        self::assertCount(1, $rows, 'Refresh must update the existing row, not insert a second one.');
        self::assertSame('ios', $rows[0]['platform']);
    }

    /**
     * Also verifies the UPDATE path itself stays explicitly tenant-scoped (tenant_id predicate on
     * push_tokens updates, clearing the obsolete #push_tokens#2 allowlist exemption).
     */
    public function testUpdatePathIsTenantScoped(): void
    {
        $source = file_get_contents(APPPATH . 'Services/Push/PushTokenService.php');
        self::assertIsString($source);

        self::assertStringContainsString(
            "->where('id', (int) \$existing['id'])->where('tenant_id', \$tenant)->update(\$values)",
            $source,
            'Device token update must remain explicitly scoped to tenant_id.'
        );
    }
}
