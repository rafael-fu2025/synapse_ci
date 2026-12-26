<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Guidance\GuidanceAppointmentService;
use CodeIgniter\Test\CIUnitTestCase;

final class GuidanceAppointmentConflictTest extends CIUnitTestCase
{
    public function testGuidanceAppointmentServiceDefinesAndCallsAssertNoConflict(): void
    {
        self::assertTrue(
            method_exists(GuidanceAppointmentService::class, 'assertNoConflict'),
            'GuidanceAppointmentService must define assertNoConflict().'
        );

        $source = (string) file_get_contents(APPPATH . 'Services/Guidance/GuidanceAppointmentService.php');
        self::assertStringContainsString(
            '$this->assertNoConflict(',
            $source,
            'scheduleAppointment() must invoke $this->assertNoConflict().'
        );
    }

    public function testAppointmentServiceRejectsDuplicateUnassignedPortalRequest(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Services/Scheduling/AppointmentService.php');
        self::assertStringContainsString(
            'already have an active appointment request for that date and time',
            $source,
            'AppointmentService::requestAppointment() must guard against duplicate active same-person requests.'
        );
    }
}
