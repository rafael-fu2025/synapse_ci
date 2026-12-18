<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PortalAppointmentDetailViewTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper(['form', 'url']);
        service('request')->setGlobal('get', ['fragment' => '1']);
    }

    public function testRequestUtcAndConfirmationManilaTimesRenderAsManilaLocalTime(): void
    {
        $html = view('portal/appointment_detail', [
            'title' => 'Appointment details',
            'cancelUrl' => '/',
            'appointment' => [
                'id' => 13,
                'unit' => 'clinic',
                'status' => 'completed',
                'type' => 'referral_based',
                'reason' => '',
                'starts_at' => '2026-10-22 11:00:00',
                'ends_at' => '2026-10-22 11:15:00',
                'created_at' => '2026-10-22 01:57:00',
                'confirmed_at' => '2026-10-22 09:57:00',
                'provider_name' => 'Fixture Provider',
            ],
        ]);

        $this->assertStringContainsString('Oct 22, 2026 · 9:57 AM', $html);
        $this->assertStringNotContainsString('Oct 22, 2026 · 1:57 AM', $html);
        $this->assertStringContainsString('Requested on', $html);
        $this->assertStringContainsString('Confirmed on', $html);
    }

    public function testAppointmentDetailDisplaysOnlyStartTimeWithoutEstimatedEndTime(): void
    {
        foreach (['requested', 'scheduled', 'confirmed', 'checked_in', 'completed'] as $status) {
            \Config\Services::resetSingle('renderer');
            $html = $this->detail([
                'status' => $status,
                'starts_at' => '2026-12-18 10:15:00',
                'ends_at' => '2026-12-18 10:30:00',
            ]);
            $this->assertStringContainsString('10:15 AM', $html);
            $this->assertStringNotContainsString('10:30 AM', $html);
            $this->assertStringNotContainsString('10:15 AM –', $html);
        }
    }

    public function testPortalAppointmentsListAndDashboardPreviewDisplayOnlyStartTime(): void
    {
        $appointment = [
            'id' => 124,
            'unit' => 'clinic',
            'status' => 'confirmed',
            'type' => 'routine',
            'local_date' => '2026-12-18',
            'starts_at' => '2026-12-18 10:15:00',
            'ends_at' => '2026-12-18 10:30:00',
            'start_time' => '10:15:00',
            'end_time' => '10:30:00',
        ];

        \Config\Services::resetSingle('renderer');
        $appointmentsHtml = view('portal/index', [
            'chart' => [],
            'activeTickets' => [],
            'activePane' => 'appointments',
            'filters' => ['service' => 'all', 'status' => 'active', 'sort' => 'upcoming', 'per_page' => 25],
            'pagination' => ['page' => 1, 'pages' => 1, 'per_page' => 25, 'total' => 1, 'filtered' => 1, 'from' => 1, 'to' => 1],
            'appointments' => [$appointment],
        ], ['saveData' => false]);

        $this->assertStringContainsString('Dec 18, 2026', $appointmentsHtml);
        $this->assertMatchesRegularExpression('/<span class="pa-time">\s*10:15 AM\s*<\/span>/', $appointmentsHtml);
        $this->assertStringNotContainsString('10:30 AM', $appointmentsHtml);

        \Config\Services::resetSingle('renderer');
        $dashboardHtml = view('portal/index', [
            'chart' => [],
            'activeTickets' => [],
            'activePane' => 'dashboard',
            'upcomingAppointments' => [$appointment],
            'upcomingAppointmentsCount' => 1,
            'filters' => ['service' => 'all', 'status' => 'active', 'sort' => 'upcoming', 'per_page' => 25],
            'pagination' => ['page' => 1, 'pages' => 1, 'per_page' => 25, 'total' => 1, 'filtered' => 1, 'from' => 1, 'to' => 1],
            'appointments' => [$appointment],
        ], ['saveData' => false]);

        $this->assertStringContainsString('Dec 18, 2026', $dashboardHtml);
        $this->assertStringContainsString('10:15 AM', $dashboardHtml);
        $this->assertStringNotContainsString('10:30 AM', $dashboardHtml);
    }

    public static function cancelledReasonCases(): iterable
    {
        foreach (['clinic', 'guidance'] as $unit) {
            yield $unit . ' distinct reasons' => [$unit, 'Follow-up appointment', 'Unable to attend', 'Follow-up appointment', 'Unable to attend'];
            yield $unit . ' cancellation only' => [$unit, '', 'Schedule conflict', 'Not provided', 'Schedule conflict'];
            yield $unit . ' legacy missing reason' => [$unit, 'Original request', null, 'Original request', 'Not recorded'];
            yield $unit . ' legacy blank reason' => [$unit, 'Original request', '   ', 'Original request', 'Not recorded'];
            yield $unit . ' zero is valid text' => [$unit, '0', '0', '0', '0'];
            yield $unit . ' escaped text' => [$unit, '<script>request()</script>', '<img src=x onerror=alert(1)>', '&lt;script&gt;request()&lt;/script&gt;', '&lt;img src=x onerror=alert(1)&gt;'];
        }
    }

    #[DataProvider('cancelledReasonCases')]
    public function testCancelledDetailsDisplayBothReasonsWithoutConflatingThem(string $unit, string $reason, ?string $cancellationReason, string $expectedReason, string $expectedCancellation): void
    {
        $html = $this->detail(['unit' => $unit, 'status' => 'cancelled', 'reason' => $reason, 'cancellation_reason' => $cancellationReason]);
        $this->assertMatchesRegularExpression('/<dt[^>]*>Appointment reason<\/dt>\s*<dd[^>]*>' . preg_quote($expectedReason, '/') . '<\/dd>/', $html);
        $this->assertMatchesRegularExpression('/<dt[^>]*>Cancellation reason<\/dt>\s*<dd[^>]*>' . preg_quote($expectedCancellation, '/') . '<\/dd>/', $html);
        $this->assertStringNotContainsString('<script>request()</script>', $html);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $html);
    }

    public function testActiveDetailsDoNotShowStaleCancellationMetadata(): void
    {
        foreach (['requested', 'scheduled', 'confirmed', 'checked_in', 'completed', 'no_show'] as $status) {
            \Config\Services::resetSingle('renderer');
            $html = $this->detail(['status' => $status, 'reason' => 'Appointment request reason', 'cancellation_reason' => 'Stale cancellation metadata']);
            $this->assertStringContainsString('Appointment request reason', $html);
            $this->assertStringNotContainsString('>Cancellation reason<', $html);
            $this->assertStringNotContainsString('Stale cancellation metadata', $html);
        }
    }

    public function testReasonLineBreaksArePreservedAfterEscaping(): void
    {
        $html = $this->detail(['status' => 'cancelled', 'reason' => "Line one\nLine two", 'cancellation_reason' => "First line\n<script>literal text</script>"]);
        $this->assertStringContainsString("Line one<br />\nLine two", $html);
        $this->assertStringContainsString("First line<br />\n&lt;script&gt;literal text&lt;/script&gt;", $html);
    }

    private function detail(array $changes): string
    {
        return view('portal/appointment_detail', [
            'title' => 'Appointment details', 'cancelUrl' => '/portal',
            'appointment' => $changes + [
                'id' => 13, 'unit' => 'clinic', 'status' => 'requested', 'type' => 'routine',
                'reason' => '', 'starts_at' => '2026-10-22 11:00:00', 'ends_at' => '2026-10-22 11:15:00',
                'created_at' => null, 'confirmed_at' => null, 'provider_name' => null,
            ],
        ]);
    }
}
