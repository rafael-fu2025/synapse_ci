<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Seeds\PermissionsAndRolesSeeder;
use App\Libraries\TablePage;
use App\Models\AppointmentModel;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\Guidance\GuidanceCallSlipService;
use App\Services\Guidance\GuidanceFormDefinitionService;
use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\QueueService;
use App\Services\Scheduling\SchedulingClock;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Tests\Support\FreshDatabaseTestCase;

final class AppointmentCheckInOfficeResolutionTest extends FreshDatabaseTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private int $tenant = 1;
    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();
        AuthenticatedUser::clear();
        CurrentBranch::set($this->tenant);
        $this->db = Database::connect();
        $this->suffix = bin2hex(random_bytes(4));
        (new PermissionsAndRolesSeeder(new Database(), $this->db))->run();
        (new GuidanceFormDefinitionService())->syncManifestToDatabase($this->tenant);
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        $_SESSION = [];
        CurrentBranch::reset();
        parent::tearDown();
    }

    public function testResolveStaffAssignmentIdPrefersStaffKindAndRespectsInactive(): void
    {
        $counselor = $this->createUser('guidance', 'counsellor', 'Guidance');

        // Seed a practitioner row with user_id set (the row type the old query mistakenly picked).
        $this->db->table('unit_staff')->insert([
            'branch_id'           => $this->tenant,
            'staff_kind'          => 'practitioner',
            'unit'                => 'guidance',
            'person_id'           => $counselor['person_id'],
            'user_id'             => $counselor['id'],
            'credential_tier'     => 'licensed_counselor',
            'professional_standing' => 'active',
            'status'              => 'active',
            'is_active'           => 1,
            'created_at'          => gmdate('Y-m-d H:i:s'),
            'updated_at'          => gmdate('Y-m-d H:i:s'),
        ]);
        $practitionerRowId = (int) $this->db->insertID();

        $resolvedId = AppointmentService::resolveStaffAssignmentId('guidance', $counselor['id'], $this->tenant, true, $counselor['id']);
        $this->assertNotNull($resolvedId);
        $this->assertNotSame($practitionerRowId, $resolvedId);

        $row = $this->db->table('unit_staff')
            ->where('branch_id', $this->tenant)
            ->where('id', $resolvedId)
            ->get()
            ->getRowArray();
        $this->assertSame('staff', $row['staff_kind'] ?? null);
        $this->assertSame('active', $row['status'] ?? null);

        // Explicitly deactivating the scheduling assignment must not be overridden.
        $this->db->table('unit_staff')
            ->where('branch_id', $this->tenant)
            ->where('id', $resolvedId)
            ->update(['status' => 'inactive']);
        $this->assertNull(AppointmentService::resolveStaffAssignmentId('guidance', $counselor['id'], $this->tenant, true, $counselor['id']));

        // An employee outside Guidance must not be auto-enrolled into Guidance.
        $otherDept = $this->createUser('other', 'employee', 'Accounting');
        $this->assertNull(AppointmentService::resolveStaffAssignmentId('guidance', $otherDept['id'], $this->tenant, true, $counselor['id']));
    }

    public function testCallSlipAutoBooksCheckInReadyAppointmentAndOriginMetadata(): void
    {
        $student = $this->createUser('stu', 'student', null);
        $counselor = $this->createUser('coun', 'counsellor', 'Guidance');
        $this->db->table('unit_staff')->insert([
            'branch_id'         => $this->tenant,
            'staff_kind'        => 'practitioner',
            'unit'              => 'guidance',
            'person_id'         => $counselor['person_id'],
            'user_id'           => $counselor['id'],
            'credential_tier'   => 'licensed_counselor',
            'professional_standing' => 'active',
            'status'            => 'active',
            'is_active'         => 1,
            'created_at'        => gmdate('Y-m-d H:i:s'),
            'updated_at'        => gmdate('Y-m-d H:i:s'),
        ]);

        $today = SchedulingClock::today();
        $slip = (new GuidanceCallSlipService())->issueCallSlip([
            'person_id'                 => $student['person_id'],
            'call_date'                 => $today,
            'call_time'                 => '15:00',
            'purpose'                   => 'personal_counseling',
            'issuing_counselor_user_id' => $counselor['id'],
            'actor'                     => $counselor,
        ], $this->tenant);

        $scheduled = (new AppointmentModel())->getScheduledPage('guidance', $today, TablePage::forList([]));
        $matching = array_values(array_filter(
            $scheduled['appointments'],
            static fn (array $row): bool => (int) $row['person_id'] === $student['person_id']
        ));
        $this->assertCount(1, $matching);
        $appt = $matching[0];
        $this->assertNotEmpty($appt['staff_assignment_id']);
        $this->assertSame($counselor['person_id'], (int) ($appt['booked_by_person_id'] ?? 0));

        $origin = AppointmentService::describeOrigin($appt);
        $this->assertSame('call_slip', $origin['key']);
        $this->assertSame('Call Slip', $origin['label']);
        $this->assertSame($slip['call_slip_number'], $origin['detail']);

        // Same-day check-in succeeds cleanly and syncs the call slip.
        $ticket = (new QueueService())->enqueueAppointment((int) $appt['id'], 'guidance', $counselor);
        $this->assertSame('waiting', $ticket['status']);

        $updatedSlip = $this->db->table('guidance_call_slips')
            ->where('branch_id', $this->tenant)
            ->where('id', (int) $slip['id'])
            ->get()
            ->getRowArray();
        $this->assertSame('attended', $updatedSlip['attendance_status'] ?? null);
    }

    public function testCheckInHealsLegacyNullAndPractitionerStaffAssignmentForOfficeBookings(): void
    {
        $student = $this->createUser('stu2', 'student', null);
        $counselor = $this->createUser('coun2', 'counsellor', 'Guidance');
        $this->db->table('unit_staff')->insert([
            'branch_id'         => $this->tenant,
            'staff_kind'        => 'practitioner',
            'unit'              => 'guidance',
            'person_id'         => $counselor['person_id'],
            'user_id'           => $counselor['id'],
            'credential_tier'   => 'licensed_counselor',
            'professional_standing' => 'active',
            'status'            => 'active',
            'is_active'         => 1,
            'created_at'        => gmdate('Y-m-d H:i:s'),
            'updated_at'        => gmdate('Y-m-d H:i:s'),
        ]);
        $practitionerRowId = (int) $this->db->insertID();

        $today = SchedulingClock::today();
        $nowManila = SchedulingClock::timestamp();

        // 1. Legacy office booking with NULL staff_assignment_id but valid provider_user_id.
        $this->db->table('appointments')->insert([
            'branch_id'            => $this->tenant,
            'unit'                 => 'guidance',
            'person_id'            => $student['person_id'],
            'provider_user_id'     => $counselor['id'],
            'staff_assignment_id'  => null,
            'starts_at'            => $today . ' 10:00:00',
            'ends_at'              => $today . ' 10:30:00',
            'local_date'           => $today,
            'status'               => 'confirmed',
            'type'                 => 'follow_up',
            'reason'               => 'Follow-up counseling session',
            'booked_by_user_id'    => $counselor['id'],
            'confirmed_by_user_id' => $counselor['id'],
            'confirmed_at'         => $nowManila,
            'version'              => 1,
            'created_at'           => gmdate('Y-m-d H:i:s'),
            'updated_at'           => gmdate('Y-m-d H:i:s'),
        ]);
        $nullApptId = (int) $this->db->insertID();

        $ticket1 = (new QueueService())->enqueueAppointment($nullApptId, 'guidance', $counselor);
        $this->assertSame('waiting', $ticket1['status']);
        $healed1 = $this->db->table('appointments')->where('branch_id', $this->tenant)->where('id', $nullApptId)->get()->getRowArray();
        $this->assertSame('checked_in', $healed1['status'] ?? null);
        $this->assertNotEmpty($healed1['staff_assignment_id']);
        $this->assertNotSame($practitionerRowId, (int) $healed1['staff_assignment_id']);

        // 2. Legacy office booking whose staff_assignment_id mistakenly stored the practitioner row ID.
        $this->db->table('appointments')->insert([
            'branch_id'            => $this->tenant,
            'unit'                 => 'guidance',
            'person_id'            => $student['person_id'],
            'provider_user_id'     => $counselor['id'],
            'staff_assignment_id'  => $practitionerRowId,
            'starts_at'            => $today . ' 11:00:00',
            'ends_at'              => $today . ' 11:30:00',
            'local_date'           => $today,
            'status'               => 'confirmed',
            'type'                 => 'follow_up',
            'reason'               => 'Guidance Call Slip CS-20261221-9999 — Counseling',
            'booked_by_user_id'    => $counselor['id'],
            'confirmed_by_user_id' => $counselor['id'],
            'confirmed_at'         => $nowManila,
            'version'              => 1,
            'created_at'           => gmdate('Y-m-d H:i:s'),
            'updated_at'           => gmdate('Y-m-d H:i:s'),
        ]);
        $badStaffApptId = (int) $this->db->insertID();

        $ticket2 = (new QueueService())->enqueueAppointment($badStaffApptId, 'guidance', $counselor);
        $this->assertSame('waiting', $ticket2['status']);
        $healed2 = $this->db->table('appointments')->where('branch_id', $this->tenant)->where('id', $badStaffApptId)->get()->getRowArray();
        $this->assertSame('checked_in', $healed2['status'] ?? null);
        $this->assertSame((int) $healed1['staff_assignment_id'], (int) $healed2['staff_assignment_id']);
    }

    /** @return array<string, mixed> */
    private function createUser(string $tag, string $role, ?string $department): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $isStudent = $role === 'student';
        $personRow = [
            'branch_id'  => $this->tenant,
            'kind'       => $isStudent ? 'student' : 'employee',
            'mis_id'     => strtoupper($tag) . '-' . $this->suffix . '-' . random_int(100, 999),
            'first_name' => ucfirst($tag),
            'last_name'  => 'Fixture',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (!$isStudent) {
            $personRow['department'] = $department ?? 'Guidance';
            $personRow['position'] = 'Counselor';
            $personRow['employment_status'] = 'active';
        }
        $this->db->table('university_users')->insert($personRow);
        $personId = (int) $this->db->insertID();

        $this->db->table('user_accounts')->insert([
            'branch_id'     => $this->tenant,
            'person_id'     => $personId,
            'username'      => $tag . '_' . $this->suffix . '_' . random_int(100, 999),
            'role'          => $role,
            'status'        => 'active',
            'password_hash' => password_hash('Secret#1234', PASSWORD_BCRYPT),
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $userId = (int) $this->db->insertID();

        return [
            'id'        => $userId,
            'branch_id' => $this->tenant,
            'person_id' => $personId,
            'role'      => $role,
        ];
    }
}
