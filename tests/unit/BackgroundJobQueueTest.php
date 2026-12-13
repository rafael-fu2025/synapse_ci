<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CurrentBranch;
use App\Services\Push\PushPublisher;
use App\Services\Queue\BackgroundJobQueue;
use App\Services\Queue\JobInterface;
use App\Services\Queue\Jobs\PushFanoutJob;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;
use Tests\Support\FreshDatabaseTestCase;

/**
 * Integration tests for the persistent MariaDB BackgroundJobQueue, worker retry + DLQ,
 * >8-recipient asynchronous push fanout (Phase 2 / PERF-01), and Docker stack contracts.
 */
final class BackgroundJobQueueTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        parent::setUp();
        CurrentBranch::set(1);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        parent::tearDown();
    }

    public function testEnqueueDeduplicatesByTenantAndIdempotencyKey(): void
    {
        $queue = new BackgroundJobQueue($this->db);
        self::assertTrue($queue->isReady());

        $key = 'push-batch-' . bin2hex(random_bytes(4));
        $firstId = $queue->enqueue(1, PushFanoutJob::class, ['notification_ids' => [1, 2]], 'idem_test', $key);
        $secondId = $queue->enqueue(1, PushFanoutJob::class, ['notification_ids' => [1, 2]], 'idem_test', $key);

        self::assertSame($firstId, $secondId);

        // Distinct tenant can reuse the same idempotency key independently.
        $tenant2Id = $queue->enqueue(2, PushFanoutJob::class, ['notification_ids' => [1, 2]], 'idem_test', $key);
        self::assertNotSame($firstId, $tenant2Id);
    }

    public function testPushFanoutJobDeliversAll25RecipientsBeyondTheSync8Cap(): void
    {
        $deliveredUsers = [];

        $makeAudience = static function (int $tenant, array $ids): array {
            $rows = [];
            foreach ($ids as $id) {
                $rows[] = [
                    'id'                => $id,
                    'branch_id'         => $tenant,
                    'recipient_user_id' => 1000 + $id,
                    'type'              => 'announcement_published',
                    'announcement_id'   => 7,
                ];
            }

            return $rows;
        };

        $makePublisher = static function (BaseConnection $db) use (&$deliveredUsers, $makeAudience): PushPublisher {
            return new PushPublisher(
                db: $db,
                recipients: $makeAudience,
                permitted: static fn (int $t, int $u, array $ids): bool => true,
                send: static function (int $t, int $u, array $msg) use (&$deliveredUsers): bool {
                    $deliveredUsers[] = $u;

                    return true;
                },
                enabled: true,
                clock: static fn (): float => 100.0
            );
        };

        // 1. Synchronous web request delivers first 8 and records the remaining 17 as skipped.
        $syncPublisher = $makePublisher($this->db);
        $allIds = range(1, 25);
        $syncPublisher->publishCommitted(1, $allIds);
        self::assertCount(8, $deliveredUsers);
        self::assertSame(range(9, 25), $syncPublisher->skippedNotificationIds());

        // 2. Hand overflow off to BackgroundJobQueue and process via worker -> PushFanoutJob chunks
        //    the remaining 17 recipients and delivers EVERY single one (total 25 / 25).
        $queue = new BackgroundJobQueue($this->db, [
            PushFanoutJob::class => static fn (): JobInterface => new PushFanoutJob($makePublisher),
        ]);
        $jobId = $syncPublisher->drainSkippedToQueue($queue, 1);
        self::assertNotNull($jobId);
        self::assertSame([], $syncPublisher->skippedNotificationIds());

        $stats = $queue->work(['notifications'], maxJobs: 5, stopWhenEmpty: true, tenantId: 1);
        self::assertSame(1, $stats['completed']);
        self::assertSame(0, $stats['dlq']);

        sort($deliveredUsers);
        self::assertSame(
            array_map(static fn (int $id): int => 1000 + $id, $allIds),
            $deliveredUsers,
            'All 25 recipients must be delivered across sync + async PushFanoutJob chunks with zero silent drops.'
        );
    }

    public function testFailingJobRetriesThenMovesAtomicallyToDeadLetterQueue(): void
    {
        $failingJob = new class () implements JobInterface {
            public function handle(int $tenantId, array $payload, BaseConnection $db): void
            {
                throw new RuntimeException('Simulated SMTP outage');
            }
        };

        $jobClass = $failingJob::class;
        $queue = new BackgroundJobQueue($this->db, [
            $jobClass => static fn (): JobInterface => $failingJob,
        ]);

        $queueName = 'dlq_test_' . bin2hex(random_bytes(3));
        $jobId = $queue->enqueue(1, $jobClass, ['attempt_test' => true], $queueName, null, maxAttempts: 2);

        // Attempt 1 fails -> requeued with future backoff available_at
        $first = $queue->processNext([$queueName], 1);
        self::assertNotNull($first);
        self::assertSame('requeued', $first['outcome']);

        $queuedRow = $this->db->table('background_jobs')
            ->where('branch_id', 1)
            ->where('id', $jobId)
            ->get()
            ->getRowArray();
        self::assertNotNull($queuedRow);
        self::assertSame('queued', $queuedRow['status']);
        self::assertSame(1, (int) $queuedRow['attempts']);

        // Fast-forward available_at so attempt 2 runs immediately -> exhausts max_attempts -> DLQ
        $this->db->table('background_jobs')
            ->where('branch_id', 1)
            ->where('id', $jobId)
            ->update(['available_at' => gmdate('Y-m-d H:i:s', time() - 5)]);

        $second = $queue->processNext([$queueName], 1);
        self::assertNotNull($second);
        self::assertSame('dlq', $second['outcome']);

        $stillActive = $this->db->table('background_jobs')
            ->where('branch_id', 1)
            ->where('id', $jobId)
            ->whereIn('status', ['queued', 'processing'])
            ->countAllResults();
        self::assertSame(0, $stillActive, 'Exhausted job must no longer be queued or processing in background_jobs.');

        $dlqRow = $this->db->table('background_jobs')
            ->where('branch_id', 1)
            ->where('id', $jobId)
            ->where('status', 'failed_dlq')
            ->get()
            ->getRowArray();
        self::assertNotNull($dlqRow, 'Exhausted job must transition to failed_dlq status in background_jobs.');
        self::assertSame(2, (int) $dlqRow['attempts']);
        self::assertSame(RuntimeException::class, $dlqRow['error_class']);
        // Error summary stores class + file:line only (never raw exception messages that could carry PII).
        self::assertStringNotContainsString('Simulated SMTP outage', (string) $dlqRow['error_summary']);
    }

    public function testDockerStackDefinesPhp83MariaDb1011RedisAndWorker(): void
    {
        $dockerfile = (string) file_get_contents(ROOTPATH . 'Dockerfile');
        self::assertStringContainsString('FROM php:8.3-fpm', $dockerfile);
        self::assertStringContainsString('pecl install redis', $dockerfile);
        self::assertStringContainsString('texlive-latex-base', $dockerfile);

        $compose = (string) file_get_contents(ROOTPATH . 'docker-compose.yml');
        self::assertStringContainsString('mariadb:10.11', $compose);
        self::assertStringContainsString('redis:7.4-alpine', $compose);
        self::assertStringContainsString('queue:work', $compose);
        self::assertFileExists(ROOTPATH . 'docker/nginx.conf');
        self::assertFileExists(ROOTPATH . '.dockerignore');
    }
}
