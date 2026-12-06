<?php

declare(strict_types=1);

namespace App\Services\Queue;

use App\Services\CurrentTenant;
use App\Services\Database\SchemaCapabilities;
use App\Services\Logging\SafeExceptionLogger;
use Closure;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Persistent MariaDB-backed asynchronous job queue with exponential backoff retries
 * and a dead-letter queue (`background_jobs_failed`).
 *
 * Designed for off-request mobile push fanout (>8 recipients, PERF-01), SMTP evaluation
 * invitations, and other long external I/O without blocking web workers.
 */
final class BackgroundJobQueue
{
    private BaseConnection $db;

    /** @var array<string, Closure(): JobInterface> */
    private array $factories;

    /**
     * @param array<string, callable(): JobInterface> $factories Optional test/DI job factories keyed by class-string
     */
    public function __construct(?BaseConnection $db = null, array $factories = [])
    {
        $this->db = $db ?? Database::connect();
        $this->factories = [];
        foreach ($factories as $class => $factory) {
            $this->factories[$class] = Closure::fromCallable($factory);
        }
    }

    public function isReady(): bool
    {
        return SchemaCapabilities::tableExists($this->db, 'background_jobs')
            && SchemaCapabilities::tableExists($this->db, 'background_jobs_failed');
    }

    /**
     * Enqueue a job atomically, deduplicating on `(tenant_id, idempotency_key)` when provided.
     *
     * @param class-string<JobInterface> $jobClass
     * @param array<string, mixed> $payload
     */
    public function enqueue(
        int $tenantId,
        string $jobClass,
        array $payload,
        string $queue = 'default',
        ?string $idempotencyKey = null,
        int $maxAttempts = 3,
        int $delaySeconds = 0
    ): int {
        if ($tenantId < 1) {
            throw new InvalidArgumentException('Background jobs require a valid tenant ID.', 422);
        }
        if (! is_a($jobClass, JobInterface::class, true)) {
            throw new InvalidArgumentException('Job class must implement ' . JobInterface::class . '.', 422);
        }
        $cleanQueue = trim($queue) !== '' ? substr(trim($queue), 0, 64) : 'default';
        $cleanIdem = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? substr(trim($idempotencyKey), 0, 128)
            : null;

        if ($cleanIdem !== null) {
            $existing = $this->db->table('background_jobs')
                ->select('id')
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', $cleanIdem)
                ->get(1)
                ->getRowArray();
            if ($existing !== null) {
                return (int) $existing['id'];
            }
        }

        $now = gmdate('Y-m-d H:i:s');
        $availableAt = gmdate('Y-m-d H:i:s', time() + max(0, $delaySeconds));
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $ok = $this->db->table('background_jobs')->insert([
            'tenant_id'       => $tenantId,
            'queue'           => $cleanQueue,
            'job_class'       => $jobClass,
            'payload_json'    => $encoded,
            'idempotency_key' => $cleanIdem,
            'status'          => 'queued',
            'attempts'        => 0,
            'max_attempts'    => max(1, min(20, $maxAttempts)),
            'available_at'    => $availableAt,
            'reserved_at'     => null,
            'completed_at'    => null,
            'last_error'      => null,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        if (! $ok) {
            throw new RuntimeException('Unable to enqueue background job.', 503);
        }

        return (int) $this->db->insertID();
    }

    /**
     * Claim and process the next available job from `$queues`.
     *
     * @param list<string> $queues
     * @return array{id: int, tenant_id: int, queue: string, job_class: string, outcome: 'completed'|'requeued'|'dlq'}|null
     */
    public function processNext(array $queues = ['notifications', 'emails', 'default'], ?int $tenantId = null): ?array
    {
        $cleanQueues = array_values(array_filter(array_map('trim', $queues), static fn (string $q): bool => $q !== ''));
        if ($cleanQueues === []) {
            $cleanQueues = ['default'];
        }

        $job = $this->claimNext($cleanQueues, $tenantId);
        if ($job === null) {
            return null;
        }

        $jobId = (int) $job['id'];
        $jobTenant = (int) $job['tenant_id'];
        $jobClass = (string) $job['job_class'];
        $attempts = (int) $job['attempts'];
        $maxAttempts = max(1, (int) $job['max_attempts']);

        $previousTenant = CurrentTenant::id();
        CurrentTenant::set($jobTenant);

        try {
            $payload = json_decode((string) $job['payload_json'], true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($payload)) {
                throw new RuntimeException('Background job payload must decode to an array.');
            }
            $handler = $this->resolveHandler($jobClass);
            $handler->handle($jobTenant, $payload, $this->db);

            $now = gmdate('Y-m-d H:i:s');
            $this->db->table('background_jobs')
                ->where('tenant_id', $jobTenant)
                ->where('id', $jobId)
                ->update([
                    'status'       => 'completed',
                    'completed_at' => $now,
                    'last_error'   => null,
                    'updated_at'   => $now,
                ]);

            return [
                'id'        => $jobId,
                'tenant_id' => $jobTenant,
                'queue'     => (string) $job['queue'],
                'job_class' => $jobClass,
                'outcome'   => 'completed',
            ];
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'queue.worker.job_failed', [
                'job_id'    => $jobId,
                'tenant_id' => $jobTenant,
                'queue'     => (string) $job['queue'],
                'attempts'  => $attempts,
            ], 'error');

            $outcome = $this->handleFailure($job, $attempts, $maxAttempts, $e);

            return [
                'id'        => $jobId,
                'tenant_id' => $jobTenant,
                'queue'     => (string) $job['queue'],
                'job_class' => $jobClass,
                'outcome'   => $outcome,
            ];
        } finally {
            CurrentTenant::set($previousTenant);
        }
    }

    /**
     * Process jobs in a loop until `$maxJobs` is reached or queues drain (when `$stopWhenEmpty` is true).
     *
     * @param list<string> $queues
     * @return array{processed: int, completed: int, requeued: int, dlq: int}
     */
    public function work(
        array $queues = ['notifications', 'emails', 'default'],
        int $maxJobs = 0,
        bool $stopWhenEmpty = true,
        int $sleepSeconds = 1,
        ?int $tenantId = null
    ): array {
        $stats = ['processed' => 0, 'completed' => 0, 'requeued' => 0, 'dlq' => 0];

        while (true) {
            $result = $this->processNext($queues, $tenantId);
            if ($result === null) {
                if ($stopWhenEmpty) {
                    break;
                }
                sleep(max(1, $sleepSeconds));
                continue;
            }

            $stats['processed']++;
            $stats[$result['outcome']]++;

            if ($maxJobs > 0 && $stats['processed'] >= $maxJobs) {
                break;
            }
        }

        return $stats;
    }

    /**
     * @param list<string> $queues
     * @return array<string, mixed>|null
     */
    private function claimNext(array $queues, ?int $tenantId): ?array
    {
        $now = gmdate('Y-m-d H:i:s');
        $ownsTx = $this->db->transDepth === 0;
        if ($ownsTx) {
            $this->db->resetTransStatus();
            if (! $this->db->transBegin()) {
                throw new RuntimeException('Unable to begin job claim transaction.', 503);
            }
        }

        try {
            $table = $this->db->protectIdentifiers($this->db->prefixTable('background_jobs'));
            $placeholders = implode(', ', array_fill(0, count($queues), '?'));
            $params = array_merge($queues, [$now]);
            $tenantSql = '';
            if ($tenantId !== null && $tenantId > 0) {
                $tenantSql = ' AND tenant_id = ?';
                $params[] = $tenantId;
            }
            $lock = $this->db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : '';
            $result = $this->db->query(
                "SELECT * FROM {$table} WHERE queue IN ({$placeholders}) AND status = 'queued' AND available_at <= ?{$tenantSql} ORDER BY available_at ASC, id ASC LIMIT 1{$lock}",
                $params
            );
            $row = $result !== false ? $result->getRowArray() : null;

            if ($row === null) {
                if ($ownsTx) {
                    $this->db->transCommit();
                }

                return null;
            }

            $nextAttempts = (int) $row['attempts'] + 1;
            $this->db->table('background_jobs')
                ->where('tenant_id', (int) $row['tenant_id'])
                ->where('id', (int) $row['id'])
                ->where('status', 'queued')
                ->update([
                    'status'      => 'processing',
                    'attempts'    => $nextAttempts,
                    'reserved_at' => $now,
                    'updated_at'  => $now,
                ]);

            if ($this->db->affectedRows() !== 1) {
                if ($ownsTx) {
                    $this->db->transRollback();
                }

                return null;
            }

            if ($ownsTx && (! $this->db->transStatus() || ! $this->db->transCommit())) {
                throw new RuntimeException('Unable to commit job claim.', 503);
            }

            $row['attempts'] = $nextAttempts;
            $row['status'] = 'processing';

            return $row;
        } catch (Throwable $e) {
            if ($ownsTx) {
                $this->db->transRollback();
                $this->db->resetTransStatus();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return 'requeued'|'dlq'
     */
    private function handleFailure(array $job, int $attempts, int $maxAttempts, Throwable $e): string
    {
        $jobId = (int) $job['id'];
        $tenantId = (int) $job['tenant_id'];
        $now = gmdate('Y-m-d H:i:s');
        $errorClass = substr($e::class, 0, 191);
        $errorSummary = substr($errorClass . ' at ' . basename($e->getFile()) . ':' . $e->getLine(), 0, 512);

        if ($attempts < $maxAttempts) {
            $backoffSeconds = min(3600, (int) (15 * (2 ** max(0, $attempts - 1))));
            $this->db->table('background_jobs')
                ->where('tenant_id', $tenantId)
                ->where('id', $jobId)
                ->update([
                    'status'       => 'queued',
                    'available_at' => gmdate('Y-m-d H:i:s', time() + $backoffSeconds),
                    'reserved_at'  => null,
                    'last_error'   => $errorSummary,
                    'updated_at'   => $now,
                ]);

            return 'requeued';
        }

        // Exhausted retries: move atomically to dead-letter queue (`background_jobs_failed`).
        $ownsTx = $this->db->transDepth === 0;
        if ($ownsTx) {
            $this->db->resetTransStatus();
            $this->db->transBegin();
        }
        try {
            $this->db->table('background_jobs_failed')->insert([
                'tenant_id'     => $tenantId,
                'source_job_id' => $jobId,
                'queue'         => (string) $job['queue'],
                'job_class'     => (string) $job['job_class'],
                'payload_json'  => (string) $job['payload_json'],
                'attempts'      => $attempts,
                'error_class'   => $errorClass,
                'error_summary' => $errorSummary,
                'failed_at'     => $now,
            ]);
            $this->db->table('background_jobs')
                ->where('tenant_id', $tenantId)
                ->where('id', $jobId)
                ->delete();
            if ($ownsTx) {
                $this->db->transCommit();
            }
        } catch (Throwable $dlqError) {
            if ($ownsTx) {
                $this->db->transRollback();
                $this->db->resetTransStatus();
            }
            SafeExceptionLogger::log($dlqError, 'queue.worker.dlq_write', [
                'job_id'    => $jobId,
                'tenant_id' => $tenantId,
            ], 'error');
            throw $dlqError;
        }

        return 'dlq';
    }

    private function resolveHandler(string $jobClass): JobInterface
    {
        if (isset($this->factories[$jobClass])) {
            return ($this->factories[$jobClass])();
        }
        if (! class_exists($jobClass) || ! is_a($jobClass, JobInterface::class, true)) {
            throw new RuntimeException('Unsupported background job class: ' . $jobClass);
        }

        return new $jobClass();
    }
}
