<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Guidance\GuidanceClinicalFormService;
use CodeIgniter\Test\CIUnitTestCase;

final class Phase3WorkflowAndUiPolishTest extends CIUnitTestCase
{
    public function testCallSlipWebAckRouteAndButtonExist(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        self::assertStringContainsString(
            "portal/call-slips/(:num)/acknowledge",
            $routes,
            'POST portal/call-slips/(:num)/acknowledge route must exist.'
        );

        $view = (string) file_get_contents(APPPATH . 'Views/portal/call_slips.php');
        self::assertStringContainsString('/acknowledge', $view);
        self::assertStringContainsString('data-confirm=', $view);
    }

    public function testQueueBoardUsesClientWordingForGuidance(): void
    {
        $view = (string) file_get_contents(APPPATH . 'Views/queue/board_partial.php');
        self::assertStringContainsString('Total Clients', $view);
        self::assertStringContainsString('No clients waiting', $view);
    }

    public function testClinicDashboardWordingUpdated(): void
    {
        $view = (string) file_get_contents(APPPATH . 'Views/clinic/dashboard.php');
        self::assertStringNotContainsString('Manila business days', $view);
        self::assertStringNotContainsString('All charts sealed', $view);
    }

    public function testReferralCloseHonorsDeclineAction(): void
    {
        $ctrl = (string) file_get_contents(APPPATH . 'Controllers/ReferralController.php');
        self::assertStringContainsString("getPost('action') === 'decline'", $ctrl);

        $svc = (string) file_get_contents(APPPATH . 'Services/Referrals/ReferralService.php');
        self::assertStringContainsString("\$decline ? 'declined' : 'closed'", $svc);
    }

    public function testClinicalFormCanonicalKeyResolvesShortCodes(): void
    {
        $svc = new GuidanceClinicalFormService();
        self::assertSame('psychosocial_support_interview', $svc->resolveCanonicalKey('PIF-008'));
        self::assertSame('psychosocial_support_contact', $svc->resolveCanonicalKey('pcf-008'));
        self::assertSame('counseling_contact_sheet', $svc->resolveCanonicalKey('CCF-009'));
    }

    public function testDeadContactInfoRouteRemoved(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        self::assertStringNotContainsString('portal/settings/contact-info', $routes);
    }

    public function testDebugToolbarSkips204And304Responses(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Filters/BmgPrivateToolbar.php');
        self::assertStringContainsString('204', $src);
        self::assertStringContainsString('304', $src);
    }
}
