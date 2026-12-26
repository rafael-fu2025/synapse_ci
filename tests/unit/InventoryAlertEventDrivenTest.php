<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\WorkflowNotifications;
use CodeIgniter\Test\CIUnitTestCase;

final class InventoryAlertEventDrivenTest extends CIUnitTestCase
{
    public function testWorkflowNotificationsExposesScanAndDispatchHelper(): void
    {
        self::assertTrue(
            method_exists(WorkflowNotifications::class, 'scanAndDispatchInventoryBestEffort'),
            'WorkflowNotifications must expose scanAndDispatchInventoryBestEffort().'
        );
    }

    public function testInventoryServiceTriggersEventDrivenAlertScanOnStockMutations(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Services/Clinic/InventoryService.php');
        self::assertGreaterThanOrEqual(
            4,
            substr_count($source, 'WorkflowNotifications::scanAndDispatchInventoryBestEffort('),
            'InventoryService receive(), dispense(), adjust(), and setBatchStatus() must trigger inventory alert scan/dispatch.'
        );
    }

    public function testSchedulerDocCoversAllRequiredCommands(): void
    {
        $path = ROOTPATH . 'docs/SCHEDULER.md';
        self::assertFileExists($path);
        $content = (string) file_get_contents($path);
        foreach (['notifications:dispatch', 'queue:work', 'interns:reconcile', 'synapse:backup'] as $cmd) {
            self::assertStringContainsString($cmd, $content, "docs/SCHEDULER.md must document {$cmd}");
        }
    }
}
