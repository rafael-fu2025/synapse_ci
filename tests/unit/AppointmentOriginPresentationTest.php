<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\SchedulingClock;
use CodeIgniter\Test\CIUnitTestCase;

final class AppointmentOriginPresentationTest extends CIUnitTestCase
{
    public function testDescribeOriginClassifiesAllCreationModes(): void
    {
        $callSlip = AppointmentService::describeOrigin([
            'unit'                => 'guidance',
            'person_id'           => 50,
            'booked_by_user_id'   => 9,
            'confirmed_by_user_id'=> 9,
            'provider_user_id'    => 9,
            'booked_by_person_id' => 90,
            'type'                => 'follow_up',
            'reason'              => 'Guidance Call Slip CS-20261221-0001 — Counseling Follow Up',
        ]);
        $this->assertSame('call_slip', $callSlip['key']);
        $this->assertSame('Call Slip', $callSlip['label']);
        $this->assertSame('brand', $callSlip['tone']);
        $this->assertSame('CS-20261221-0001', $callSlip['detail']);

        $clinicReferral = AppointmentService::describeOrigin([
            'unit'                => 'clinic',
            'person_id'           => 50,
            'booked_by_user_id'   => 12,
            'confirmed_by_user_id'=> 12,
            'provider_user_id'    => 12,
            'booked_by_person_id' => 92,
            'type'                => 'follow_up',
            'reason'              => 'Clinic Referral REF-2026-0042 — Medical Follow-up',
        ]);
        $this->assertSame('referral', $clinicReferral['key']);
        $this->assertSame('Referral Handoff', $clinicReferral['label']);
        $this->assertSame('REF-2026-0042', $clinicReferral['detail']);

        $clinicReferralCustom = AppointmentService::describeOrigin([
            'unit'                => 'clinic',
            'person_id'           => 50,
            'booked_by_user_id'   => 12,
            'confirmed_by_user_id'=> 12,
            'provider_user_id'    => 12,
            'booked_by_person_id' => 92,
            'type'                => 'follow_up',
            'reason'              => 'BP monitoring after guidance referral',
        ]);
        $this->assertSame('referral', $clinicReferralCustom['key']);
        $this->assertSame('Referral Handoff', $clinicReferralCustom['label']);
        $this->assertSame('BP monitoring after guidance referral', $clinicReferralCustom['detail']);

        $sessionFollowUpDefault = AppointmentService::describeOrigin([
            'unit'                => 'guidance',
            'person_id'           => 50,
            'booked_by_user_id'   => 9,
            'confirmed_by_user_id'=> 9,
            'provider_user_id'    => 9,
            'booked_by_person_id' => 90,
            'type'                => 'follow_up',
            'reason'              => 'Follow-up counseling session',
        ]);
        $this->assertSame('session_followup', $sessionFollowUpDefault['key']);
        $this->assertSame('Session Follow-up', $sessionFollowUpDefault['label']);
        $this->assertSame('sky', $sessionFollowUpDefault['tone']);
        $this->assertNull($sessionFollowUpDefault['detail']);

        $sessionFollowUpCustom = AppointmentService::describeOrigin([
            'unit'                => 'guidance',
            'person_id'           => 50,
            'booked_by_user_id'   => 9,
            'confirmed_by_user_id'=> 9,
            'provider_user_id'    => 9,
            'booked_by_person_id' => 90,
            'type'                => 'follow_up',
            'reason'              => 'Review study plan next week',
        ]);
        $this->assertSame('session_followup', $sessionFollowUpCustom['key']);
        $this->assertSame('Review study plan next week', $sessionFollowUpCustom['detail']);

        $selfBooked = AppointmentService::describeOrigin([
            'unit'                => 'guidance',
            'person_id'           => 50,
            'booked_by_user_id'   => 500,
            'booked_by_person_id' => 50,
            'type'                => 'initial',
            'reason'              => 'Academic stress',
        ]);
        $this->assertSame('self_booked', $selfBooked['key']);
        $this->assertSame('Self-booked', $selfBooked['label']);
        $this->assertSame('neutral', $selfBooked['tone']);

        $staffRequested = AppointmentService::describeOrigin([
            'unit'                => 'guidance',
            'person_id'           => 50,
            'booked_by_user_id'   => 9,
            'booked_by_person_id' => 90,
            'type'                => 'initial',
            'reason'              => 'Walk-in follow-up booking',
        ]);
        $this->assertSame('staff_requested', $staffRequested['key']);
        $this->assertSame('Staff-requested', $staffRequested['label']);
        $this->assertSame('amber', $staffRequested['tone']);

        $fallback = AppointmentService::describeOrigin([
            'unit' => 'guidance',
            'type' => 'initial',
        ]);
        $this->assertSame('unknown', $fallback['key']);
        $this->assertSame('', $fallback['label']);
    }

    public function testGuidanceAppointmentsViewRendersOriginTagsStudentHeaderAndProviderCheckIn(): void
    {
        session()->set('user', ['id' => 7, 'role' => 'guidance_admin']);
        $today = SchedulingClock::today();
        $emptyPage = ['page' => 1, 'per_page' => 25, 'total' => 1, 'filtered' => 1, 'pages' => 1, 'from' => 1, 'to' => 1];

        $html = view('appointments/index', [
            'title'               => 'Guidance Appointments',
            'pageTitle'           => 'Guidance Appointments',
            'unit'                => 'guidance',
            'date'                => $today,
            'requests'            => [[
                'id'                  => 10,
                'unit'                => 'guidance',
                'person_id'           => 50,
                'first_name'          => 'Test',
                'last_name'           => 'Student',
                'mis_id'              => '2026-0001',
                'starts_at'           => $today . ' 13:00:00',
                'type'                => 'initial',
                'reason'              => 'Need advice',
                'booked_by_user_id'   => 500,
                'booked_by_person_id' => 50,
            ]],
            'appointments'        => [[
                'id'                   => 11,
                'unit'                 => 'guidance',
                'person_id'            => 50,
                'first_name'           => 'Test',
                'last_name'            => 'Student',
                'mis_id'               => '2026-0001',
                'provider_name'        => 'test.counsellor2',
                'provider_user_id'     => 9,
                'staff_assignment_id'  => null,
                'starts_at'            => $today . ' 10:00:00',
                'local_date'           => $today,
                'type'                 => 'follow_up',
                'status'               => 'confirmed',
                'version'              => 1,
                'booked_by_user_id'    => 9,
                'confirmed_by_user_id' => 9,
                'booked_by_person_id'  => 90,
                'reason'               => 'Guidance Call Slip CS-20261221-0009 — Counseling',
            ]],
            'pendingPagination'   => $emptyPage,
            'scheduledPagination' => $emptyPage,
        ]);

        $this->assertStringContainsString('<th scope="col">Student / employee</th>', $html);
        $this->assertStringNotContainsString('<th scope="col">Patient</th>', $html);
        $this->assertStringContainsString('Self-booked', $html);
        $this->assertStringContainsString('Call Slip', $html);
        $this->assertStringContainsString('CS-20261221-0009', $html);
        $this->assertStringContainsString('Check-in to Queue', $html);
    }
}
