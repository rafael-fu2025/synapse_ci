<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\QueueService;
use App\Services\Scheduling\SchedulingClock;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once dirname(__DIR__) . '/_support/queue-race-worker.php';
require_once dirname(__DIR__) . '/_support/acceptance/AcceptanceSchema.php';

/** Run ONLY via tests/_support/acceptance/acceptance-isolated-harness.py. */
final class RemediationAcceptanceTest extends CIUnitTestCase
{

    protected function setUp(): void
    {
        // Refuse default PHPUnit BEFORE parent/framework setup can acquire a database.
        try { \QueueIsolatedSafety::environment(); }
        catch (\RuntimeException $e) { $this->markTestSkipped($e->getMessage()); }
        if (!in_array(realpath(dirname(__DIR__) . '/_support/acceptance/queue-isolated-bootstrap.php'), array_map('realpath', get_included_files()), true)) {
            $this->markTestSkipped('Guarded acceptance bootstrap required; never use the default test DB.');
        }
        \QueueIsolatedSafety::configuration();
        parent::setUp();
        $this->db = \Config\Database::connect();
        \QueueIsolatedSafety::connection($this->db);
        CurrentBranch::set(1);
        \Tests\Support\AcceptanceSchema::create($this->db);
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            while ($this->db->transDepth > 0) $this->db->transRollback();
            $this->db->resetTransStatus();
            \QueueIsolatedSafety::connection($this->db);
            foreach ($this->db->query('SHOW TABLES')->getResultArray() as $row) {
                $this->db->query('DROP TABLE `' . array_values($row)[0] . '`');
            }
            AuthenticatedUser::clear();
            CurrentBranch::reset();
        }
        parent::tearDown();
    }

    public static function departments(): array { return [['clinic', 2, 4, 'routine'], ['guidance', 3, 5, 'initial']]; }

    private function login(int $id): array
    {
        CurrentBranch::set(1);
        $actor = (new AuthenticatedUser())->forIdentity($id, 1);
        $this->assertNotNull($actor);
        session()->set(['branch_id' => 1, 'user' => $actor,
            '_auth' => ['started_at' => time(), 'last_seen_at' => time(), 'version' => 1, 'session_id' => session_id()]]);
        return $actor;
    }

    private function row(string $table, int $id): array { return $this->db->table($table)->where('id', $id)->get()->getRowArray(); }

    private function configure(string $unit, int $assignment, string $date): void
    {
        $this->db->table('provider_availability')->insert(['staff_assignment_id' => $assignment, 'unit' => $unit,
            'day_of_week' => (int) (new \DateTimeImmutable($date))->format('w'), 'start_time' => '09:00:00',
            'end_time' => '11:00:00', 'slot_duration_minutes' => 30, 'is_active' => 1]);
    }

    private function confirmed(string $unit, int $assignment, int $manager, string $type, string $date): array
    {
        $service = new AppointmentService();
        $patient = $this->login(1);
        $requested = $service->requestAppointment($unit, ['date' => $date, 'preferred_time' => '09:00', 'type' => $type], $patient, true);
        $this->assertSame('requested', $requested['status']);
        $slot = $service->getAvailableSlots($unit, $assignment, $date)[0];
        $confirmed = $service->confirmAppointment($unit, (int) $requested['id'], $slot + [
            'staff_assignment_id' => $assignment, 'version' => $requested['version']], $this->login($manager));
        $this->assertSame('confirmed', $confirmed['status']);
        $this->assertSame($assignment, (int) $confirmed['staff_assignment_id']);
        return $confirmed;
    }

    private function rejected(callable $operation, int $code, string $message): void
    {
        try { $operation(); } catch (\Throwable $e) {
            $this->assertSame($code, $e->getCode(), $e->getMessage());
            $this->assertStringContainsString($message, $e->getMessage());
            return;
        }
        $this->fail('Expected rejection: ' . $message);
    }

    #[DataProvider('departments')]
    public function testSameDayAppointmentToLinkedCareCompletion(string $unit, int $assignment, int $manager, string $type): void
    {
        $this->assertSame('Asia/Manila', SchedulingClock::now()->getTimezone()->getName());
        $this->assertSame('2037-04-26 08:00:00', SchedulingClock::timestamp());
        $date = SchedulingClock::today();
        $this->configure($unit, $assignment, $date);
        $appointment = $this->confirmed($unit, $assignment, $manager, $type, $date);
        $queue = new QueueService(db: $this->db);
        $actor = $this->login($assignment);
        $ticket = $queue->enqueueAppointment((int) $appointment['id'], $unit, $actor);
        $this->assertSame('checked_in', $this->row('appointments', (int) $appointment['id'])['status']);
        $this->assertSame((int) $appointment['id'], (int) $ticket['appointment_id']);
        $this->assertSame(1, (int) $ticket['person_id']);
        $this->assertSame($date, $ticket['queue_date']);
        // A retry must resolve to the SAME linked ticket; walk-in duplication must fail.
        $this->assertSame($ticket['id'], $queue->enqueueAppointment((int) $appointment['id'], $unit, $actor)['id']);
        $this->rejected(fn () => $queue->enqueueWalkIn($unit, 1), 409, 'already has');
        $this->assertSame(1, $this->db->table('queue_entries')->countAllResults());
        $queue->callTicket((int) $ticket['id'], $assignment, $unit);
        if ($unit === 'clinic') {
            $service = new \App\Services\Clinic\EncounterService(db: $this->db);
            $care = $service->startEncounter(1, $assignment, (int) $ticket['id'], (int) $appointment['id'], 'Synthetic acceptance visit')['encounter'];
            $this->assertSame((int) $ticket['id'], (int) $care['queue_entry_id']);
            $this->assertSame((int) $appointment['id'], (int) $care['appointment_id']);
            $again = $service->startEncounter(1, $assignment, (int) $ticket['id'], (int) $appointment['id']);
            $this->assertSame($care['id'], $again['encounter']['id']);
            $done = $service->completeEncounter((int) $care['id'], 'discharged');
            $this->assertSame('completed', $done['encounter']['status']);
            $this->assertSame(1, $this->db->table('patient_charts')->countAllResults());
        } else {
            $service = new \App\Services\Guidance\GuidanceCaseService(db: $this->db,
                encryptionService: new \App\Services\Crypto\EncryptionService(str_repeat('ab', 32)));
            $case = $service->createCase(1, $assignment, 'Synthetic acceptance case')['case'];
            $care = $service->openSession((int) $case['id'], $assignment, 'intake', (int) $ticket['id'], (int) $appointment['id']);
            $this->assertSame((int) $ticket['id'], (int) $care['queue_entry_id']);
            $this->assertSame((int) $appointment['id'], (int) $care['appointment_id']);
            $this->assertSame($care['id'], $service->openSession((int) $case['id'], $assignment, 'intake', (int) $ticket['id'], (int) $appointment['id'])['id']);
            $this->assertSame('completed', $service->closeSession((int) $care['id'])['status']);
            $this->assertSame(1, $this->db->table('patient_charts')->countAllResults());
        }
        $this->assertSame('done', $this->row('queue_entries', (int) $ticket['id'])['status']);
        $this->assertSame('completed', $this->row('appointments', (int) $appointment['id'])['status']);
    }

    #[DataProvider('departments')]
    public function testSundayIsEligibleOnlyWithSyntheticConfiguredSchedule(string $unit, int $assignment, int $manager, string $type): void
    {
        $date = SchedulingClock::today();
        $this->assertSame('0', (new \DateTimeImmutable($date))->format('w'));
        $service = new AppointmentService();
        $this->assertSame([], $service->getAvailableSlots($unit, $assignment, $date));
        $this->configure($unit, $assignment, $date);
        $slots = $service->getAvailableSlots($unit, $assignment, $date);
        $this->assertCount(4, $slots);
        $this->assertTrue($slots[0]['available']);
        $this->assertSame('confirmed', $this->confirmed($unit, $assignment, $manager, $type, $date)['status']);
    }

    #[DataProvider('departments')]
    public function testFutureCheckInCannotIssueTicket(string $unit, int $assignment, int $manager, string $type): void
    {
        $date = SchedulingClock::now()->modify('+1 day')->format('Y-m-d');
        $this->configure($unit, $assignment, $date);
        $appointment = $this->confirmed($unit, $assignment, $manager, $type, $date);
        $before = $this->row('appointments', (int) $appointment['id']);
        $this->rejected(fn () => (new QueueService(db: $this->db))->enqueueAppointment((int) $appointment['id'], $unit, $this->login($assignment)), 409, 'appointment date');
        $this->assertSame($before, $this->row('appointments', (int) $appointment['id']));
        $this->assertSame(0, $this->db->table('queue_entries')->countAllResults());
        $this->assertSame(0, $this->db->table('daily_ticket_counters')->countAllResults());
    }

    public function testInventoryStaffCanReceiveButCannotChangeCatalogOrAdjustStock(): void
    {
        $this->login(2);
        $this->db->table('clinic_medicines')->insert(['id' => 1, 'name' => 'Synthetic medicine', 'generic_name' => 'Synthetic generic',
            'category' => 'Synthetic', 'dosage_form' => 'Tablet', 'strength' => '1mg', 'unit_of_measure' => 'tablet']);
        $service = new \App\Services\Clinic\InventoryService($this->db);
        $receipt = ['batch_number' => 'ACCEPTANCE-LOT', 'expiration_date' => '2099-12-31', 'quantity' => 12,
            'supplier' => 'Synthetic supplier', 'reference' => 'ACCEPTANCE-RECEIPT'];
        $result = $service->receive(1, $receipt, 2, 'acceptance-receipt-001');
        $this->assertFalse($result['replayed']);
        $this->assertSame('receipt', $result['operation']['type']);
        $this->assertSame(12, (int) $this->row('clinic_medicines', 1)['total_stock']);
        $this->assertSame(12, (int) $result['movements'][0]['delta']);
        $batch = $this->db->table('clinic_medicine_batches')->get()->getRowArray();
        $this->assertSame(12, (int) $batch['remaining_quantity']);
        $this->assertTrue($service->receive(1, $receipt, 2, 'acceptance-receipt-001')['replayed']);
        $before = $this->row('clinic_medicines', 1);
        $this->rejected(fn () => $service->saveMedicine(1, ['name' => 'Forbidden rename', 'version' => $before['version']], 2), 403, 'role not permitted');
        $this->rejected(fn () => $service->adjust((int) $batch['id'], ['quantity' => 1, 'reason' => 'damaged', 'note' => 'Synthetic'], 2, 'acceptance-adjust-001'), 403, 'role not permitted');
        $this->assertSame($before, $this->row('clinic_medicines', 1));
        $this->assertSame($batch, $this->row('clinic_medicine_batches', (int) $batch['id']));
        $this->assertSame(1, $this->db->table('clinic_stock_ledger')->countAllResults());
        $this->assertSame(1, $this->db->table('clinic_stock_ledger')->countAllResults());
    }

    public function testBankCopyPublishIdentifiedResponseAndCsvContent(): void
    {
        $this->login(5);
        $bank = new \App\Services\Guidance\QuestionBankService();
        $question = ['type' => 'single', 'label' => 'Preferred synthetic service time?', 'required' => true, 'options' => ['Morning', 'Afternoon']];
        $input = ['category' => 'Service feedback', 'audience' => 'students', 'review_note' => 'Synthetic non-screening fixture', 'question' => $question];
        $id = $bank->create($input);
        $copy = $bank->get($id)['question'] + ['bank_id' => $id, 'bank_revision' => 1];
        $surveys = new \App\Services\Guidance\SurveyService();
        $survey = $surveys->create(['title' => 'Synthetic acceptance survey', 'description' => '', 'audience' => 'students', 'starts_at' => '', 'ends_at' => '', 'questions' => [$copy]]);
        $surveys->publish((int) $survey['id'], $survey['version']);
        $this->assertSame('published', $this->row('surveys', (int) $survey['id'])['status']);
        // Later live-bank revisions must not alter the published copy or exported header.
        $bank->update($id, array_replace($input, ['version' => 1, 'question' => array_replace($question, ['label' => 'Later live-bank label'])]));
        $this->login(1);
        $response = $surveys->submit((int) $survey['id'], [0]);
        $stored = $this->row('survey_responses', $response);
        $this->assertSame(1, (int) $stored['person_id']);
        $this->assertStringNotContainsString('Morning', $stored['payload_cipher']);
        $this->login(5);
        $date = (new \DateTimeImmutable($stored['submitted_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Manila'))->format('Y-m-d');
        $range = ['from' => $date, 'to' => $date];
        $this->rejected(fn () => $surveys->exportResponses((int) $survey['id'], $range), 422, 'Confirm');
        $export = $surveys->exportResponses((int) $survey['id'], $range + ['confirm_identified' => '1']);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $export['csv']); rewind($stream);
        $header = fgetcsv($stream); $answer = fgetcsv($stream); $end = fgetcsv($stream); fclose($stream);
        $this->assertSame('Q1: Preferred synthetic service time?', $header[4]);
        $this->assertSame([(string) $response, 'Synthetic', 'Person1'], array_slice($answer, 0, 3));
        $this->assertSame('Morning', $answer[4]);
        $this->assertFalse($end);
        $this->assertStringNotContainsString('Later live-bank label', $export['csv']);
        $this->assertTrue((new \App\Services\Audit\AuditService())->verifyChain(1)['valid']);
    }
}
