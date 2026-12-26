<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Referrals\ReferralService;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

final class ReferralPhysicianAccessTest extends CIUnitTestCase
{
    public function testClinicPhysicianMapsToClinicModule(): void
    {
        $this->assertSame('clinic', ReferralService::ownModule(['role' => 'clinic_physician']));
        $this->assertSame('clinic', ReferralService::ownModule(['role' => 'clinic_admin']));
        $this->assertSame('clinic', ReferralService::ownModule(['role' => 'clinic_staff']));
        $this->assertSame('clinic', ReferralService::ownModule(['role' => 'clinic_intern']));
        $this->assertSame('guidance', ReferralService::ownModule(['role' => 'counsellor']));
        $this->assertNull(ReferralService::ownModule(['role' => 'superadmin']));
    }

    public function testUnauthorizedRolesThrow403(): void
    {
        foreach (['student', 'employee', 'report_viewer', 'audit_reader', 'facilities_op'] as $role) {
            try {
                ReferralService::ownModule(['role' => $role]);
                $this->fail("Expected 403 for role '{$role}'.");
            } catch (RuntimeException $e) {
                $this->assertSame(403, $e->getCode());
            }
        }
    }
}
