<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\PersonModel;
use App\Models\QueueEntryModel;
use App\Models\UserModel;
use App\Services\Clinic\EncounterService;
use App\Services\CurrentTenant;
use App\Services\Scheduling\QueueService;
use App\Services\Scheduling\SchedulingClock;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\FreshDatabaseTestCase;

/**
 * A queue ticket from a previous day must not open a clinical encounter.
 *
 * `WebAccessFilter` already rejects this for `clinic/encounters/start-for-ticket/{id}`, but that is a
 * path regex: rename the route and the protection disappears. `EncounterService::startEncounterForTicket()`
 * repeats the rule so it lives in the domain layer.
 *
 * The rule deliberately lives in that dedicated method rather than in `startEncounter()`, because the
 * latter is also the start-direct entry point and the retry path for an encounter opened on an earlier
 * day — neither of which the filter subjects to a ticket-date rule. Folding the check into
 * `startEncounter()` would impose a NEW restriction on those flows.
 *
 * These assertions fail if the service guard is reverted.
 */
final class EncounterTicketDateGuardTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private int $patientId;
    private int $staffUserId;

    protected function setUp(): void
    {
        parent::setUp();
        // No outer transaction: startEncounter() requires an independent one (transDepth === 0) and
        // QueueService owns its own. The runner drops this disposable schema afterwards.
        $this->db->resetTransStatus();
        CurrentTenant::set(1);

        $unique = uniqid();
        $personModel = new PersonModel($this->db);
        $personId = $personModel->insert([
            'tenant_id'  => 1,
            'kind'       => 'student',
            'mis_id'     => 'TICKET_' . $unique,
            'first_name' => 'Synthetic',
            'last_name'  => 'Patient',
        ]);
        self::assertIsInt($personId, 'Fixture person must insert: ' . json_encode($personModel->errors()));
        $this->patientId = $personId;

        $userModel = new UserModel($this->db);
        $userId = $userModel->insert([
            'tenant_id' => 1,
            'username'  => 'ticket_staff_' . $unique,
            'role'      => 'clinic_staff',
            'status'    => 'active',
        ]);
        self::assertIsInt($userId, 'Fixture user must insert: ' . json_encode($userModel->errors()));
        $this->staffUserId = $userId;
    }

    protected function tearDown(): void
    {
        CurrentTenant::reset();
        parent::tearDown();
    }

    private function service(): EncounterService
    {
        return new EncounterService(db: $this->db);
    }

    public function testRejectsATicketFromAPreviousDay(): void
    {
        $staleModel = new QueueEntryModel($this->db);
        $staleId = $staleModel->insert([
            'tenant_id'   => 1,
            'unit'        => 'clinic',
            'queue_date'  => date('Y-m-d', strtotime('-30 days')),
            'ticket_no'   => 900,
            'ticket_code' => 'CS' . substr(uniqid(), -6),
            'person_id'   => $this->patientId,
            'status'      => 'called',
            'priority'    => 'routine',
        ]);
        self::assertIsInt(
            $staleId,
            'Fixture ticket must insert: ' . json_encode($staleModel->errors()) . ' / ' . json_encode($this->db->error())
        );

        try {
            $this->service()->startEncounterForTicket($this->patientId, $this->staffUserId, $staleId);
            self::fail('A ticket from a previous day must not open an encounter.');
        } catch (\RuntimeException $error) {
            self::assertSame(409, $error->getCode(), 'Unexpected rejection: ' . $error::class . ': ' . $error->getMessage());
            self::assertSame('The queue ticket is not active today.', $error->getMessage());
        }
    }

    public function testRejectsAnUnknownTicket(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(404);

        $this->service()->startEncounterForTicket($this->patientId, $this->staffUserId, 987654321);
    }

    /** The guard must not over-restrict: a ticket for today still opens an encounter. */
    public function testAcceptsATicketForToday(): void
    {
        $queue = new QueueService(db: $this->db);
        $ticket = $queue->enqueueWalkIn('clinic', $this->patientId, 'routine');
        self::assertSame(SchedulingClock::today(), $ticket['queue_date']);
        // The service requires a called ticket before a visit, which is stricter than the filter's
        // ['waiting','called','in_consultation'] allowance — so drive the ticket to 'called' first.
        $queue->callTicket((int) $ticket['id'], $this->staffUserId, 'clinic');

        $pkg = $this->service()->startEncounterForTicket(
            $this->patientId,
            $this->staffUserId,
            (int) $ticket['id']
        );

        self::assertSame('in_progress', $pkg['encounter']['status']);
    }
}
