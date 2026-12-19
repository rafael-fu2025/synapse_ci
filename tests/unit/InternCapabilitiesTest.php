<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Access\InternCapabilities;
use CodeIgniter\Test\CIUnitTestCase;

final class InternCapabilitiesTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        session()->remove('user');
        parent::tearDown();
    }

    public function testClinicInternDefaultsToFrontDeskOnly(): void
    {
        $perms = InternCapabilities::effectivePermissions('clinic_intern', ['granted_capabilities' => null]);

        self::assertSame([
            'clinic.queue.read',
            'clinic.queue.manage',
            'clinic.appointments.read',
        ], $perms);
        self::assertNotContains('clinic.encounters.create', $perms);
        self::assertNotContains('clinic.encounters.seal', $perms);
        self::assertNotContains('clinic.inventory.dispense', $perms);
        self::assertNotContains('clinic.inventory.receive', $perms);
    }

    public function testClinicInternOptionalCapabilitiesExpandScopedPermissionsWithoutHardBlockedGrants(): void
    {
        $perms = InternCapabilities::effectivePermissions('clinic_intern', [
            'granted_capabilities' => json_encode([
                InternCapabilities::CLINIC_ENCOUNTERS_DRAFT,
                InternCapabilities::CLINIC_INVENTORY_DISPENSE,
                InternCapabilities::CLINIC_INVENTORY_RECEIVE,
                InternCapabilities::CLINIC_TEAMS,
            ]),
        ]);

        self::assertContains('clinic.encounters.read', $perms);
        self::assertContains('clinic.encounters.create', $perms);
        self::assertContains('clinic.encounters.write', $perms);
        self::assertContains('clinic.inventory.dispense', $perms);
        self::assertContains('clinic.inventory.receive', $perms);
        self::assertContains('teams.clinic.access', $perms);

        // Hard-blocked permissions must never be granted.
        self::assertNotContains('clinic.encounters.seal', $perms);
        self::assertNotContains('clinic.inventory.write', $perms);
        self::assertNotContains('archive.manage', $perms);
        self::assertNotContains('reports.export', $perms);
    }

    public function testGuidanceInternStaysStrictlyNonConfidential(): void
    {
        $normalized = InternCapabilities::normalize('guidance', [
            'guidance_teams',
            'clinic_encounters_draft',
            'guidance.cases.read',
            'guidance.intake.process',
        ]);
        self::assertSame([InternCapabilities::GUIDANCE_TEAMS], $normalized);

        $perms = InternCapabilities::effectivePermissions('guidance_intern', [
            'granted_capabilities' => json_encode($normalized),
        ]);

        self::assertSame([
            'guidance.queue.read',
            'guidance.queue.manage',
            'guidance.schedule.read',
            'teams.guidance.access',
        ], $perms);
        self::assertNotContains('guidance.cases.read', $perms);
        self::assertNotContains('guidance.cases.create', $perms);
        self::assertNotContains('guidance.intake.process', $perms);
        self::assertNotContains('referrals.read', $perms);
    }

    private function renderBoard(string $unit, array $user): string
    {
        session()->set('user', $user);

        return view('queue/board_partial', [
            'unit'      => $unit,
            'queueDate' => '2026-12-19',
            'summary'   => [
                'waiting' => [[
                    'id'          => 11,
                    'ticket_code' => $unit === 'clinic' ? 'C-001' : 'G-001',
                    'priority'    => 'routine',
                    'queue_date'  => '2026-12-19',
                    'status'      => 'waiting',
                    'first_name'  => 'Rafael',
                    'last_name'   => 'Udtohan',
                    'mis_id'      => '20230877',
                    'program'     => 'BSIT',
                    'year_level'  => '4',
                ]],
                'called'          => [],
                'in_consultation' => [[
                    'id'          => 12,
                    'ticket_code' => $unit === 'clinic' ? 'C-002' : 'G-002',
                    'started_at'  => '2026-12-19 06:54:00',
                    'first_name'  => 'Rafael',
                    'last_name'   => 'Udtohan',
                    'mis_id'      => '20230877',
                ]],
                'done'    => [],
                'skipped' => [],
                'no_show' => [],
                'counts'  => [
                    'waiting'         => 1,
                    'in_consultation' => 1,
                    'done'            => 0,
                    'skipped'         => 0,
                    'total'           => 2,
                ],
            ],
        ]);
    }

    public function testClinicInternQueueBoardRespectsDynamicChartCapability(): void
    {
        $frontDeskHtml = $this->renderBoard('clinic', [
            'id'                  => 10,
            'role'                => 'clinic_intern',
            'intern_capabilities' => [],
            'permissions'         => InternCapabilities::effectivePermissions('clinic_intern', null),
        ]);
        self::assertStringContainsString('/clinic/queue/call/11', $frontDeskHtml);
        self::assertStringContainsString('/clinic/queue/skip/12', $frontDeskHtml);
        self::assertStringNotContainsString('/clinic/encounters/start-for-ticket/12', $frontDeskHtml);
        self::assertStringNotContainsString('/clinic/queue/complete/12', $frontDeskHtml);

        $vitalsGrantedHtml = $this->renderBoard('clinic', [
            'id'                  => 10,
            'role'                => 'clinic_intern',
            'intern_capabilities' => [InternCapabilities::CLINIC_ENCOUNTERS_DRAFT],
            'permissions'         => InternCapabilities::effectivePermissions('clinic_intern', [
                'granted_capabilities' => [InternCapabilities::CLINIC_ENCOUNTERS_DRAFT],
            ]),
        ]);
        self::assertStringContainsString('/clinic/encounters/start-for-ticket/12', $vitalsGrantedHtml);
        self::assertStringContainsString('Open Chart', $vitalsGrantedHtml);
        self::assertStringContainsString('/clinic/queue/skip/12', $vitalsGrantedHtml);
        self::assertStringNotContainsString('/clinic/queue/complete/12', $vitalsGrantedHtml);
    }

    public function testGuidanceInternQueueBoardNeverShowsOpenChartOrComplete(): void
    {
        $html = $this->renderBoard('guidance', [
            'id'                  => 11,
            'role'                => 'guidance_intern',
            'intern_capabilities' => [InternCapabilities::GUIDANCE_TEAMS],
            'permissions'         => InternCapabilities::effectivePermissions('guidance_intern', [
                'granted_capabilities' => [InternCapabilities::GUIDANCE_TEAMS],
            ]),
        ]);
        self::assertStringContainsString('/guidance/queue/call/11', $html);
        self::assertStringContainsString('/guidance/queue/skip/12', $html);
        self::assertStringNotContainsString('Open Chart', $html);
        self::assertStringNotContainsString('/guidance/queue/complete/12', $html);
    }

    public function testStaffRolesKeepOpenChartAndNoDirectQueueCompleteShortcut(): void
    {
        $clinicHtml = $this->renderBoard('clinic', [
            'id'          => 12,
            'role'        => 'clinic_staff',
            'permissions' => ['clinic.queue.read', 'clinic.queue.manage', 'clinic.encounters.create'],
        ]);
        self::assertStringContainsString('/clinic/encounters/start-for-ticket/12', $clinicHtml);
        self::assertStringContainsString('/clinic/queue/skip/12', $clinicHtml);
        self::assertStringNotContainsString('/clinic/queue/complete/12', $clinicHtml);

        $guidanceHtml = $this->renderBoard('guidance', [
            'id'          => 13,
            'role'        => 'counsellor',
            'permissions' => ['guidance.queue.read', 'guidance.queue.manage', 'guidance.cases.create'],
        ]);
        self::assertStringContainsString('/guidance/cases/choose-for-ticket/12', $guidanceHtml);
        self::assertStringContainsString('/guidance/queue/skip/12', $guidanceHtml);
        self::assertStringNotContainsString('/guidance/queue/complete/12', $guidanceHtml);
    }
}
