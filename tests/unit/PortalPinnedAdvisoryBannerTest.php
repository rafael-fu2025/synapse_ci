<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

final class PortalPinnedAdvisoryBannerTest extends CIUnitTestCase
{
    public function testPortalCapsPinnedAdvisoriesToOneRowPerDepartmentWithInlinePager(): void
    {
        session()->set('user', [
            'id'        => 42,
            'role'      => 'student',
            'name'      => 'Test Student',
            'branch_id' => 1,
        ]);

        $html = view('portal/index', [
            'title'            => 'My Health Portal',
            'pageTitle'        => 'My Health Portal',
            'chart'            => [
                'person' => [
                    'id'         => 100,
                    'first_name' => 'Test',
                    'last_name'  => 'Student',
                    'mis_id'     => '2026-0001',
                    'kind'       => 'student',
                ],
                'appointments' => [],
            ],
            'appointments'     => [],
            'pinnedAdvisories' => [
                ['id' => 101, 'unit' => 'clinic', 'title' => 'Clinic Advisory Latest'],
                ['id' => 102, 'unit' => 'clinic', 'title' => 'Clinic Advisory Second'],
                ['id' => 103, 'unit' => 'clinic', 'title' => 'Clinic Advisory Third'],
                ['id' => 201, 'unit' => 'guidance', 'title' => 'Guidance Advisory Latest'],
                ['id' => 202, 'unit' => 'guidance', 'title' => 'Guidance Advisory Second'],
            ],
        ], ['saveData' => false]);

        // Exactly 2 department banner rows (1 clinic, 1 guidance), never 5 stacked rows.
        $this->assertSame(1, substr_count($html, 'data-advisory-group="clinic"'));
        $this->assertSame(1, substr_count($html, 'data-advisory-group="guidance"'));
        $this->assertSame(2, substr_count($html, 'data-advisory-dismiss-active'));

        // All 5 slides exist in the DOM, with the newest per department visible and subsequent ones hidden.
        $this->assertSame(5, substr_count($html, 'data-advisory-slide'));
        $this->assertStringContainsString('Clinic Advisory Latest', $html);
        $this->assertStringContainsString('Guidance Advisory Latest', $html);
        $this->assertStringContainsString('>1/3<', $html);
        $this->assertStringContainsString('>1/2<', $html);
        $this->assertSame(3, substr_count($html, 'data-portal-pane-target="announcements" hidden>'));
    }

    public function testSingleAdvisoryPerDepartmentHidesPagerAndOmittedVariableIsSafe(): void
    {
        session()->set('user', [
            'id'        => 42,
            'role'      => 'student',
            'name'      => 'Test Student',
            'branch_id' => 1,
        ]);

        $singleHtml = view('portal/index', [
            'title'            => 'My Health Portal',
            'pageTitle'        => 'My Health Portal',
            'chart'            => [
                'person' => [
                    'id'         => 100,
                    'first_name' => 'Test',
                    'last_name'  => 'Student',
                    'mis_id'     => '2026-0001',
                    'kind'       => 'student',
                ],
                'appointments' => [],
            ],
            'appointments'     => [],
            'pinnedAdvisories' => [
                ['id' => 301, 'unit' => 'clinic', 'title' => 'Single Clinic Notice'],
            ],
        ], ['saveData' => false]);

        $this->assertSame(1, substr_count($singleHtml, 'data-advisory-group="clinic"'));
        $this->assertSame(0, substr_count($singleHtml, 'data-advisory-group="guidance"'));
        $this->assertStringContainsString('data-advisory-pager hidden', $singleHtml);

        \Config\Services::resetSingle('renderer');
        $emptyHtml = view('portal/index', [
            'title'        => 'My Health Portal',
            'pageTitle'    => 'My Health Portal',
            'chart'        => [
                'person' => [
                    'id'         => 100,
                    'first_name' => 'Test',
                    'last_name'  => 'Student',
                    'mis_id'     => '2026-0001',
                    'kind'       => 'student',
                ],
                'appointments' => [],
            ],
            'appointments' => [],
        ], ['saveData' => false]);

        $this->assertStringNotContainsString('data-pinned-advisories', $emptyHtml);
    }
}
