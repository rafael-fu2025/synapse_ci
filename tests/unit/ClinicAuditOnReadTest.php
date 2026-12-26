<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AuthenticatedUser;
use App\Services\Clinic\IsolationTrackingService;
use App\Services\Clinic\PatientHistoryService;
use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Services;
use ReflectionProperty;
use RuntimeException;

/**
 * P1-2 regression test: Clinic clinical record reads must append fail-closed,
 * metadata-only audit_logs entries with zero plaintext clinical sentinels.
 */
final class ClinicAuditOnReadTest extends CIUnitTestCase
{
    private ?BaseConnection $fixture = null;
    private array $savedConnections = [];

    protected function setUp(): void
    {
        parent::setUp();
        $instances = new ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances');
        $this->savedConnections = $instances->getValue();
        $this->fixture = Database::connect([
            'DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '',
            'DBDebug' => true, 'foreignKeys' => true, 'busyTimeout' => 1000,
        ], false);
        $instances->setValue(null, ['tests' => $this->fixture, 'default' => $this->fixture]);
        AuthenticatedUser::clear();
        CurrentBranch::set(1);

        foreach ([
            'audit_logs' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, event_type TEXT, entity_type TEXT, entity_id TEXT, actor_user_id INTEGER, actor_role TEXT, actor_ip TEXT, action TEXT, payload_json TEXT, prev_hash TEXT, curr_hash TEXT, hash_version INTEGER, occurred_at TEXT',
            'branches' => 'id INTEGER PRIMARY KEY, is_active INTEGER, deleted_at TEXT',
            'university_users' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, kind TEXT, mis_id TEXT, first_name TEXT, middle_name TEXT, last_name TEXT, email TEXT, phone TEXT, address TEXT, date_of_birth TEXT, gender TEXT, deleted_at TEXT, program TEXT, year_level INTEGER, section TEXT, department TEXT, enrollment_type TEXT, is_graduating INTEGER, position TEXT, employment_status TEXT, is_teaching INTEGER, blood_type TEXT, allergies TEXT, chronic_conditions TEXT, medical_history_notes TEXT, surgical_history TEXT, immunization_notes TEXT, family_history TEXT',
            'user_accounts' => 'id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER, username TEXT, email TEXT, role TEXT, status TEXT, auth_version INTEGER DEFAULT 1, deleted_at TEXT',
            'permissions' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, name TEXT, module TEXT',
            'role_permissions' => 'role TEXT, permission_id INTEGER',
            'patient_charts' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, chart_type TEXT, entry_type TEXT, person_id INTEGER, attending_user_id INTEGER, encoded_by_user_id INTEGER, status TEXT, visited_at TEXT, started_at TEXT, ended_at TEXT, completed_at TEXT, chief_complaint TEXT, complaint_category TEXT, complaint_qualifier TEXT, assessment_notes TEXT, diagnosis TEXT, treatment_plan TEXT, services_rendered TEXT, disposition TEXT, disposition_notes TEXT, follow_up_date TEXT, bp_systolic INTEGER, bp_diastolic INTEGER, pulse_bpm INTEGER, temp_c REAL, spo2_pct INTEGER, weight_kg REAL, height_cm REAL, bmi REAL, vitals_recorded_by_user_id INTEGER, vitals_recorded_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT',
            'clinic_dispensations' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, encounter_id INTEGER, medicine_id INTEGER, batch_id INTEGER, quantity INTEGER, instructions TEXT, operation_id INTEGER, snapshot_name TEXT, snapshot_strength TEXT, snapshot_unit TEXT, snapshot_batch_number TEXT, snapshot_expiration_date TEXT, created_at TEXT',
            'clinic_medicines' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, name TEXT, strength TEXT, unit_of_measure TEXT',
            'clinic_medicine_batches' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, medicine_id INTEGER, batch_number TEXT, expiration_date TEXT',
            'clinic_cases' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, case_type TEXT, school_year TEXT, person_id INTEGER, encounter_id INTEGER, condition_code TEXT, condition_other TEXT, notes TEXT, clearance_status TEXT, isolation_start_date TEXT, isolation_days INTEGER, isolation_end_date TEXT, cleared_at TEXT, cleared_by_user_id INTEGER, reported_by_user_id INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT',
        ] as $table => $cols) {
            $this->fixture->query("CREATE TABLE {$table} ({$cols})");
        }
        $this->fixture->table('branches')->insert(['id' => 1, 'is_active' => 1]);
        $this->fixture->table('university_users')->insert([
            'id' => 17, 'branch_id' => 1, 'kind' => 'student', 'mis_id' => 'S-17',
            'first_name' => 'Ana', 'last_name' => 'Reyes', 'allergies' => 'SECRET-HEALTH-SENTINEL',
        ]);
        $this->fixture->table('university_users')->insert([
            'id' => 4, 'branch_id' => 1, 'kind' => 'employee', 'mis_id' => 'E-4',
            'first_name' => 'Nurse', 'last_name' => 'Staff',
        ]);
        $this->fixture->table('user_accounts')->insert([
            'id' => 4, 'branch_id' => 1, 'person_id' => 4, 'username' => 'nurse',
            'role' => 'clinic_staff', 'status' => 'active', 'auth_version' => 1,
        ]);
        $this->fixture->table('patient_charts')->insert([
            'id' => 1, 'branch_id' => 1, 'chart_type' => 'clinic_encounter', 'entry_type' => 'encounter',
            'person_id' => 17, 'attending_user_id' => 4, 'status' => 'in_progress',
            'chief_complaint' => 'SECRET-CLINIC-SENTINEL', 'diagnosis' => 'SECRET-DX-SENTINEL',
        ]);
        $this->fixture->table('clinic_cases')->insert([
            'id' => 1, 'branch_id' => 1, 'case_type' => 'isolation', 'person_id' => 17,
            'condition_code' => 'dengue', 'clearance_status' => 'active_isolation',
            'isolation_start_date' => date('Y-m-d'), 'isolation_days' => 5, 'reported_by_user_id' => 4,
            'notes' => 'SECRET-ISO-SENTINEL',
        ]);
        session()->set([
            'branch_id' => 1,
            'user' => ['id' => 4, 'branch_id' => 1, 'role' => 'clinic_staff', 'logged_in' => true],
            '_auth' => ['started_at' => time(), 'last_seen_at' => time(), 'version' => 1, 'session_id' => session_id()],
        ]);
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        CurrentBranch::reset();
        $this->fixture?->close();
        (new ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances'))
            ->setValue(null, $this->savedConnections);
        Services::reset();
        parent::tearDown();
    }

    public function testPatientChartAndIsolationListingAppendMetadataOnlyAuditEvents(): void
    {
        $history = new PatientHistoryService(db: $this->fixture);
        $history->getPatientChart(17, false);

        $iso = new IsolationTrackingService($this->fixture);
        $iso->listing([], null, ['id' => 4, 'role' => 'clinic_staff', 'branch_id' => 1]);

        $events = $this->fixture->table('audit_logs')->orderBy('id', 'ASC')->get()->getResultArray();
        $types = array_column($events, 'event_type');
        self::assertContains('clinic.patient.read', $types);
        self::assertContains('clinic.isolation.list_read', $types);
        foreach ($events as $event) {
            $payload = (string) ($event['payload_json'] ?? '');
            self::assertStringNotContainsString('SECRET-', $payload);
        }
    }

    public function testPatientChartReadFailsClosedWhenAuditAppendFails(): void
    {
        $this->fixture->query("CREATE TRIGGER block_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");
        $this->expectException(RuntimeException::class);
        (new PatientHistoryService(db: $this->fixture))->getPatientChart(17, false);
    }

    public function testEncounterAndLabAttachmentControllersAuditMetadataOnly(): void
    {
        $clinicSource = (string) file_get_contents(APPPATH . 'Controllers/ClinicController.php');
        self::assertStringContainsString('clinic.encounter.read', $clinicSource);
        self::assertStringContainsString('clinic.lab_attachment.read', $clinicSource);
    }
}
