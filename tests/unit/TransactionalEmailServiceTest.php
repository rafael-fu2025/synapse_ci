<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Email\TransactionalEmailService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Email as EmailConfig;

/**
 * Unit tests for TransactionalEmailService:
 * - RA 10173 content hygiene (neutral link-back notices only; PHI stripped)
 * - Branded HTML + plain-text rendering
 * - Tenant-scoped recipient resolution (university_users.email + UniversityEmail::derive fallback)
 * - Graceful skip when SMTP credentials are blank or feature flag is disabled
 * - Rejection of out-of-scope events (broadcasts, queue positions, non-fault BMG recovery)
 */
final class TransactionalEmailServiceTest extends CIUnitTestCase
{
    private BaseConnection $conn;

    /** @var array<string, array{env: mixed, server: mixed, getenv: string|false}> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->conn = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);

        $this->conn->query('CREATE TABLE university_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL DEFAULT 1,
            first_name TEXT NOT NULL,
            last_name TEXT NOT NULL,
            email TEXT NULL,
            deleted_at TEXT NULL
        )');

        $this->conn->query('CREATE TABLE user_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            branch_id INTEGER NOT NULL DEFAULT 1,
            person_id INTEGER NULL,
            username TEXT NOT NULL,
            email TEXT NULL,
            role TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "active",
            deleted_at TEXT NULL
        )');

        // Tenant 1: explicit email
        $this->conn->table('university_users')->insert([
            'id'         => 101,
            'branch_id'  => 1,
            'first_name' => 'Maria',
            'last_name'  => 'Santos',
            'email'      => 'maria.santos@foundationu.com',
            'deleted_at' => null,
        ]);

        // Tenant 1: blank email -> UniversityEmail::derive() fallback (diacritic + suffix normalization)
        $this->conn->table('university_users')->insert([
            'id'         => 102,
            'branch_id'  => 1,
            'first_name' => 'JUAN',
            'last_name'  => 'DELA CRUZ JR',
            'email'      => '',
            'deleted_at' => null,
        ]);

        // Tenant 1: invalid email + missing last name -> unresolvable
        $this->conn->table('university_users')->insert([
            'id'         => 103,
            'branch_id'  => 1,
            'first_name' => 'Incomplete',
            'last_name'  => '',
            'email'      => 'not-an-email',
            'deleted_at' => null,
        ]);

        // Tenant 1: soft-deleted person -> must be ignored
        $this->conn->table('university_users')->insert([
            'id'         => 104,
            'branch_id'  => 1,
            'first_name' => 'Deleted',
            'last_name'  => 'Student',
            'email'      => 'deleted.student@foundationu.com',
            'deleted_at' => '2026-01-01 00:00:00',
        ]);

        // Tenant 2: isolated tenant person
        $this->conn->table('university_users')->insert([
            'id'         => 201,
            'branch_id'  => 2,
            'first_name' => 'Other',
            'last_name'  => 'Tenant',
            'email'      => 'other.tenant@otheru.edu',
            'deleted_at' => null,
        ]);

        // Users in tenant 1
        $this->conn->table('user_accounts')->insert([
            'id'         => 10,
            'branch_id'  => 1,
            'person_id'  => 101,
            'username'   => 'msantos',
            'email'      => 'fallback@foundationu.com',
            'role'       => 'clinic_staff',
            'status'     => 'active',
            'deleted_at' => null,
        ]);

        $this->conn->table('user_accounts')->insert([
            'id'         => 11,
            'branch_id'  => 1,
            'person_id'  => 102,
            'username'   => 'jdelacruz',
            'email'      => null,
            'role'       => 'counsellor',
            'status'     => 'active',
            'deleted_at' => null,
        ]);

        // User with null person_id but valid user_accounts.email
        $this->conn->table('user_accounts')->insert([
            'id'         => 12,
            'branch_id'  => 1,
            'person_id'  => null,
            'username'   => 'facilities_admin',
            'email'      => 'bmg.ops@foundationu.com',
            'role'       => 'bmg_admin',
            'status'     => 'active',
            'deleted_at' => null,
        ]);

        // Inactive user -> must skip cleanly
        $this->conn->table('user_accounts')->insert([
            'id'         => 13,
            'branch_id'  => 1,
            'person_id'  => 101,
            'username'   => 'suspended_staff',
            'email'      => 'suspended@foundationu.com',
            'role'       => 'clinic_staff',
            'status'     => 'suspended',
            'deleted_at' => null,
        ]);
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

    public function testRecipientResolutionUsesPeopleEmailUniversityEmailFallbackAndTenantIsolation(): void
    {
        $service = new TransactionalEmailService($this->conn);

        // 1. Direct university_users.email
        $direct = $service->resolvePersonRecipient(1, 101);
        self::assertSame(['email' => 'maria.santos@foundationu.com', 'name' => 'Maria Santos'], $direct);

        // 2. UniversityEmail::derive() fallback when university_users.email is empty
        $derived = $service->resolvePersonRecipient(1, 102);
        self::assertSame(['email' => 'juan.delacruz@foundationu.com', 'name' => 'JUAN DELA CRUZ JR'], $derived);

        // 3. Invalid email + missing surname skips cleanly
        self::assertNull($service->resolvePersonRecipient(1, 103));

        // 4. Soft-deleted person skips cleanly
        self::assertNull($service->resolvePersonRecipient(1, 104));

        // 5. Cross-tenant isolation: tenant 2 person cannot resolve under tenant 1
        self::assertNull($service->resolvePersonRecipient(1, 201));
        self::assertSame(['email' => 'other.tenant@otheru.edu', 'name' => 'Other Tenant'], $service->resolvePersonRecipient(2, 201));

        // 6. User lookup prefers linked person email, falls back to UniversityEmail::derive() or user_accounts.email
        self::assertSame(['email' => 'maria.santos@foundationu.com', 'name' => 'Maria Santos'], $service->resolveUserRecipient(1, 10));
        self::assertSame(['email' => 'juan.delacruz@foundationu.com', 'name' => 'JUAN DELA CRUZ JR'], $service->resolveUserRecipient(1, 11));
        self::assertSame(['email' => 'bmg.ops@foundationu.com', 'name' => 'Team Member'], $service->resolveUserRecipient(1, 12));

        // 7. Inactive user skips cleanly
        self::assertNull($service->resolveUserRecipient(1, 13));
    }

    public function testRenderHtmlAndTextIncludesBrandedLayoutAndStripsAllRawPhi(): void
    {
        $sent = [];
        $service = new TransactionalEmailService(
            db: $this->conn,
            mailer: static function (array $mail) use (&$sent): bool {
                $sent[] = $mail;

                return true;
            },
            notificationsEnabled: true
        );

        // Pass adversarial PHI / counseling / free-text fields alongside valid non-PHI metadata.
        $result = $service->send(1, [
            'event_kind'          => TransactionalEmailService::EVENT_APPOINTMENT_CONFIRMED,
            'subject_id'          => 55,
            'recipient_person_id' => 101,
            'meta'                => [
                'unit'               => 'clinic',
                'scheduled_at'       => '2026-04-20 14:30:00',
                'diagnosis'          => 'Acute Dengue Fever',
                'vitals'             => 'BP 160/100 Temp 39.8C',
                'isolation_status'   => 'Quarantine Room B',
                'lab_results'        => 'NS1 Reactive',
                'medicines'          => 'Amoxicillin 500mg TID',
                'counseling_notes'   => 'Severe anxiety disclosed during session',
                'narrative'          => 'Confidential family crisis narrative',
                'reason_description' => 'Private medical referral reason',
                'safety_assessment'  => 'High suicide risk screening',
            ],
        ]);

        self::assertTrue($result['sent']);
        self::assertSame('sent', $result['reason']);
        self::assertSame('maria.santos@foundationu.com', $result['recipient']);
        self::assertCount(1, $sent);

        $mail = $sent[0];
        self::assertStringContainsString('Health Clinic Appointment Confirmed', $mail['subject']);
        self::assertStringContainsString('/portal/appointments', $mail['url']);
        self::assertStringContainsString('Foundation University · SYNAPSE', $mail['html']);
        self::assertStringContainsString('#800000', $mail['html']);
        self::assertStringContainsString('Hi Maria Santos,', $mail['html']);
        self::assertStringContainsString('Mon, Apr 20, 2026 at 2:30 PM', $mail['html']);
        self::assertStringContainsString('RA 10173', $mail['html']);
        self::assertStringContainsString('Hi Maria Santos,', $mail['text']);
        self::assertStringContainsString('RA 10173', $mail['text']);
        self::assertStringContainsString($mail['url'], $mail['text']);

        // RA 10173 hygiene guarantee: ZERO raw PHI or clinical/counseling text may leak into subject, HTML, or plain text.
        $combined = $mail['subject'] . "\n" . $mail['html'] . "\n" . $mail['text'];
        foreach ([
            'Dengue',
            '160/100',
            'Quarantine',
            'NS1 Reactive',
            'Amoxicillin',
            'Severe anxiety',
            'Confidential family crisis',
            'Private medical referral',
            'suicide risk',
        ] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $combined, "PHI string '{$forbidden}' leaked into email!");
        }
    }

    public function testSanitizeMetaRejectsUntrustedReferenceCodesAndInvalidTimestamps(): void
    {
        $sanitized = TransactionalEmailService::sanitizeMeta([
            'unit'           => 'guidance',
            'reference_code' => 'Patient has severe depression',
            'scheduled_at'   => '2026-04-20; DROP TABLE university_users;',
            'recipient_role' => 'superadmin',
            'diagnosis'      => 'Hidden PHI',
        ]);

        self::assertSame(['unit' => 'guidance'], $sanitized);
    }

    public function testCallSlipEmailUsesNeutralAcknowledgmentCopyWithoutPurposeLeak(): void
    {
        $sent = [];
        $service = new TransactionalEmailService(
            db: $this->conn,
            mailer: static function (array $mail) use (&$sent): bool {
                $sent[] = $mail;

                return true;
            },
            notificationsEnabled: true
        );

        $result = $service->send(1, [
            'event_kind'          => TransactionalEmailService::EVENT_GUIDANCE_CALL_SLIP_ISSUED,
            'subject_id'          => 88,
            'recipient_person_id' => 102,
            'meta'                => [
                'unit'           => 'guidance',
                'reference_code' => 'CS-2026-0088',
                'purpose'        => 'personal_counseling',
                'purpose_other'  => 'Sensitive behavioral issue',
                'delivery_notes' => 'Deliver privately in homeroom',
            ],
        ]);

        self::assertTrue($result['sent']);
        self::assertSame('juan.delacruz@foundationu.com', $result['recipient']);
        self::assertCount(1, $sent);
        self::assertStringContainsString('An official Guidance Call Slip and matching confirmed appointment have been scheduled for you', $sent[0]['html']);
        self::assertStringContainsString('/portal/call-slips', $sent[0]['url']);
        self::assertStringContainsString('CS-2026-0088', $sent[0]['html']);
        self::assertStringNotContainsString('personal_counseling', $sent[0]['html'] . $sent[0]['text']);
        self::assertStringNotContainsString('Sensitive behavioral issue', $sent[0]['html'] . $sent[0]['text']);
        self::assertStringNotContainsString('Deliver privately', $sent[0]['html'] . $sent[0]['text']);
    }

    public function testSkipsCleanlyWhenSmtpCredentialsAreBlank(): void
    {
        $blankConfig = new EmailConfig();
        $blankConfig->SMTPHost = 'smtp.gmail.com';
        $blankConfig->SMTPUser = '';
        $blankConfig->SMTPPass = '';

        $service = new TransactionalEmailService(
            db: $this->conn,
            mailer: null,
            emailConfig: $blankConfig,
            notificationsEnabled: true
        );

        self::assertFalse($service->isSmtpConfigured());
        $result = $service->send(1, [
            'event_kind'          => TransactionalEmailService::EVENT_APPOINTMENT_CONFIRMED,
            'subject_id'          => 12,
            'recipient_person_id' => 101,
            'meta'                => ['unit' => 'clinic'],
        ]);

        self::assertSame([
            'sent'      => false,
            'reason'    => 'smtp_not_configured',
            'recipient' => null,
        ], $result);
    }

    public function testFeatureFlagDisablesNotificationsCleanly(): void
    {
        $this->overrideEnv('email.notifications.enabled', 'false');
        self::assertFalse(TransactionalEmailService::isNotificationsEnabled());

        $called = false;
        $service = new TransactionalEmailService(
            db: $this->conn,
            mailer: static function () use (&$called): bool {
                $called = true;

                return true;
            }
        );

        $result = $service->send(1, [
            'event_kind'          => TransactionalEmailService::EVENT_APPOINTMENT_CONFIRMED,
            'subject_id'          => 12,
            'recipient_person_id' => 101,
            'meta'                => ['unit' => 'clinic'],
        ]);

        self::assertFalse($called);
        self::assertSame([
            'sent'      => false,
            'reason'    => 'notifications_disabled',
            'recipient' => null,
        ], $result);

        // Re-enabling returns true
        $this->overrideEnv('email.notifications.enabled', 'true');
        self::assertTrue(TransactionalEmailService::isNotificationsEnabled());
    }

    public function testOutOfScopeEventsAreRejected(): void
    {
        $service = new TransactionalEmailService(
            db: $this->conn,
            mailer: static fn (): bool => true,
            notificationsEnabled: true
        );

        foreach ([
            'announcement_published',
            'survey_published',
            'queue_position_updated',
            'bmg_command_completed',
            'bmg_command_cancelled',
            'bmg_device_recovered',
            'bmg_rtc_recovered',
        ] as $outOfScope) {
            self::assertFalse(TransactionalEmailService::isSupportedEvent($outOfScope), "{$outOfScope} must not be supported");
            self::assertFalse(TransactionalEmailService::isWorkflowEmailEvent($outOfScope), "{$outOfScope} must not be emailed by workflow dispatcher");
            $res = $service->send(1, [
                'event_kind'          => $outOfScope,
                'subject_id'          => 1,
                'recipient_person_id' => 101,
            ]);
            self::assertSame('unsupported_event', $res['reason']);
        }
    }

    public function testGuidanceIntakeFeedbackEmailsUseNeutralCopyAndPortalReferralLink(): void
    {
        $sent = [];
        $config = new EmailConfig();
        $config->SMTPHost = 'smtp.gmail.com';
        $config->SMTPUser = 'synapse-noreply@foundationu.com';
        $config->SMTPPass = 'app-password';

        $service = new TransactionalEmailService(
            db: $this->conn,
            mailer: static function (array $payload) use (&$sent): bool {
                $sent[] = $payload;
                return true;
            },
            emailConfig: $config,
            notificationsEnabled: true
        );

        foreach ([
            TransactionalEmailService::EVENT_GUIDANCE_INTAKE_RECEIVED,
            TransactionalEmailService::EVENT_GUIDANCE_INTAKE_ACCEPTED,
            TransactionalEmailService::EVENT_GUIDANCE_INTAKE_CASE_LINKED,
            TransactionalEmailService::EVENT_GUIDANCE_INTAKE_DECLINED,
            TransactionalEmailService::EVENT_GUIDANCE_INTAKE_CLOSED,
        ] as $eventKind) {
            self::assertTrue(TransactionalEmailService::isSupportedEvent($eventKind));
            self::assertTrue(TransactionalEmailService::isWorkflowEmailEvent($eventKind));

            $result = $service->send(1, [
                'event_kind'        => $eventKind,
                'subject_id'        => 44,
                'recipient_user_id' => 10,
                'meta'              => [
                    'unit'           => 'guidance',
                    'reference_code' => 'GIR-20261218-ABCD',
                    'narrative'      => 'Confidential self-harm narrative must be stripped',
                ],
            ]);

            self::assertTrue($result['sent']);
        }

        self::assertCount(5, $sent);
        foreach ($sent as $msg) {
            self::assertStringContainsString('/portal/referrals/create', $msg['url']);
            self::assertStringContainsString('GIR-20261218-ABCD', $msg['html']);
            self::assertStringNotContainsString('Confidential self-harm', $msg['html'] . $msg['text']);
        }
    }
}
