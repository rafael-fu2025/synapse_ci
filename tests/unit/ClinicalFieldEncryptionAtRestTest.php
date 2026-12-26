<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\ClinicEncounterModel;
use App\Models\ClinicLabResultModel;
use App\Models\GuidanceFormInstanceModel;
use App\Models\GuidanceSafetyAssessmentModel;
use App\Models\HealthProfileModel;
use App\Models\ReferralModel;
use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use ReflectionProperty;

/**
 * P1-3 regression test: clinical and secondary guidance text columns must be
 * AES-256-GCM envelope-encrypted at rest with contextual AAD and decrypt transparently on read.
 */
final class ClinicalFieldEncryptionAtRestTest extends CIUnitTestCase
{
    private ?BaseConnection $fixture = null;
    private array $savedConnections = [];
    private array $savedKey = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedKey = [getenv('COUNSELLING_KEY'), $_ENV['COUNSELLING_KEY'] ?? null, $_SERVER['COUNSELLING_KEY'] ?? null];
        $key = str_repeat('cd', 32);
        putenv('COUNSELLING_KEY=' . $key);
        $_ENV['COUNSELLING_KEY'] = $_SERVER['COUNSELLING_KEY'] = $key;

        $instances = new ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances');
        $this->savedConnections = $instances->getValue();
        $this->fixture = Database::connect([
            'DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '',
            'DBDebug' => true, 'foreignKeys' => true, 'busyTimeout' => 1000,
        ], false);
        $instances->setValue(null, ['tests' => $this->fixture, 'default' => $this->fixture]);
        CurrentBranch::set(1);

        foreach ([
            'branches' => 'id INTEGER PRIMARY KEY, is_active INTEGER, deleted_at TEXT',
            'university_users' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, kind TEXT, mis_id TEXT, first_name TEXT, last_name TEXT, email TEXT, blood_type TEXT, allergies TEXT, chronic_conditions TEXT, medical_history_notes TEXT, surgical_history TEXT, immunization_notes TEXT, family_history TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT',
            'patient_charts' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, chart_type TEXT, entry_type TEXT, person_id INTEGER, attending_user_id INTEGER, status TEXT, chief_complaint TEXT, assessment_notes TEXT, disposition_notes TEXT, diagnosis TEXT, treatment_plan TEXT, services_rendered TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT',
            'clinic_lab_results' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, person_id INTEGER, encounter_id INTEGER, school_year TEXT, context_type TEXT, test_name TEXT, result_status TEXT, result_summary TEXT, clinical_notes TEXT, recorded_by_user_id INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT',
            'referrals' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, referral_scope TEXT, referral_code TEXT, patient_person_id INTEGER, source_module TEXT, target_module TEXT, issuer_user_id INTEGER, priority TEXT, reason_code TEXT, reason_description TEXT, status TEXT, created_at TEXT, updated_at TEXT',
            'guidance_form_instances' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, record_kind TEXT, form_definition_id INTEGER, person_id INTEGER, instance_number TEXT, status TEXT, submission_notes TEXT, supervisor_notes TEXT, void_reason TEXT, created_at TEXT, updated_at TEXT',
            'guidance_safety_assessments' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, person_id INTEGER, assessor_user_id INTEGER, risk_level TEXT, immediate_actions_taken TEXT, escalation_summary_notes TEXT, assessed_at TEXT',
        ] as $table => $cols) {
            $this->fixture->query("CREATE TABLE {$table} ({$cols})");
        }
        $this->fixture->table('branches')->insert(['id' => 1, 'is_active' => 1]);
        $this->fixture->table('university_users')->insert([
            'id' => 17, 'branch_id' => 1, 'kind' => 'student', 'mis_id' => 'S-17',
            'first_name' => 'Ana', 'last_name' => 'Reyes',
        ]);
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        $this->fixture?->close();
        (new ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances'))
            ->setValue(null, $this->savedConnections);
        [$env, $e, $s] = $this->savedKey;
        putenv($env === false ? 'COUNSELLING_KEY' : 'COUNSELLING_KEY=' . $env);
        if ($e === null) unset($_ENV['COUNSELLING_KEY']); else $_ENV['COUNSELLING_KEY'] = $e;
        if ($s === null) unset($_SERVER['COUNSELLING_KEY']); else $_SERVER['COUNSELLING_KEY'] = $s;
        parent::tearDown();
    }

    public function testAllSixTablesStoreEnvelopesAndDecryptOnRead(): void
    {
        $encModel = new ClinicEncounterModel($this->fixture);
        $encId = (int) $encModel->insert([
            'branch_id' => 1, 'chart_type' => 'clinic_encounter', 'entry_type' => 'encounter',
            'person_id' => 17, 'attending_user_id' => 4, 'status' => 'in_progress',
            'chief_complaint' => 'SECRET-CLINIC-SENTINEL complaint',
            'diagnosis' => 'SECRET-CLINIC-SENTINEL dx',
            'assessment_notes' => 'SECRET-CLINIC-SENTINEL assessment',
            'treatment_plan' => 'SECRET-CLINIC-SENTINEL plan',
            'disposition_notes' => 'SECRET-CLINIC-SENTINEL disp',
            'services_rendered' => 'SECRET-CLINIC-SENTINEL services',
        ]);
        $rawEnc = $this->fixture->table('patient_charts')->where('id', $encId)->get()->getRowArray();
        self::assertStringStartsWith('v1:', (string) $rawEnc['chief_complaint']);
        self::assertStringNotContainsString('SECRET-', (string) json_encode($rawEnc));
        $readEnc = $encModel->find($encId);
        self::assertSame('SECRET-CLINIC-SENTINEL complaint', $readEnc['chief_complaint']);
        self::assertSame('SECRET-CLINIC-SENTINEL dx', $readEnc['diagnosis']);

        $labModel = new ClinicLabResultModel($this->fixture);
        $labId = (int) $labModel->insert([
            'branch_id' => 1, 'person_id' => 17, 'encounter_id' => $encId,
            'school_year' => '2026-2027', 'context_type' => 'encounter_followup',
            'test_name' => 'CBC', 'result_status' => 'normal', 'recorded_by_user_id' => 4,
            'result_summary' => 'SECRET-LAB-SENTINEL summary',
            'clinical_notes' => 'SECRET-LAB-SENTINEL notes',
        ]);
        $rawLab = $this->fixture->table('clinic_lab_results')->where('id', $labId)->get()->getRowArray();
        self::assertStringStartsWith('v1:', (string) $rawLab['result_summary']);
        self::assertStringNotContainsString('SECRET-', (string) json_encode($rawLab));
        self::assertSame('SECRET-LAB-SENTINEL summary', $labModel->find($labId)['result_summary']);

        $refModel = new ReferralModel($this->fixture);
        $refId = (int) $refModel->insert([
            'branch_id' => 1, 'referral_scope' => 'cross_unit', 'referral_code' => 'REF-ENC-1',
            'patient_person_id' => 17, 'source_module' => 'clinic', 'target_module' => 'guidance',
            'issuer_user_id' => 4, 'priority' => 'routine', 'reason_code' => 'academic_distress',
            'reason_description' => 'SECRET-REFERRAL-SENTINEL reason', 'status' => 'submitted',
        ]);
        $rawRef = $this->fixture->table('referrals')->where('id', $refId)->get()->getRowArray();
        self::assertStringStartsWith('v1:', (string) $rawRef['reason_description']);
        self::assertStringNotContainsString('SECRET-', (string) json_encode($rawRef));
        self::assertSame('SECRET-REFERRAL-SENTINEL reason', $refModel->find($refId)['reason_description']);

        $formModel = new GuidanceFormInstanceModel($this->fixture);
        $formId = (int) $formModel->insert([
            'branch_id' => 1, 'record_kind' => 'instance', 'form_definition_id' => 1,
            'person_id' => 17, 'instance_number' => 'GFI-1', 'status' => 'draft',
            'submission_notes' => 'SECRET-VOID-SENTINEL sub',
            'supervisor_notes' => 'SECRET-VOID-SENTINEL sup',
        ]);
        $rawForm = $this->fixture->table('guidance_form_instances')->where('id', $formId)->get()->getRowArray();
        self::assertStringStartsWith('v1:', (string) $rawForm['submission_notes']);
        self::assertStringNotContainsString('SECRET-', (string) json_encode($rawForm));
        self::assertSame('SECRET-VOID-SENTINEL sub', $formModel->find($formId)['submission_notes']);

        $safetyModel = new GuidanceSafetyAssessmentModel($this->fixture);
        $safetyId = (int) $safetyModel->insert([
            'branch_id' => 1, 'person_id' => 17, 'assessor_user_id' => 9, 'risk_level' => 'moderate',
            'immediate_actions_taken' => 'SECRET-SAFETY-SENTINEL action',
            'escalation_summary_notes' => 'SECRET-SAFETY-SENTINEL esc',
            'assessed_at' => '2026-12-26 00:00:00',
        ]);
        $rawSafety = $this->fixture->table('guidance_safety_assessments')->where('id', $safetyId)->get()->getRowArray();
        self::assertStringStartsWith('v1:', (string) $rawSafety['immediate_actions_taken']);
        self::assertStringNotContainsString('SECRET-', (string) json_encode($rawSafety));
        self::assertSame('SECRET-SAFETY-SENTINEL action', $safetyModel->find($safetyId)['immediate_actions_taken']);

        $healthModel = new HealthProfileModel($this->fixture);
        $healthModel->update(17, [
            'allergies' => 'SECRET-HEALTH-SENTINEL allergy',
            'medical_history_notes' => 'SECRET-HEALTH-SENTINEL history',
        ]);
        $rawHealth = $this->fixture->table('university_users')->where('id', 17)->get()->getRowArray();
        self::assertStringStartsWith('v1:', (string) $rawHealth['allergies']);
        self::assertStringNotContainsString('SECRET-', (string) json_encode($rawHealth));
        self::assertSame('SECRET-HEALTH-SENTINEL allergy', $healthModel->findByPersonId(17)['allergies']);
    }

    public function testTamperedOrCrossTenantAadIsRejected(): void
    {
        $crypto = new EncryptionService();
        $env = $crypto->encryptNullableField('sensitive', 1, 'patient_charts', 'diagnosis', 17);
        self::assertNotNull($env);
        self::assertTrue(EncryptionService::isEnvelope($env));
        self::assertSame('sensitive', $crypto->decryptNullableField($env, 1, 'patient_charts', 'diagnosis', 17));
        self::assertSame('legacy plain text', $crypto->decryptNullableField('legacy plain text', 1, 'patient_charts', 'diagnosis', 17));

        $this->expectException(SecurityException::class);
        $crypto->decryptNullableField($env, 2, 'patient_charts', 'diagnosis', 17);
    }
}
