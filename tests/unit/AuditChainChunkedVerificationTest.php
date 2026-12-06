<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Audit\AuditHash;
use App\Services\Audit\AuditService;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\FreshDatabaseTestCase;

/**
 * verifyChain() must stream a long ledger correctly across chunk boundaries.
 *
 * It previously called findAll() on the whole tenant ledger, which is unbounded memory on an
 * admin-reachable endpoint. It now pages by `id > lastId` in chunks of 1000 and feeds a generator to
 * AuditHash::verify(), which already accepts any iterable and carries the expected-hash state across
 * the loop.
 *
 * These tests exist because the risky part of that change is the boundary, not the happy path: a
 * ledger shorter than one chunk cannot distinguish keyset paging from a plain findAll(). So the main
 * cases deliberately span more than one chunk, and one corrupts a row in the SECOND chunk.
 *
 * Each test uses its own tenant because audit_events is append-only — a trigger rejects DELETE, so
 * there is no per-test cleanup available.
 */
final class AuditChainChunkedVerificationTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private function tenant(int $id): void
    {
        // audit_events.tenant_id is a foreign key to tenants.
        if ($this->db->table('tenants')->where('id', $id)->countAllResults() === 0) {
            $this->db->table('tenants')->insert([
                'id'         => $id,
                'slug'       => 'audit_chunk_' . $id . '_' . uniqid(),
                'name'       => 'Synthetic audit chunk tenant',
                'is_active'  => 1,
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * Build and insert a valid v2 hash chain, optionally with one deliberately broken row.
     *
     * v2 is required: a database trigger rejects new audit rows with hash_version 1.
     *
     * The break is built in rather than applied afterwards because audit_events is append-only — a
     * trigger rejects UPDATE as well as DELETE. `$corruptAt` writes a bogus curr_hash for that row
     * while leaving the chain value untouched, so exactly one row is invalid.
     *
     * @return list<array<string, mixed>>
     */
    private function seedChain(int $tenant, int $count, ?int $corruptAt = null): array
    {
        $this->tenant($tenant);

        $prev = AuditHash::GENESIS;
        $occurredAt = '2026-01-01 00:00:00';
        $rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $event = [
                'tenant_id'     => $tenant,
                'event_type'    => 'test.chunked',
                'entity_type'   => 'test',
                'entity_id'     => (string) $i,
                'actor_user_id' => 1,
                'actor_role'    => 'admin',
                'actor_ip'      => '127.0.0.1',
                'action'        => 'create',
                'payload_json'  => '{}',
                'prev_hash'     => $prev,
                'hash_version'  => 2,
                'occurred_at'   => $occurredAt,
            ];
            $computed = AuditHash::compute($event);
            if ($corruptAt !== null && $i === $corruptAt) {
                // A bogus curr_hash that still advances the chain: uq_audit_tenant_prev_hash is unique
                // on (tenant_id, prev_hash), so the next row cannot reuse this row's prev_hash.
                $event['curr_hash'] = str_repeat('a', 64);
                $prev = $event['curr_hash'];
            } else {
                $event['curr_hash'] = $computed;
                $prev = $computed;
            }
            $rows[] = $event;
        }

        foreach (array_chunk($rows, 200) as $batch) {
            $this->db->table('audit_events')->insertBatch($batch);
        }

        return $rows;
    }

    private function service(): AuditService
    {
        return new AuditService(null, $this->db);
    }

    private function duringQueries(callable $listener, callable $operation): mixed
    {
        Events::on('DBQuery', $listener);
        try {
            return $operation();
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    /**
     * The memory property itself: no audit_events SELECT may be unbounded.
     *
     * The behavioural tests above pass under the old findAll() implementation too, because chunked
     * streaming is semantically identical. This assertion is what actually pins the fix — it fails if
     * verification goes back to loading the whole tenant ledger in one query.
     */
    public function testVerificationNeverFetchesAnUnboundedLedger(): void
    {
        $tenant = 4247;
        $this->seedChain($tenant, 1200);

        $unbounded = [];
        $listener = function ($query) use (&$unbounded): void {
            $sql = $query->getQuery();
            if (!str_contains($sql, 'audit_events') || !str_contains($sql, 'SELECT')) {
                return;
            }
            if (!str_contains($sql, 'LIMIT')) {
                $unbounded[] = $sql;
            }
        };

        $this->duringQueries($listener, fn () => $this->service()->verifyChain($tenant));

        self::assertSame(
            [],
            $unbounded,
            'verifyChain() must never issue an unbounded audit_events SELECT: ' . implode(' | ', $unbounded)
        );
    }

    public function testALedgerSpanningMultipleChunksVerifiesCompletely(): void
    {
        $tenant = 4242;
        $this->seedChain($tenant, 1200);

        $result = $this->service()->verifyChain($tenant);

        self::assertTrue($result['valid'], 'A chain longer than one chunk must verify end to end.');
        self::assertSame(1200, $result['verified_count'], 'Every event must be visited exactly once.');
        self::assertNull($result['broken_id']);
    }

    /**
     * The decisive assertion: a break in the second chunk must still be found, which it would not be
     * if the keyset cursor skipped or duplicated rows at the boundary.
     */
    public function testACorruptionBeyondTheFirstChunkIsStillDetected(): void
    {
        $tenant = 4243;
        // Break the 1100th event, i.e. 100 rows into the second chunk.
        $this->seedChain($tenant, 1200, 1100);

        $brokenId = (int) $this->db->table('audit_events')
            ->where('tenant_id', $tenant)
            ->where('entity_id', '1100')
            ->get()
            ->getRowArray()['id'];

        $result = $this->service()->verifyChain($tenant);

        self::assertFalse($result['valid'], 'A corrupted row in the second chunk must be detected.');
        self::assertSame($brokenId, (int) $result['broken_id'], 'The break must be reported at the exact row.');
        self::assertSame(1099, $result['verified_count'], 'Verification must stop at the broken row.');
    }

    public function testAnEmptyLedgerIsValid(): void
    {
        $tenant = 4244;
        $this->tenant($tenant);

        $result = $this->service()->verifyChain($tenant);

        self::assertTrue($result['valid']);
        self::assertSame(0, $result['verified_count']);
        self::assertNull($result['broken_id']);
    }

    public function testAnotherTenantsLedgerIsNotVerified(): void
    {
        $this->seedChain(4245, 5);
        $this->tenant(4246);

        $result = $this->service()->verifyChain(4246);

        self::assertTrue($result['valid']);
        self::assertSame(0, $result['verified_count'], 'A different tenant must contribute no events.');
    }
}
