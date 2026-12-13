<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\AuditMaintenanceFilter;
use App\Services\CurrentBranch;
use App\Services\Email\TransactionalEmailService;
use App\Services\NotificationService;
use App\Services\PortalQueueService;
use App\Services\Scheduling\SchedulingClock;
use App\Services\WorkflowNotificationScanner;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\WorkflowAlerts;
use DateTimeImmutable;
use ReflectionMethod;

/**
 * Pure unit & in-memory SQLite verification for P1, P2, P3, P6, and P7 journey fixes.
 */
final class ClinicGuidanceJourneyFixesTest extends CIUnitTestCase
{
    public function testScannerEmitsOverdueAlertsForReferralsIntakeAndSafetyEscalations(): void
    {
        $db = Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
        try {
            $tables = [
                'branches' => 'id INTEGER PRIMARY KEY, is_active INTEGER DEFAULT 1, deleted_at TEXT',
                'university_users' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, deleted_at TEXT, program TEXT, year_level INTEGER, section TEXT, department TEXT, enrollment_type TEXT, is_graduating INTEGER, position TEXT, employment_status TEXT, is_teaching INTEGER, blood_type TEXT, allergies TEXT, chronic_conditions TEXT, medical_history_notes TEXT, surgical_history TEXT, immunization_notes TEXT, family_history TEXT, emergency_contact_name TEXT, emergency_contact_phone TEXT, emergency_contact_relationship TEXT',
                'counselling_cases' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER DEFAULT 1, status TEXT DEFAULT "open", deleted_at TEXT',
                'appointments' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER DEFAULT 1, unit TEXT DEFAULT "clinic", status TEXT DEFAULT "confirmed", starts_at TEXT, version INTEGER DEFAULT 1, deleted_at TEXT',
                'guidance_followups' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, case_id INTEGER DEFAULT 1, due_date TEXT, status TEXT DEFAULT "pending"',
                'clinic_medicines' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, minimum_stock_level INTEGER DEFAULT 5, is_active INTEGER DEFAULT 1',
                'clinic_medicine_batches' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, medicine_id INTEGER, remaining_quantity INTEGER DEFAULT 1, status TEXT DEFAULT "active", expiration_date TEXT',
                'bmg_units' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, status TEXT DEFAULT "active", deleted_at TEXT',
                'bmg_devices' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, unit_id INTEGER, status TEXT DEFAULT "active", revoked_at TEXT, rotation_bound_at TEXT, created_at TEXT, last_seen_at TEXT, rtc_valid INTEGER, rtc_reported_at TEXT',
                'bmg_rotation_commands' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, status TEXT DEFAULT "pending", expires_at TEXT',
                'referrals' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, patient_person_id INTEGER, source_module TEXT, target_module TEXT, priority TEXT, status TEXT, created_at TEXT',
                'guidance_intake_referrals' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, subject_person_id INTEGER, priority_hint TEXT, status TEXT, submitted_at TEXT, created_at TEXT, deleted_at TEXT',
                'guidance_safety_escalations' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, safety_assessment_id INTEGER, acknowledged_at TEXT, occurred_at TEXT',
                'workflow_alert_states' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, event_kind TEXT, subject_id INTEGER, active INTEGER, episode_number INTEGER, started_at TEXT, resolved_at TEXT',
                'workflow_events' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, event_kind TEXT, unit TEXT, subject_id INTEGER, occurrence_key TEXT, event_key TEXT UNIQUE',
            ];
            foreach ($tables as $name => $cols) {
                $db->query("CREATE TABLE {$name} ({$cols})");
            }
            $db->table('branches')->insert(['id' => 1, 'is_active' => 1]);
            $db->table('university_users')->insert(['id' => 10, 'branch_id' => 1]);
            CurrentBranch::set(1);

            $now = new DateTimeImmutable('2026-12-07 10:00:00', new \DateTimeZone('UTC'));
            $appNow = $now->setTimezone(new \DateTimeZone(date_default_timezone_get() ?: 'UTC'));

            // Overdue crisis referral (>2h) + fresh routine referral (1h old, should NOT trigger)
            $db->table('referrals')->insert([
                'id' => 1, 'branch_id' => 1, 'patient_person_id' => 10, 'source_module' => 'clinic',
                'target_module' => 'guidance', 'priority' => 'crisis', 'status' => 'submitted',
                'created_at' => $appNow->modify('-3 hours')->format('Y-m-d H:i:s'),
            ]);
            $db->table('referrals')->insert([
                'id' => 2, 'branch_id' => 1, 'patient_person_id' => 10, 'source_module' => 'clinic',
                'target_module' => 'guidance', 'priority' => 'routine', 'status' => 'submitted',
                'created_at' => $appNow->modify('-1 hour')->format('Y-m-d H:i:s'),
            ]);
            // Overdue urgent intake referral (>24h)
            $db->table('guidance_intake_referrals')->insert([
                'id' => 5, 'branch_id' => 1, 'subject_person_id' => 10, 'priority_hint' => 'urgent',
                'status' => 'submitted', 'submitted_at' => $appNow->modify('-25 hours')->format('Y-m-d H:i:s'),
                'created_at' => $appNow->modify('-25 hours')->format('Y-m-d H:i:s'),
            ]);
            // Unacknowledged safety escalation (>30m) + acknowledged one (should NOT trigger)
            $db->table('guidance_safety_escalations')->insert([
                'id' => 9, 'branch_id' => 1, 'safety_assessment_id' => 1, 'acknowledged_at' => null,
                'occurred_at' => $appNow->modify('-45 minutes')->format('Y-m-d H:i:s'),
            ]);
            $db->table('guidance_safety_escalations')->insert([
                'id' => 10, 'branch_id' => 1, 'safety_assessment_id' => 1,
                'acknowledged_at' => $appNow->modify('-10 minutes')->format('Y-m-d H:i:s'),
                'occurred_at' => $appNow->modify('-45 minutes')->format('Y-m-d H:i:s'),
            ]);

            $alerts = new WorkflowAlerts();
            $recorded = [];
            $scanner = new WorkflowNotificationScanner(
                $db,
                $alerts,
                $now,
                static function (BaseConnection $conn, string $kind, string $unit, int $id, string $occurrence) use (&$recorded): void {
                    $recorded[] = [$kind, $unit, $id, $occurrence];
                }
            );

            $summary = $scanner->scan();
            self::assertSame(0, $summary['failed']);
            self::assertCount(3, $recorded);
            self::assertSame('referral_overdue', $recorded[0][0]);
            self::assertSame('guidance', $recorded[0][1]);
            self::assertSame(1, $recorded[0][2]);
            self::assertSame('guidance_intake_overdue', $recorded[1][0]);
            self::assertSame(5, $recorded[1][2]);
            self::assertSame('guidance_safety_escalation_overdue', $recorded[2][0]);
            self::assertSame(9, $recorded[2][2]);
        } finally {
            CurrentBranch::reset();
            $db->close();
        }
    }

    public function testCallSlipWorkflowNotificationProjectsMobileDeepLinkAndPortalUrl(): void
    {
        $project = new ReflectionMethod(NotificationService::class, 'project');
        $project->setAccessible(true);

        $projected = $project->invoke(null, [
            'id' => '44',
            'type' => 'workflow_alert',
            'workflow_kind' => 'guidance_call_slip_issued',
            'workflow_unit' => 'guidance',
            'workflow_subject_id' => '19',
            'created_at' => '2026-12-07 08:00:00',
            'read_at' => null,
        ], NotificationService::destinationUrls());

        self::assertSame('Guidance Call Slip', $projected['title']);
        self::assertStringContainsString('portal/call-slips', (string) $projected['url']);
        self::assertSame(['kind' => 'call_slip', 'id' => 19], $projected['target']);
    }

    public function testNewTransactionalEmailTemplatesAreSupportedAndNeutral(): void
    {
        $service = new TransactionalEmailService();
        $events = [
            TransactionalEmailService::EVENT_REFERRAL_DECLINED,
            TransactionalEmailService::EVENT_REFERRAL_OVERDUE,
            TransactionalEmailService::EVENT_GUIDANCE_INTAKE_OVERDUE,
            TransactionalEmailService::EVENT_GUIDANCE_SAFETY_ESCALATION,
            TransactionalEmailService::EVENT_GUIDANCE_SAFETY_ESCALATION_OVERDUE,
        ];

        foreach ($events as $event) {
            self::assertTrue(TransactionalEmailService::isSupportedEvent($event), $event);
            self::assertTrue(TransactionalEmailService::isWorkflowEmailEvent($event), $event);
            $msg = $service->buildMessage($event, 'Counselor Name', [
                'unit' => 'guidance',
                'reference_code' => 'REF-2026-0001',
                'secret_clinical_note' => 'MUST_NEVER_APPEAR',
            ]);
            self::assertNotSame('', $msg['subject']);
            self::assertStringContainsString('RA 10173', $msg['html']);
            self::assertStringNotContainsString('MUST_NEVER_APPEAR', $msg['html']);
            self::assertStringNotContainsString('MUST_NEVER_APPEAR', $msg['text']);
        }
    }

    public function testPortalQueueSnapshotIncludesSkipUntilOnlyWhenTicketIsSkipped(): void
    {
        $db = Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
        try {
            $db->query('CREATE TABLE queue_entries (id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER, unit TEXT, queue_date TEXT, ticket_no INTEGER, ticket_code TEXT, status TEXT, priority TEXT, skip_until TEXT, started_at TEXT, completed_at TEXT)');
            $today = SchedulingClock::today();
            $deadline = $today . ' 10:45:00';
            $db->table('queue_entries')->insert([
                'id' => 1, 'branch_id' => 1, 'person_id' => 55, 'unit' => 'clinic', 'queue_date' => $today,
                'ticket_no' => 1, 'ticket_code' => 'C-001', 'status' => 'skipped', 'priority' => 'routine',
                'skip_until' => $deadline,
            ]);
            $db->table('queue_entries')->insert([
                'id' => 2, 'branch_id' => 1, 'person_id' => 55, 'unit' => 'guidance', 'queue_date' => $today,
                'ticket_no' => 1, 'ticket_code' => 'G-001', 'status' => 'waiting', 'priority' => 'routine',
                'skip_until' => null,
            ]);

            $actor = [
                'id' => 9, 'branch_id' => 1, 'person_id' => 55, 'role' => 'student', 'logged_in' => true,
                'permissions' => ['portal.records.read', 'portal.appointments.read'],
            ];
            $snapshot = (new PortalQueueService($db, static fn () => $actor, static fn () => 1))->snapshot();
            self::assertCount(2, $snapshot['tickets']);

            $byCode = array_column($snapshot['tickets'], null, 'ticket_code');
            self::assertSame($deadline, $byCode['C-001']['skip_until'] ?? null);
            self::assertArrayNotHasKey('skip_until', $byCode['G-001']);
        } finally {
            $db->close();
        }
    }

    public function testAuditMaintenanceFilterServesHtmlForBrowserAndJsonForApi(): void
    {
        $flagPath = WRITEPATH . 'audit-maintenance.flag';
        if (file_exists($flagPath)) {
            $this->markTestSkipped('Existing audit-maintenance.flag belongs to another operation.');
        }
        $marker = 'unit-test-' . bin2hex(random_bytes(8));
        file_put_contents($flagPath, $marker);

        try {
            $filter = new AuditMaintenanceFilter();
            $config = new App();

            $htmlReq = new IncomingRequest($config, new SiteURI($config, 'portal'), null, new UserAgent());
            $htmlReq->setHeader('Accept', 'text/html,application/xhtml+xml');
            $htmlRes = $filter->before($htmlReq);
            self::assertNotNull($htmlRes);
            self::assertSame(503, $htmlRes->getStatusCode());
            self::assertSame('60', $htmlRes->getHeaderLine('Retry-After'));
            self::assertStringContainsString('text/html', strtolower($htmlRes->getHeaderLine('Content-Type')));
            self::assertStringContainsString('temporarily unavailable', (string) $htmlRes->getBody());

            $jsonReq = new IncomingRequest($config, new SiteURI($config, 'api/v1/queue'), null, new UserAgent());
            $jsonReq->setHeader('Accept', 'application/json');
            $jsonRes = $filter->before($jsonReq);
            self::assertNotNull($jsonRes);
            self::assertSame(503, $jsonRes->getStatusCode());
            self::assertSame('60', $jsonRes->getHeaderLine('Retry-After'));
            self::assertStringContainsString('application/json', strtolower($jsonRes->getHeaderLine('Content-Type')));
            $decoded = json_decode((string) $jsonRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($decoded['success']);
        } finally {
            if (is_file($flagPath) && file_get_contents($flagPath) === $marker) {
                unlink($flagPath);
            }
        }
    }
}
