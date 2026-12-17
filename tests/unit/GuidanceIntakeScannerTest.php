<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CurrentBranch;
use App\Services\WorkflowNotificationScanner;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\WorkflowAlerts;
use DateTimeImmutable;
use DateTimeZone;

/** Private in-memory SQLite fixture covering consolidated referrals columns in WorkflowNotificationScanner. */
final class GuidanceIntakeScannerTest extends CIUnitTestCase
{
    protected $db;
    private WorkflowAlerts $alerts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);

        $definitions = [
            'branches' => 'id INTEGER PRIMARY KEY, is_active INTEGER DEFAULT 1, deleted_at TEXT',
            'university_users' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, deleted_at TEXT',
            'referrals' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, referral_scope TEXT DEFAULT "cross_unit", patient_person_id INTEGER DEFAULT 1, target_module TEXT DEFAULT "guidance", priority TEXT DEFAULT "routine", status TEXT DEFAULT "submitted", submitted_at TEXT, created_at TEXT, deleted_at TEXT',
            'workflow_alert_states' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, event_kind TEXT, subject_id INTEGER, active INTEGER, episode_number INTEGER, started_at TEXT, resolved_at TEXT, UNIQUE(branch_id,event_kind,subject_id)',
            'workflow_events' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, event_kind TEXT, unit TEXT, subject_id INTEGER, occurrence_key TEXT, event_key TEXT UNIQUE',
        ];
        foreach ($definitions as $table => $columns) {
            $this->db->query('CREATE TABLE ' . $table . ' (' . $columns . ')');
        }
        $this->db->table('branches')->insert(['id' => 1, 'is_active' => 1]);
        $this->db->table('university_users')->insert(['id' => 10, 'branch_id' => 1, 'deleted_at' => null]);
        CurrentBranch::set(1);

        $this->alerts = new WorkflowAlerts();
        foreach (array_keys($this->alerts->kinds) as $kind) {
            $this->alerts->kinds[$kind] = ($kind === 'guidance_intake_overdue');
        }
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        $this->db->close();
        parent::tearDown();
    }

    public function testGuidanceIntakeOverdueUsesConsolidatedReferralColumns(): void
    {
        $nowUtc = new DateTimeImmutable('2026-10-23T16:00:00Z');
        $appNow = $nowUtc->setTimezone(new DateTimeZone(date_default_timezone_get() ?: 'UTC'));
        $overdueSubmittedAt = $appNow->modify('-3 hours')->format('Y-m-d H:i:s');
        $recentSubmittedAt  = $appNow->modify('-30 minutes')->format('Y-m-d H:i:s');
        $expectedDay        = substr($overdueSubmittedAt, 0, 10);

        $this->db->table('referrals')->insert([
            'id'                => 5,
            'branch_id'         => 1,
            'referral_scope'    => 'guidance_intake',
            'patient_person_id' => 10,
            'target_module'     => 'guidance',
            'priority'          => 'crisis',
            'status'            => 'submitted',
            'submitted_at'      => $overdueSubmittedAt,
            'created_at'        => $overdueSubmittedAt,
        ]);
        $this->db->table('referrals')->insert([
            'id'                => 6,
            'branch_id'         => 1,
            'referral_scope'    => 'guidance_intake',
            'patient_person_id' => 10,
            'target_module'     => 'guidance',
            'priority'          => 'crisis',
            'status'            => 'submitted',
            'submitted_at'      => $recentSubmittedAt,
            'created_at'        => $recentSubmittedAt,
        ]);

        $scanner = new WorkflowNotificationScanner(
            $this->db,
            $this->alerts,
            $nowUtc,
            static function (BaseConnection $db, string $kind, string $unit, int $id, string $occurrence): void {
                $tenant = CurrentBranch::id();
                $key    = hash('sha256', implode('|', [$tenant, $kind, $unit, $id, $occurrence]));
                if ($db->table('workflow_events')->where('event_key', $key)->countAllResults() === 0) {
                    $db->table('workflow_events')->insert([
                        'branch_id'      => $tenant,
                        'event_kind'     => $kind,
                        'unit'           => $unit,
                        'subject_id'     => $id,
                        'occurrence_key' => $occurrence,
                        'event_key'      => $key,
                    ]);
                }
            }
        );

        $counts  = $scanner->scan();
        $overdue = $this->db->table('workflow_events')
            ->where('event_kind', 'guidance_intake_overdue')
            ->orderBy('id')
            ->get()
            ->getResultArray();

        self::assertSame(0, $counts['failed']);
        self::assertCount(1, $overdue);
        self::assertSame(5, (int) $overdue[0]['subject_id']);
        self::assertSame('sla_crisis_' . $expectedDay, $overdue[0]['occurrence_key']);
    }
}
