<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

final class QueueInternFrontdeskRestrictionTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        session()->remove('user');
        parent::tearDown();
    }

    private function renderBoard(string $unit, array $user): string
    {
        session()->set('user', $user);

        return view('queue/board_partial', [
            'unit' => $unit,
            'queueDate' => '2026-12-19',
            'summary' => [
                'waiting' => [[
                    'id' => 11,
                    'ticket_code' => $unit === 'clinic' ? 'C-001' : 'G-001',
                    'priority' => 'routine',
                    'queue_date' => '2026-12-19',
                    'status' => 'waiting',
                    'first_name' => 'Rafael',
                    'last_name' => 'Udtohan',
                    'mis_id' => '20230877',
                    'program' => 'BSIT',
                    'year_level' => '4',
                ]],
                'called' => [],
                'in_consultation' => [[
                    'id' => 12,
                    'ticket_code' => $unit === 'clinic' ? 'C-002' : 'G-002',
                    'started_at' => '2026-12-19 06:54:00',
                    'first_name' => 'Rafael',
                    'last_name' => 'Udtohan',
                    'mis_id' => '20230877',
                ]],
                'done' => [],
                'skipped' => [],
                'no_show' => [],
                'counts' => [
                    'waiting' => 1,
                    'in_consultation' => 1,
                    'done' => 0,
                    'skipped' => 0,
                    'total' => 2,
                ],
            ],
        ]);
    }

    public function testClinicInternCanOnlyCallAndSkipOnClinicQueue(): void
    {
        $html = $this->renderBoard('clinic', [
            'id' => 10,
            'role' => 'clinic_intern',
            'permissions' => ['clinic.queue.read', 'clinic.queue.manage', 'clinic.encounters.create'],
        ]);

        self::assertStringContainsString('/clinic/queue/call/11', $html);
        self::assertStringContainsString('/clinic/queue/skip/12', $html);
        self::assertStringNotContainsString('/clinic/encounters/start-for-ticket/12', $html);
        self::assertStringNotContainsString('Open Chart', $html);
        self::assertStringNotContainsString('/clinic/queue/complete/12', $html);
    }

    public function testGuidanceInternCanOnlyCallAndSkipOnGuidanceQueue(): void
    {
        $html = $this->renderBoard('guidance', [
            'id' => 11,
            'role' => 'guidance_intern',
            'permissions' => ['guidance.queue.read', 'guidance.queue.manage'],
        ]);

        self::assertStringContainsString('/guidance/queue/call/11', $html);
        self::assertStringContainsString('/guidance/queue/skip/12', $html);
        self::assertStringNotContainsString('/guidance/cases/choose-for-ticket/12', $html);
        self::assertStringNotContainsString('Open Chart', $html);
        self::assertStringNotContainsString('/guidance/queue/complete/12', $html);
    }

    public function testClinicStaffKeepsOpenChartWithoutDirectCompleteShortcut(): void
    {
        $html = $this->renderBoard('clinic', [
            'id' => 12,
            'role' => 'clinic_staff',
            'permissions' => ['clinic.queue.read', 'clinic.queue.manage', 'clinic.encounters.create'],
        ]);

        self::assertStringContainsString('/clinic/encounters/start-for-ticket/12', $html);
        self::assertStringContainsString('Open Chart', $html);
        self::assertStringContainsString('/clinic/queue/skip/12', $html);
        self::assertStringNotContainsString('/clinic/queue/complete/12', $html);
    }

    public function testCounsellorKeepsOpenChartWithoutDirectCompleteShortcut(): void
    {
        $html = $this->renderBoard('guidance', [
            'id' => 13,
            'role' => 'counsellor',
            'permissions' => ['guidance.queue.read', 'guidance.queue.manage', 'guidance.cases.create'],
        ]);

        self::assertStringContainsString('/guidance/cases/choose-for-ticket/12', $html);
        self::assertStringContainsString('Open Chart', $html);
        self::assertStringContainsString('/guidance/queue/skip/12', $html);
        self::assertStringNotContainsString('/guidance/queue/complete/12', $html);
    }
}
