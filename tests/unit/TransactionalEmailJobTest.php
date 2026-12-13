<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CurrentBranch;
use App\Services\Email\TransactionalEmailService;
use App\Services\Queue\BackgroundJobQueue;
use App\Services\Queue\JobInterface;
use App\Services\Queue\Jobs\TransactionalEmailJob;
use App\Services\WorkflowNotifications;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Email as EmailConfig;
use Config\WorkflowAlerts;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Unit tests for TransactionalEmailJob + BackgroundJobQueue integration:
 * - Phase 1 & Phase 2 event enqueue, deduplication idempotency, and mock-mailer delivery
 * - Clean completion without retry/DLQ when SMTP is unconfigured
 * - Exponential retry + dead-letter queue (DLQ) on transient mailer failure
 * - Post-commit WorkflowNotifications integration (allowlisted vs excluded events)
 * - Fail-safe enqueue when background_jobs tables are absent
 */
final class TransactionalEmailJobTest extends CIUnitTestCase
{
    private BaseConnection $conn;

    /** @var array<string, array{env: mixed, server: mixed, getenv: string|false}> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        CurrentBranch::set(1);
        $this->overrideEnv('email.notifications.enabled', 'true');

        $this->conn = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);

        $this->createQueueTables($this->conn);
        $this->createIdentityTables($this->conn);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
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
        if (! array_key_exists($key, $this->savedEnv)) {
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

    private function createQueueTables(BaseConnection $db): void
    {
        $db->query('CREATE TABLE background_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL,
            queue TEXT NOT NULL DEFAULT "default",
            job_class TEXT NOT NULL,
            payload_json TEXT NOT NULL,
            idempotency_key TEXT NULL,
            status TEXT NOT NULL DEFAULT "queued",
            attempts INTEGER NOT NULL DEFAULT 0,
            max_attempts INTEGER NOT NULL DEFAULT 3,
            available_at TEXT NOT NULL,
            reserved_at TEXT NULL,
            completed_at TEXT NULL,
            last_error TEXT NULL,
            source_job_id INTEGER NULL,
            error_class TEXT NULL,
            error_summary TEXT NULL,
            failed_at TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');

        $db->query('CREATE TABLE background_jobs_failed (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL,
            source_job_id INTEGER NULL,
            queue TEXT NOT NULL,
            job_class TEXT NOT NULL,
            payload_json TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            error_class TEXT NOT NULL,
            error_summary TEXT NOT NULL,
            failed_at TEXT NOT NULL
        )');
    }

    private function createIdentityTables(BaseConnection $db): void
    {
        $db->query('CREATE TABLE university_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL DEFAULT 1,
            first_name TEXT NOT NULL,
            last_name TEXT NOT NULL,
            email TEXT NULL,
            deleted_at TEXT NULL
        )');

        $db->query('CREATE TABLE user_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL DEFAULT 1,
            person_id INTEGER NULL,
            username TEXT NOT NULL,
            email TEXT NULL,
            role TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "active",
            deleted_at TEXT NULL
        )');

        $db->table('university_users')->insert([
            'id'         => 101,
            'branch_id'  => 1,
            'first_name' => 'Elena',
            'last_name'  => 'Reyes',
            'email'      => 'elena.reyes@foundationu.com',
            'deleted_at' => null,
        ]);

        $db->table('university_users')->insert([
            'id'         => 102,
            'branch_id'  => 1,
            'first_name' => 'Dr. Ramon',
            'last_name'  => 'Cruz',
            'email'      => 'ramon.cruz@foundationu.com',
            'deleted_at' => null,
        ]);

        $db->table('user_accounts')->insert([
            'id'         => 20,
            'branch_id'  => 1,
            'person_id'  => 101,
            'username'   => 'ereyes',
            'email'      => 'elena.reyes@foundationu.com',
            'role'       => 'student',
            'status'     => 'active',
            'deleted_at' => null,
        ]);

        $db->table('user_accounts')->insert([
            'id'         => 21,
            'branch_id'  => 1,
            'person_id'  => 102,
            'username'   => 'rcruz',
            'email'      => 'ramon.cruz@foundationu.com',
            'role'       => 'guidance_supervisor',
            'status'     => 'active',
            'deleted_at' => null,
        ]);
    }

    public function testPhase1AndPhase2EventsEnqueueDeduplicateAndDeliverViaMockMailer(): void
    {
        $delivered = [];
        $queue = new BackgroundJobQueue($this->conn, [
            TransactionalEmailJob::class => static function () use (&$delivered): JobInterface {
                return new TransactionalEmailJob(
                    static function (BaseConnection $db) use (&$delivered): TransactionalEmailService {
                        return new TransactionalEmailService(
                            db: $db,
                            mailer: static function (array $mail) use (&$delivered): bool {
                                $delivered[] = $mail;

                                return true;
                            },
                            notificationsEnabled: true
                        );
                    }
                );
            },
        ]);

        $cases = [
            // Phase 1
            [
                'event'          => TransactionalEmailService::EVENT_APPOINTMENT_CONFIRMED,
                'subject_id'     => 10,
                'user_id'        => null,
                'person_id'      => 101,
                'meta'           => ['unit' => 'clinic', 'scheduled_at' => '2026-04-21 10:00:00', 'diagnosis' => 'SECRET_PHI'],
                'expected_path'  => '/portal/appointments',
                'expected_email' => 'elena.reyes@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_APPOINTMENT_CANCELLED_PATIENT,
                'subject_id'     => 11,
                'user_id'        => null,
                'person_id'      => 101,
                'meta'           => ['unit' => 'guidance'],
                'expected_path'  => '/portal/appointments',
                'expected_email' => 'elena.reyes@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_APPOINTMENT_REMINDER,
                'subject_id'     => 12,
                'user_id'        => null,
                'person_id'      => 101,
                'meta'           => ['unit' => 'clinic', 'scheduled_at' => '2026-04-22 09:00:00'],
                'expected_path'  => '/portal/appointments',
                'expected_email' => 'elena.reyes@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_APPOINTMENT_REQUESTED_STAFF,
                'subject_id'     => 13,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'clinic'],
                'expected_path'  => '/clinic/appointments',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_APPOINTMENT_CANCELLED_STAFF,
                'subject_id'     => 14,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'guidance'],
                'expected_path'  => '/guidance/appointments',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_GUIDANCE_CALL_SLIP_ISSUED,
                'subject_id'     => 15,
                'user_id'        => null,
                'person_id'      => 101,
                'meta'           => ['unit' => 'guidance', 'reference_code' => 'CS-2026-0015'],
                'expected_path'  => '/portal/call-slips',
                'expected_email' => 'elena.reyes@foundationu.com',
            ],
            // Phase 2 — Referrals
            [
                'event'          => TransactionalEmailService::EVENT_REFERRAL_RECEIVED,
                'subject_id'     => 20,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'guidance', 'reference_code' => 'REF-2026-0020', 'reason_description' => 'SECRET_PHI'],
                'expected_path'  => '/guidance/referrals?tab=incoming',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_REFERRAL_ACKNOWLEDGED,
                'subject_id'     => 21,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'clinic', 'reference_code' => 'REF-2026-0021'],
                'expected_path'  => '/clinic/referrals?tab=sent',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_REFERRAL_REVIEWED,
                'subject_id'     => 22,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'clinic', 'reference_code' => 'REF-2026-0022'],
                'expected_path'  => '/clinic/referrals?tab=sent',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_REFERRAL_HANDOFF,
                'subject_id'     => 23,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'guidance', 'reference_code' => 'REF-2026-0023'],
                'expected_path'  => '/guidance/referrals?tab=sent',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_REFERRAL_CLOSED,
                'subject_id'     => 24,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'clinic', 'reference_code' => 'REF-2026-0024'],
                'expected_path'  => '/clinic/referrals?tab=history',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_GUIDANCE_INTAKE_SUBMITTED,
                'subject_id'     => 25,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'guidance', 'reference_code' => 'GIR-20260420-ABCD1234', 'narrative' => 'SECRET_PHI'],
                'expected_path'  => '/guidance/intake',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            // Phase 2 — Guidance Follow-Ups, Co-Sign & Intern Placements
            [
                'event'          => TransactionalEmailService::EVENT_GUIDANCE_FOLLOWUP_DUE,
                'subject_id'     => 30,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'guidance'],
                'expected_path'  => '/guidance/cases',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_GUIDANCE_FOLLOWUP_OVERDUE,
                'subject_id'     => 31,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'guidance'],
                'expected_path'  => '/guidance/cases',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_GUIDANCE_COSIGN_REQUESTED,
                'subject_id'     => 32,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'guidance', 'reference_code' => 'OGC-2026-000032'],
                'expected_path'  => '/guidance/clinical/cosign-queue',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_INTERN_PLACEMENT_ACTIVATED,
                'subject_id'     => 33,
                'user_id'        => 20,
                'person_id'      => null,
                'meta'           => ['unit' => 'guidance', 'recipient_role' => 'intern'],
                'expected_path'  => '/portal',
                'expected_email' => 'elena.reyes@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_INTERN_PLACEMENT_ACTIVATED,
                'subject_id'     => 33,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'guidance', 'recipient_role' => 'supervisor'],
                'expected_path'  => '/admin/interns',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_INTERN_PLACEMENT_REVOKED,
                'subject_id'     => 34,
                'user_id'        => 20,
                'person_id'      => null,
                'meta'           => ['unit' => 'clinic', 'recipient_role' => 'intern', 'revoke_reason' => 'SECRET_PHI'],
                'expected_path'  => '/portal',
                'expected_email' => 'elena.reyes@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_INTERN_PLACEMENT_REVOKED,
                'subject_id'     => 34,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'clinic', 'recipient_role' => 'supervisor'],
                'expected_path'  => '/admin/interns',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            // Phase 2 — Inventory & BMG Faults
            [
                'event'          => TransactionalEmailService::EVENT_INVENTORY_LOW_STOCK,
                'subject_id'     => 40,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'clinic'],
                'expected_path'  => '/clinic/inventory',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_INVENTORY_NEAR_EXPIRY,
                'subject_id'     => 41,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'clinic'],
                'expected_path'  => '/clinic/inventory',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_INVENTORY_EXPIRED,
                'subject_id'     => 42,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'clinic'],
                'expected_path'  => '/clinic/inventory',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_BMG_COMMAND_FAILED,
                'subject_id'     => 50,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'facilities'],
                'expected_path'  => '/facilities',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_BMG_COMMAND_REJECTED,
                'subject_id'     => 51,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'facilities'],
                'expected_path'  => '/facilities',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_BMG_COMMAND_EXPIRED,
                'subject_id'     => 52,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'facilities'],
                'expected_path'  => '/facilities',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_BMG_RUN_FAILED,
                'subject_id'     => 53,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'facilities'],
                'expected_path'  => '/facilities',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_BMG_RUN_INTERRUPTED,
                'subject_id'     => 54,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'facilities'],
                'expected_path'  => '/facilities',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_BMG_DEVICE_OFFLINE,
                'subject_id'     => 55,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'facilities'],
                'expected_path'  => '/facilities',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
            [
                'event'          => TransactionalEmailService::EVENT_BMG_RTC_INVALID,
                'subject_id'     => 56,
                'user_id'        => 21,
                'person_id'      => null,
                'meta'           => ['unit' => 'facilities'],
                'expected_path'  => '/facilities',
                'expected_email' => 'ramon.cruz@foundationu.com',
            ],
        ];

        // Enqueue every case TWICE to verify idempotency deduplication.
        foreach ($cases as $case) {
            $firstJobId = TransactionalEmailService::enqueue(
                db: $this->conn,
                tenantId: 1,
                eventKind: $case['event'],
                subjectId: $case['subject_id'],
                recipientUserId: $case['user_id'],
                recipientPersonId: $case['person_id'],
                meta: $case['meta'],
                queue: $queue
            );
            $secondJobId = TransactionalEmailService::enqueue(
                db: $this->conn,
                tenantId: 1,
                eventKind: $case['event'],
                subjectId: $case['subject_id'],
                recipientUserId: $case['user_id'],
                recipientPersonId: $case['person_id'],
                meta: $case['meta'],
                queue: $queue
            );

            self::assertNotNull($firstJobId, "Failed to enqueue {$case['event']}");
            self::assertSame($firstJobId, $secondJobId, "Duplicate enqueue for {$case['event']} must return same job ID");
        }

        // Verify persisted background_jobs.payload_json never stores raw PHI.
        $queuedRows = $this->conn->table('background_jobs')
            ->where('branch_id', 1)
            ->get()
            ->getResultArray();
        self::assertCount(count($cases), $queuedRows);
        foreach ($queuedRows as $row) {
            self::assertSame(TransactionalEmailJob::QUEUE, $row['queue']);
            self::assertStringNotContainsString('SECRET_PHI', (string) $row['payload_json']);
        }

        // Drain via BackgroundJobQueue worker.
        $stats = $queue->work([TransactionalEmailJob::QUEUE], maxJobs: 100, stopWhenEmpty: true, tenantId: 1);
        self::assertSame(count($cases), $stats['completed']);
        self::assertSame(0, $stats['requeued']);
        self::assertSame(0, $stats['dlq']);
        self::assertCount(count($cases), $delivered);

        foreach ($cases as $idx => $case) {
            $mail = $delivered[$idx];
            self::assertSame($case['event'], $mail['event_kind']);
            self::assertSame($case['expected_email'], $mail['to']);
            self::assertStringContainsString($case['expected_path'], $mail['url']);
            self::assertStringContainsString('RA 10173', $mail['html']);
            self::assertStringNotContainsString('SECRET_PHI', $mail['subject'] . $mail['html'] . $mail['text']);
        }
    }

    public function testUnconfiguredSmtpCompletesCleanlyWithoutRetryOrDlq(): void
    {
        $blankConfig = new EmailConfig();
        $blankConfig->SMTPHost = 'smtp.gmail.com';
        $blankConfig->SMTPUser = '';
        $blankConfig->SMTPPass = '';

        $queue = new BackgroundJobQueue($this->conn, [
            TransactionalEmailJob::class => static fn (): JobInterface => new TransactionalEmailJob(
                static fn (BaseConnection $db): TransactionalEmailService => new TransactionalEmailService(
                    db: $db,
                    mailer: null,
                    emailConfig: $blankConfig,
                    notificationsEnabled: true
                )
            ),
        ]);

        $jobId = TransactionalEmailService::enqueue(
            db: $this->conn,
            tenantId: 1,
            eventKind: TransactionalEmailService::EVENT_APPOINTMENT_CONFIRMED,
            subjectId: 901,
            recipientUserId: null,
            recipientPersonId: 101,
            meta: ['unit' => 'clinic'],
            queue: $queue
        );
        self::assertNotNull($jobId);

        $outcome = $queue->processNext([TransactionalEmailJob::QUEUE], 1);
        self::assertNotNull($outcome);
        self::assertSame('completed', $outcome['outcome']);
        self::assertSame(0, $this->conn->table('background_jobs_failed')->where('branch_id', 1)->countAllResults());
    }

    public function testTransientMailerFailureRetriesAndMovesToDlq(): void
    {
        $queue = new BackgroundJobQueue($this->conn, [
            TransactionalEmailJob::class => static fn (): JobInterface => new TransactionalEmailJob(
                static fn (BaseConnection $db): TransactionalEmailService => new TransactionalEmailService(
                    db: $db,
                    mailer: static fn (): bool => false,
                    notificationsEnabled: true
                )
            ),
        ]);

        $jobId = $queue->enqueue(
            tenantId: 1,
            jobClass: TransactionalEmailJob::class,
            payload: [
                'event_kind'          => TransactionalEmailService::EVENT_GUIDANCE_CALL_SLIP_ISSUED,
                'subject_id'          => 77,
                'recipient_person_id' => 101,
                'meta'                => ['unit' => 'guidance'],
            ],
            queue: TransactionalEmailJob::QUEUE,
            idempotencyKey: 'email:guidance_call_slip_issued:77:p101',
            maxAttempts: 2
        );

        // Attempt 1 fails -> requeued
        $first = $queue->processNext([TransactionalEmailJob::QUEUE], 1);
        self::assertNotNull($first);
        self::assertSame('requeued', $first['outcome']);

        // Advance available_at so attempt 2 runs immediately -> DLQ
        $this->conn->table('background_jobs')
            ->where('branch_id', 1)
            ->where('id', $jobId)
            ->update(['available_at' => gmdate('Y-m-d H:i:s', time() - 5)]);

        $second = $queue->processNext([TransactionalEmailJob::QUEUE], 1);
        self::assertNotNull($second);
        self::assertSame('dlq', $second['outcome']);

        $dlq = $this->conn->table('background_jobs')
            ->where('branch_id', 1)
            ->where('status', 'failed_dlq')
            ->where('source_job_id', $jobId)
            ->get()
            ->getRowArray();
        self::assertNotNull($dlq);
        self::assertSame(2, (int) $dlq['attempts']);
        self::assertStringNotContainsString('elena.reyes@foundationu.com', (string) $dlq['error_summary']);
    }

    public function testWorkflowNotificationsDispatchEnqueuesPostCommitEmailsOnlyForAllowlistedEvents(): void
    {
        // Minimal schema required by WorkflowNotifications::dispatch() for patient appointment reminder
        $this->conn->query('CREATE TABLE branches (id INTEGER PRIMARY KEY, is_active INTEGER NOT NULL DEFAULT 1, deleted_at TEXT NULL)');
        $this->conn->table('branches')->insert(['id' => 1, 'is_active' => 1, 'deleted_at' => null]);

        $this->conn->query('CREATE TABLE appointments (
            id INTEGER PRIMARY KEY,
            branch_id INTEGER NOT NULL,
            unit TEXT NOT NULL,
            person_id INTEGER NOT NULL,
            starts_at TEXT NOT NULL,
            status TEXT NOT NULL,
            version INTEGER NOT NULL DEFAULT 1,
            deleted_at TEXT NULL
        )');
        $this->conn->table('appointments')->insert([
            'id'         => 500,
            'branch_id'  => 1,
            'unit'       => 'clinic',
            'person_id'  => 101,
            'starts_at'  => '2026-04-20 14:00:00',
            'status'     => 'confirmed',
            'version'    => 2,
            'deleted_at' => null,
        ]);

        $this->conn->query('CREATE TABLE workflow_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL,
            event_key TEXT NOT NULL,
            unit TEXT NOT NULL,
            event_kind TEXT NOT NULL,
            subject_kind TEXT NOT NULL,
            subject_id INTEGER NOT NULL,
            actor_user_id INTEGER NULL,
            occurrence_key TEXT NOT NULL,
            occurred_at TEXT NOT NULL,
            created_at TEXT NOT NULL,
            available_at TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            processed_at TEXT NULL,
            last_error TEXT NULL
        )');

        $this->conn->query('CREATE TABLE notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL,
            type TEXT NOT NULL,
            workflow_event_id INTEGER NULL,
            recipient_user_id INTEGER NULL,
            recipient_person_id INTEGER NULL,
            created_at TEXT NOT NULL,
            read_at TEXT NULL
        )');

        // Fixed UTC clock = 2026-04-20 04:00:00 UTC => 2026-04-20 12:00:00 Asia/Manila (2 hours before 14:00 appointment)
        $nowUtc = new DateTimeImmutable('2026-04-20 04:00:00', new DateTimeZone('UTC'));
        $this->conn->table('workflow_events')->insert([
            'branch_id'      => 1,
            'event_key'      => hash('sha256', 'reminder-500'),
            'unit'           => 'clinic',
            'event_kind'     => 'appointment_reminder',
            'subject_kind'   => 'appointments',
            'subject_id'     => 500,
            'actor_user_id'  => null,
            'occurrence_key' => 'v2_2026-04-20T14:00:00',
            'occurred_at'    => '2026-04-20 03:55:00',
            'created_at'     => '2026-04-20 03:55:00',
            'available_at'   => '2026-04-20 03:55:00',
            'attempts'       => 0,
            'processed_at'   => null,
            'last_error'     => null,
        ]);

        $alertsConfig = new WorkflowAlerts();
        $alertsConfig->enabled = true;
        $alertsConfig->appointmentLeadHours = 24;

        $dispatcher = new WorkflowNotifications($this->conn, $alertsConfig, $nowUtc);
        $stats = $dispatcher->dispatch(10);
        self::assertSame(['processed' => 1, 'failed' => 0], $stats);

        $jobs = $this->conn->table('background_jobs')
            ->where('branch_id', 1)
            ->where('queue', TransactionalEmailJob::QUEUE)
            ->get()
            ->getResultArray();
        self::assertCount(1, $jobs);
        self::assertSame(TransactionalEmailJob::class, $jobs[0]['job_class']);

        $payload = json_decode((string) $jobs[0]['payload_json'], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(TransactionalEmailService::EVENT_APPOINTMENT_REMINDER, $payload['event_kind']);
        self::assertSame(101, $payload['recipient_person_id']);
        self::assertSame('clinic', $payload['meta']['unit']);
        self::assertSame('2026-04-20 14:00:00', $payload['meta']['scheduled_at']);
    }

    public function testEnqueueFailsSafeWhenQueueTablesDoNotExist(): void
    {
        $bareDb = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);

        $jobId = TransactionalEmailService::enqueue(
            db: $bareDb,
            tenantId: 1,
            eventKind: TransactionalEmailService::EVENT_APPOINTMENT_CONFIRMED,
            subjectId: 1,
            recipientUserId: null,
            recipientPersonId: 101
        );

        self::assertNull($jobId);
    }
}
