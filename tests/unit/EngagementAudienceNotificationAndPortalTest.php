<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

final class EngagementAudienceNotificationAndPortalTest extends CIUnitTestCase
{
    public function testEngagementNotificationsFiltersSelfJoinsByKind(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Services/EngagementNotifications.php');
        $this->assertStringContainsString("sp.kind='student'", $source, 'Student audience join must filter sp.kind=\'student\'.');
        $this->assertStringContainsString("ep.kind='employee'", $source, 'Employee audience join must filter ep.kind=\'employee\'.');
    }

    public function testPortalDashboardUsesAllowedPageSizeForPortalContent(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Controllers/PortalController.php');
        $this->assertDoesNotMatchRegularExpression(
            "/portalListing\s*\(\s*1\s*,\s*\[\s*'per_page'\s*=>\s*3\s*\]\s*\)/",
            $source,
            'PortalController must not pass disallowed per_page=3 to portalListing().'
        );
        $this->assertDoesNotMatchRegularExpression(
            "/available\s*\(\s*\[\s*'per_page'\s*=>\s*1\s*\]\s*\)/",
            $source,
            'PortalController must not pass disallowed per_page=1 to SurveyService::available().'
        );
    }
}
