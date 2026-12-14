<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Clinic\IsolationTrackingService;
use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceEvaluationDispatchService;
use App\Services\Guidance\GuidanceServiceEvaluationService;
use App\Services\Reporting\ClinicSummaryReportService;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\FreshDatabaseTestCase;

/**
 * Real MariaDB integration coverage for:
 *  - Appendix A: encrypted `clinic_cases` diagnosis + notes at rest with AAD & HMAC blind index
 *  - PRV-01: full `person_id` purge on `guidance_evaluation_tokens` + `appointments.evaluation_completed`
 */
final class IsolationDiagnosisEncryptionTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private int $actorUserId = 0;
    private int $patientPersonId1 = 0;
    private int $patientPersonId2 = 0;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentBranch::set(1);
        $now = gmdate('Y-m-d H:i:s');

        $this->db->table('university_users')->insert([
            'branch_id'  => 1,
            'kind'       => 'employee',
            'mis_id'     => 'ISO-EMP-' . bin2hex(random_bytes(3)),
            'first_name' => 'Clinic',
            'last_name'  => 'Nurse',
            'email'      => 'nurse-' . bin2hex(random_bytes(3)) . '@example.test',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $empPersonId = (int) $this->db->insertID();

        $this->db->table('user_accounts')->insert([
            'branch_id'  => 1,
            'person_id'  => $empPersonId,
            'username'   => 'iso_nurse_' . bin2hex(random_bytes(3)),
            'email'      => 'iso-nurse-' . bin2hex(random_bytes(3)) . '@example.test',
            'role'       => 'clinic_staff',
            'status'     => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->actorUserId = (int) $this->db->insertID();

        foreach ([1, 2] as $idx) {
            $this->db->table('university_users')->insert([
                'branch_id'  => 1,
                'kind'       => 'student',
                'mis_id'     => 'ISO-STU-' . $idx . '-' . bin2hex(random_bytes(3)),
                'first_name' => 'Student',
                'last_name'  => 'Case' . $idx,
                'email'      => 'stu-' . $idx . '-' . bin2hex(random_bytes(3)) . '@example.test',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($idx === 1) {
                $this->patientPersonId1 = (int) $this->db->insertID();
            } else {
                $this->patientPersonId2 = (int) $this->db->insertID();
            }
        }
    }

    protected function tearDown(): void
    {
        CurrentBranch::reset();
        parent::tearDown();
    }

    public function testIsolationDiagnosisAndNotesAreEncryptedAtRestAndAggregable(): void
    {
        $service = new IsolationTrackingService($this->db);
        $today = date('Y-m-d');

        $case1 = $service->logCase([
            'person_id'            => $this->patientPersonId1,
            'condition_code'       => 'ptb',
            'isolation_start_date' => $today,
            'isolation_days'       => 14,
            'notes'                => 'Positive sputum AFB test; referred to DOTS.',
        ], $this->actorUserId);

        $case2 = $service->logCase([
            'person_id'            => $this->patientPersonId2,
            'condition_code'       => 'ptb',
            'isolation_start_date' => $today,
            'isolation_days'       => 14,
            'notes'                => 'Household contact follow-up.',
        ], $this->actorUserId);

        // Decrypted return shape still exposes canonical condition_code + notes
        self::assertSame('ptb', $case1['condition_code']);
        self::assertSame('Positive sputum AFB test; referred to DOTS.', $case1['notes']);

        // Raw database row must contain ZERO plaintext diagnosis or notes
        $raw = $this->db->table('clinic_cases')
            ->where('branch_id', 1)
            ->where('id', (int) $case1['id'])
            ->get()
            ->getRowArray();
        self::assertNotNull($raw);
        self::assertSame(IsolationTrackingService::REDACTED_CONDITION_PLACEHOLDER, $raw['condition_code']);
        self::assertNull($raw['notes']);
        self::assertNotEmpty($raw['condition_code_cipher']);
        self::assertNotEmpty($raw['notes_cipher']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $raw['condition_code_hmac']);
        self::assertStringNotContainsString('ptb', (string) $raw['condition_code_cipher']);
        self::assertStringNotContainsString('sputum', (string) $raw['notes_cipher']);

        // AAD verification: cross-subject decryption of condition_code_cipher MUST fail
        $crypto = new EncryptionService();
        $wrongAad = EncryptionService::contextAad(1, 'clinic_cases', 'condition_code', $this->patientPersonId2);
        try {
            $crypto->decryptEnvelope((string) $raw['condition_code_cipher'], $wrongAad);
            self::fail('AAD must reject cross-subject ciphertext substitution.');
        } catch (SecurityException) {
            self::assertTrue(true);
        }

        // Listing, condition filtering, outbreak threshold alerts, and clinic summary report still work
        $listing = $service->listing(['month' => substr($today, 0, 7), 'condition' => 'ptb']);
        self::assertGreaterThanOrEqual(2, count($listing['cases']));
        self::assertSame('ptb', $listing['cases'][0]['condition_code']);
        self::assertGreaterThanOrEqual(2, $listing['conditionCounts']['ptb']['active']);

        $ptbAlert = null;
        foreach ($listing['alerts'] as $alert) {
            if ($alert['condition_code'] === 'ptb') {
                $ptbAlert = $alert;
                break;
            }
        }
        self::assertNotNull($ptbAlert, 'Anonymized outbreak threshold alert must aggregate via HMAC blind index.');
        self::assertGreaterThanOrEqual(2, $ptbAlert['case_count']);

        $summary = (new ClinicSummaryReportService($this->db))->buildSummary(['preset' => 'custom', 'from' => $today, 'to' => $today], 1);
        $codes = array_column($summary['isolation_summary'], 'code');
        self::assertContains('ptb', $codes);

        // Clearing a case appends notes into encrypted notes_cipher while keeping plaintext notes NULL
        $cleared = $service->clearCase((int) $case2['id'], $this->actorUserId, 'cleared', 'Negative repeat test.');
        self::assertStringContainsString('Clearance note: Negative repeat test.', (string) $cleared['notes']);
        $rawCleared = $this->db->table('clinic_cases')
            ->where('branch_id', 1)
            ->where('id', (int) $case2['id'])
            ->get()
            ->getRowArray();
        self::assertNull($rawCleared['notes']);
    }

    public function testEvaluationRedemptionPurgesPersonIdAndStampsAppointmentFlag(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('appointments')->insert([
            'branch_id'  => 1,
            'unit'       => 'guidance',
            'person_id'  => $this->patientPersonId1,
            'status'     => 'completed',
            'starts_at'  => $now,
            'ends_at'    => gmdate('Y-m-d H:i:s', time() + 1800),
            'local_date' => date('Y-m-d'),
            'type'       => 'routine',
            'reason'     => 'Follow-up counseling',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $appointmentId = (int) $this->db->insertID();

        $evalService = new GuidanceServiceEvaluationService(db: $this->db);
        $dispatch = new GuidanceEvaluationDispatchService(
            db: $this->db,
            evaluationService: $evalService,
            mailer: static fn (): bool => true
        );

        $issued = $dispatch->dispatchForCompletedService(
            personId: $this->patientPersonId1,
            providerUserId: $this->actorUserId,
            evaluationType: GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            context: ['appointment_id' => $appointmentId],
            tenantId: 1
        );
        self::assertTrue($issued['issued']);

        $fragment = (string) parse_url($issued['redeem_url'], PHP_URL_FRAGMENT);
        parse_str($fragment, $params);
        $rawToken = (string) ($params['token'] ?? '');
        self::assertNotEmpty($rawToken);

        $evalService->submitEvaluation($rawToken, [
            'visit_type'               => 'walk_in',
            'rating_clarity'           => 5,
            'rating_helpfulness'       => 5,
            'rating_welcoming'         => 5,
            'rating_empathy'           => 5,
            'rating_environment'       => 5,
            'future_visit_willingness' => true,
            'qualitative_comments'     => 'Helpful.',
        ], 1, [
            'id'          => $this->actorUserId + 500,
            'branch_id'   => 1,
            'person_id'   => $this->patientPersonId1,
            'role'        => 'student',
            'permissions' => ['guidance.evaluations.submit'],
        ]);

        // Token row has ALL 4 linkable columns purged (including person_id!)
        $tokenRow = $this->db->table('guidance_service_evaluations')
            ->where('branch_id', 1)
            ->where('record_kind', 'token')
            ->where('id', (int) $issued['token_id'])
            ->get()
            ->getRowArray();
        self::assertNotNull($tokenRow);
        self::assertSame('redeemed', $tokenRow['token_status']);
        self::assertNull($tokenRow['person_id'], 'PRV-01: person_id must be NULL after redemption.');
        self::assertNull($tokenRow['episode_id']);
        self::assertNull($tokenRow['session_id']);
        self::assertNull($tokenRow['encrypted_token']);

        // Appointment carries the evaluated badge cleanly without reading tokens.person_id
        $apptRow = $this->db->table('appointments')
            ->where('branch_id', 1)
            ->where('id', $appointmentId)
            ->get()
            ->getRowArray();
        self::assertSame(1, (int) ($apptRow['evaluation_completed'] ?? 0));

        $summary = $dispatch->portalSummaryForPerson($this->patientPersonId1, 1);
        self::assertEmpty($summary['pending']);
        self::assertArrayHasKey($appointmentId, $summary['evaluated_appointments']);
    }
}
