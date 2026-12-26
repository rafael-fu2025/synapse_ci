<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

final class DestructiveFormsConfirmAttributeTest extends CIUnitTestCase
{
    private const VIEW_TARGETS = [
        'app/Views/admin/archive/_modals.php'        => 5,
        'app/Views/admin/archive/_policies_tab.php'  => 1,
        'app/Views/inventory/_results.php'           => 2,
        'app/Views/clinic/isolation/_body.php'       => 2,
        'app/Views/clinic/isolation/index.php'       => 2,
        'app/Views/clinic/encounters/index.php'      => 2,
        'app/Views/guidance/evaluations/moderate.php'=> 2,
        'app/Views/portal/evaluations/submit.php'    => 1,
    ];

    public function testTargetDestructiveFormsCarryDataConfirmAttribute(): void
    {
        foreach (self::VIEW_TARGETS as $rel => $minConfirmCount) {
            $source = (string) file_get_contents(ROOTPATH . $rel);
            $actual = substr_count($source, 'data-confirm=');
            self::assertGreaterThanOrEqual(
                $minConfirmCount,
                $actual,
                "{$rel} must declare at least {$minConfirmCount} data-confirm attributes on destructive POST forms (found {$actual})."
            );
        }
    }
}
